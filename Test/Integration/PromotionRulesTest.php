<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\Framework\Model\ResourceModel\Db\Context;
use Magento\SalesRule\Model\ResourceModel\Rule as RuleResource;
use Magento\SalesRule\Model\ResourceModel\Rule\Collection as RuleCollection;
use Magento\SalesRule\Model\ResourceModel\Rule\Quote\Collection as QuoteCollection;
use Magento\SalesRule\Model\ResourceModel\Rule\Quote\CollectionFactory;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Promotions\Provider;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lists the cart price rules for Google Promotions from small copies of the rule tables, shaped like each edition.
 *
 * On Adobe Commerce the website and customer group tables refer to the rule's row_id, and a rule has a row for each
 * staged version. This simulates that schema, the matching association map of Magento's rule collection, and the
 * filter that Commerce adds to queries on the rule table to read only the current version.
 *
 * @magentoAppArea global
 * @magentoDbIsolation disabled
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class PromotionRulesTest extends TestCase
{
    private const STORE = 5;
    private const WEBSITE = 2;
    private const GUEST = 0;

    /** @var string own tables for each run, so parallel or interrupted runs cannot share them */
    private $prefix = '';

    /** @var string */
    private $linkField = 'rule_id';

    protected function setUp(): void
    {
        $this->prefix = 'promo_' . bin2hex(random_bytes(4)) . '_';
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $this->connection()->dropTable($this->prefix . $table);
        }
    }

    /**
     * @dataProvider rules
     * @param array<int, array<string, mixed>> $rules Keyed by rule ID, with row, groups, websites and active, and
     *     optionally the customer groups of other versions, keyed by row ID
     * @param int[] $expected
     */
    #[DataProvider('rules')]
    public function testOffersTheActiveGuestRulesOfTheFeedWebsite(
        string $linkField,
        array $rules,
        array $expected
    ): void {
        $this->createRules($linkField, $rules);

        $collection = $this->promotions()->getPromotionRules($this->feed());

        self::assertSame($expected, $this->sorted($collection->getAllIds()));
        self::assertSame($expected, $this->sorted(array_map(
            static fn ($rule) => $rule->getId(),
            array_values($collection->getItems())
        )));
    }

    /** @return array<string, array{string, array<int, mixed>, int[]}> */
    public static function rules(): array
    {
        $rule = static fn (
            int $row,
            array $groups = [self::GUEST, 1],
            array $websites = [self::WEBSITE],
            int $active = 1
        ): array => ['row' => $row, 'groups' => $groups, 'websites' => $websites, 'active' => $active];
        $cases = [
            'row IDs that no rule ID matches' => [[20 => $rule(520), 21 => $rule(521)], [20, 21]],
            // Row 30 belongs to rule 20 and row 20 to rule 30, so a join on the wrong field finds the other rule.
            'crossed IDs, only the first allows guests' => [[20 => $rule(30), 30 => $rule(20, [1])], [20]],
            'crossed IDs, only the second allows guests' => [[20 => $rule(30, [1]), 30 => $rule(20)], [30]],
            'crossed IDs, both allow guests' => [[20 => $rule(30), 30 => $rule(20)], [20, 30]],
            'rule ID is the row ID of a guest rule elsewhere' => [
                [20 => $rule(520, [1, 2]), 21 => $rule(20, [self::GUEST], [1])], [],
            ],
            'other customer groups' => [[20 => $rule(20, [1, 2, 3]), 21 => $rule(521, [1])], []],
            'other website' => [[20 => $rule(520, [self::GUEST], [1]), 21 => $rule(521)], [21]],
            'several websites' => [[20 => $rule(520, [self::GUEST], [1, self::WEBSITE])], [20]],
            'inactive rule' => [
                [20 => $rule(520, [self::GUEST], [self::WEBSITE], 0), 21 => $rule(521)], [21],
            ],
        ];
        $result = [];
        foreach (['rule_id' => 'Open Source', 'row_id' => 'simulated Commerce'] as $linkField => $edition) {
            foreach ($cases as $name => [$rules, $expected]) {
                $result[$edition . ': ' . $name] = [$linkField, $rules, $expected];
            }
        }
        // The first version of a rule often has a row ID equal to the rule ID.
        $result['simulated Commerce: only another version allows guests'] = [
            'row_id', [20 => $rule(520, [1]) + ['versions' => [20 => [self::GUEST], 620 => [self::GUEST]]]], [],
        ];
        $result['simulated Commerce: only the current version allows guests'] = [
            'row_id', [20 => $rule(520) + ['versions' => [20 => [1], 620 => [1]]]], [20],
        ];
        return $result;
    }

    /**
     * Generation removes saved promotions that are not offered, so a wrong list also loses the merchant's selection.
     *
     * @dataProvider linkFields
     */
    #[DataProvider('linkFields')]
    public function testValidationKeepsTheSavedPromotionsThatAreStillOffered(string $linkField): void
    {
        $this->createRules($linkField, [
            20 => ['row' => 30, 'groups' => [self::GUEST], 'websites' => [self::WEBSITE], 'active' => 1],
            30 => ['row' => 20, 'groups' => [1], 'websites' => [self::WEBSITE], 'active' => 1],
        ]);
        $feed = $this->feed();
        $feed->method('getConfig')->willReturn([
            'counter' => 1,
            'promotion' => [20 => ['include' => 1], 30 => ['include' => 1]],
        ]);
        $saved = [];
        $promotions = $this->getMockBuilder(Collection::class)
            ->setConstructorArgs($this->promotionArguments())
            ->onlyMethods(['updatePromotionsData'])->getMock();
        $promotions->method('updatePromotionsData')->willReturnCallback(
            static function ($feed, $data) use (&$saved) {
                $saved = $data;
                return $feed;
            }
        );
        $provider = Bootstrap::getObjectManager()->create(Provider::class, ['promotionsCollection' => $promotions]);
        $provider->setFeed($feed);

        $provider->validateGooglePromotions();

        self::assertSame(['counter' => 1, 'promotion' => [20 => ['include' => 1]]], $saved);
    }

    /** @return array<string, array{string}> */
    public static function linkFields(): array
    {
        return ['Open Source' => ['rule_id'], 'simulated Commerce' => ['row_id']];
    }

    private function promotions(): Collection
    {
        return Bootstrap::getObjectManager()->create(Collection::class, $this->promotionArguments());
    }

    /** @return array<string, object> */
    private function promotionArguments(): array
    {
        $om = Bootstrap::getObjectManager();
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection());
        // As in Magento, a name that already has the prefix keeps it: collections resolve their main table twice.
        $resource->method('getTableName')->willReturnCallback(
            fn ($table): string => str_starts_with($table, $this->prefix) ? $table : $this->prefix . $table
        );
        $rules = $this->createMock(CollectionFactory::class);
        $rules->method('create')->willReturnCallback(function () use ($om, $resource): QuoteCollection {
            $collection = $om->create(QuoteCollection::class, ['resource' => $om->create(RuleResource::class, [
                'context' => $om->create(Context::class, ['resource' => $resource]),
            ])]);
            if ($this->linkField === 'row_id') {
                $collection->getSelect()->where('main_table.is_current = 1');
            }
            // Adobe Commerce sets row_id here for its own website filter.
            (new \ReflectionProperty(RuleCollection::class, '_associatedEntitiesMap'))->setValue($collection, [
                'website' => [
                    'associations_table' => 'salesrule_website', 'rule_id_field' => $this->linkField,
                    'entity_id_field' => 'website_id',
                ],
                'customer_group' => [
                    'associations_table' => 'salesrule_customer_group', 'rule_id_field' => $this->linkField,
                    'entity_id_field' => 'customer_group_id',
                ],
            ]);
            return $collection;
        });
        $store = $this->createMock(Store::class);
        $store->method('getWebsiteId')->willReturn(self::WEBSITE);
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->with(self::STORE)->willReturn($store);
        return [
            'ruleQuoteCollectionFactory' => $rules,
            'storeManager' => $stores,
            'configFactory' => $om->get(\MageOS\ShoppingFeed\Model\Feed\ConfigFactory::class),
            'configCollectionFactory' => $om->get(
                \MageOS\ShoppingFeed\Model\ResourceModel\Feed\Config\CollectionFactory::class
            ),
            'resourceConnection' => $resource,
        ];
    }

    /** @return Feed&\PHPUnit\Framework\MockObject\MockObject */
    private function feed(): Feed
    {
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()
            ->onlyMethods(['getConfig'])->getMock();
        $feed->setData('store_id', self::STORE);
        return $feed;
    }

    /** @param array<int, array<string, mixed>> $rules */
    private function createRules(string $linkField, array $rules): void
    {
        $this->linkField = $linkField;
        foreach ($this->tables() as $name => $columns) {
            $table = $this->connection()->newTable($this->prefix . $name);
            foreach ($columns as $column) {
                $table->addColumn($column, $column === 'code' ? Table::TYPE_TEXT : Table::TYPE_INTEGER, 64);
            }
            $this->connection()->createTable($table);
        }
        foreach ($rules as $ruleId => $rule) {
            foreach ([$rule['row'] => $rule['groups']] + ($rule['versions'] ?? []) as $row => $groups) {
                $key = $linkField === 'row_id' ? $row : $ruleId;
                $version = ['row_id' => $row, 'is_current' => (int)($row === $rule['row'])];
                $this->insert('salesrule', ['rule_id' => $ruleId, 'is_active' => $rule['active']]
                    + ($linkField === 'row_id' ? $version : []));
                foreach ($rule['websites'] as $website) {
                    $this->insert('salesrule_website', [$linkField => $key, 'website_id' => $website]);
                }
                foreach ($groups as $group) {
                    $this->insert('salesrule_customer_group', [$linkField => $key, 'customer_group_id' => $group]);
                }
            }
        }
    }

    /** @return array<string, string[]> */
    private function tables(): array
    {
        return [
            'salesrule' => $this->linkField === 'row_id'
                ? ['row_id', 'rule_id', 'is_active', 'is_current'] : ['rule_id', 'is_active'],
            'salesrule_website' => [$this->linkField, 'website_id'],
            'salesrule_customer_group' => [$this->linkField, 'customer_group_id'],
            'salesrule_coupon' => ['rule_id', 'is_primary', 'code'],
        ];
    }

    /**
     * @param array<int|string> $ids
     * @return int[]
     */
    private function sorted(array $ids): array
    {
        $ids = array_map('intval', $ids);
        sort($ids);
        return $ids;
    }

    /** @param array<string, int|string> $row */
    private function insert(string $table, array $row): void
    {
        $this->connection()->insert($this->prefix . $table, $row);
    }

    private function connection(): AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }
}
