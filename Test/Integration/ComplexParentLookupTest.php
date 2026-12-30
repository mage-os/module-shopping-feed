<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Ddl\Table;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Product\Adapter\AdapterAbstract;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the parent lookup on small copies of the catalog tables, shaped like each edition.
 *
 * On Adobe Commerce the link tables and attribute values refer to the parent's row_id, and website links and
 * children to entity IDs. This simulates that schema. It does not cover the staging version filter, which
 * Commerce adds to queries on the product table itself.
 *
 * The cases set nothing that belongs to one implementation, so they also run on older versions of the lookup. The
 * ones that show a defect fail there on the parent that is returned.
 *
 * @magentoDbIsolation disabled
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ComplexParentLookupTest extends TestCase
{
    private const CHILD = 10;
    private const STORE = 5;

    /** @var string */
    private $linkField = 'entity_id';

    /** @var string own tables for each run, so parallel or interrupted runs cannot share them */
    private $prefix = '';

    /** @var int */
    private $valueId = 0;

    /** @var int ID of the product status attribute in the test installation */
    private $statusAttribute = 0;

    /** @var string[] tables that the lookup asked for */
    private $requestedTables = [];

    protected function setUp(): void
    {
        $this->prefix = 'sho60_' . bin2hex(random_bytes(4)) . '_';
        // Another entity type can have a "status" attribute too, as rma_item does on Adobe Commerce.
        $this->statusAttribute = (int)Bootstrap::getObjectManager()->get(ProductAttributeRepositoryInterface::class)
            ->get('status')->getAttributeId();
    }

    protected function tearDown(): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $this->connection()->dropTable($this->prefix . $table);
        }
    }

    /**
     * @dataProvider parents
     * @param array<int, array<string, mixed>> $parents Keyed by entity ID, with row, links, status and websites
     * @param array<int, string> $expected
     */
    #[DataProvider('parents')]
    public function testChildIsMatchedOnlyToItsOwnEnabledParents(
        string $linkField,
        array $parents,
        array $expected
    ): void {
        $this->createTables($linkField);
        $this->insert('catalog_product_link_type', ['link_type_id' => 3, 'code' => 'super']);
        $this->insert('catalog_product_link_type', ['link_type_id' => 1, 'code' => 'relation']);
        foreach ($parents as $entityId => $parent) {
            $key = $linkField === 'row_id' ? $parent['row'] : $entityId;
            $this->insert('catalog_product_entity', ['entity_id' => $entityId]
                + ($linkField === 'row_id' ? ['row_id' => $parent['row']] : []));
            foreach ($parent['links'] as $type => $child) {
                $this->insert(...match ($type) {
                    'configurable' => ['catalog_product_super_link', ['parent_id' => $key, 'product_id' => $child]],
                    'bundle' => [
                        'catalog_product_bundle_selection', ['parent_product_id' => $key, 'product_id' => $child],
                    ],
                    default => ['catalog_product_link', [
                        'product_id' => $key, 'linked_product_id' => $child,
                        'link_type_id' => $type === 'grouped' ? 3 : 1,
                    ]],
                });
            }
            foreach ($parent['status'] as $store => $value) {
                $this->insert('catalog_product_entity_int', [
                    'value_id' => ++$this->valueId, $linkField => $key, 'store_id' => $store,
                    'attribute_id' => $this->statusAttribute, 'value' => $value,
                ]);
            }
            // Another integer attribute with the value of an enabled status, which the lookup must not read.
            foreach ([0, self::STORE] as $store) {
                $this->insert('catalog_product_entity_int', [
                    'value_id' => ++$this->valueId, $linkField => $key, 'store_id' => $store,
                    'attribute_id' => $this->statusAttribute + 1, 'value' => 1,
                ]);
            }
            foreach ($parent['websites'] as $website) {
                $this->insert('catalog_product_website', ['product_id' => $entityId, 'website_id' => $website]);
            }
        }

        self::assertSame($expected, $this->lookup());
    }

    /**
     * The lookup runs for every simple product and enabled complex type, so it reads no table that it can do without.
     *
     * @dataProvider unneededTables
     * @param string[] $unneeded
     */
    #[DataProvider('unneededTables')]
    public function testLookupSkipsTablesThatItDoesNotNeed(string $linkField, array $unneeded): void
    {
        $this->createTables($linkField);

        self::assertSame([], $this->lookup());
        self::assertContains('catalog_product_website', $this->requestedTables);
        self::assertSame([], array_values(array_intersect($unneeded, $this->requestedTables)));
    }

    /** @return array<string, array{string, string[]}> */
    public static function unneededTables(): array
    {
        return [
            'Open Source: the website link has the parent ID' => [
                'entity_id', ['eav_attribute', 'catalog_product_entity'],
            ],
            'simulated Commerce: the product table has the current row ID' => ['row_id', ['eav_attribute']],
        ];
    }

    /** @return array<string, array{string, array<int, mixed>, array<int, string>}> */
    public static function parents(): array
    {
        $parent = static fn (int $row, array $links, array $status = [0 => 1], array $websites = [1]): array =>
            ['row' => $row, 'links' => $links, 'status' => $status, 'websites' => $websites];
        // Row 30 belongs to entity 20 and row 20 to entity 30, so a join on the wrong field finds the wrong one.
        $crossed = static fn (string $type): array => [
            20 => $parent(30, [$type => self::CHILD]), 30 => $parent(20, [$type => 11]),
        ];
        $cases = [
            'configurable' => [$crossed('configurable'), [20 => 'configurable']],
            'bundle' => [$crossed('bundle'), [20 => 'bundle']],
            'grouped' => [$crossed('grouped'), [20 => 'grouped']],
            'related product is not a parent' => [[20 => $parent(30, ['related' => self::CHILD])], []],
            'one parent of each type' => [
                [
                    20 => $parent(520, ['configurable' => self::CHILD]), 21 => $parent(521, ['bundle' => self::CHILD]),
                    22 => $parent(522, ['grouped' => self::CHILD]),
                ],
                [20 => 'configurable', 21 => 'bundle', 22 => 'grouped'],
            ],
            'several configurable parents, first enabled one' => [
                [
                    // Not in ID order, so that the first row found is not the answer by accident.
                    22 => $parent(519, ['configurable' => self::CHILD]),
                    20 => $parent(520, ['configurable' => self::CHILD], [0 => 2]),
                    21 => $parent(521, ['configurable' => self::CHILD]),
                ],
                [21 => 'configurable'],
            ],
            'other website' => [[20 => $parent(520, ['configurable' => self::CHILD], [0 => 1], [2])], []],
            'disabled in the store view' => [
                [20 => $parent(520, ['configurable' => self::CHILD], [0 => 1, self::STORE => 2])], [],
            ],
            'enabled only in the store view' => [
                [20 => $parent(520, ['configurable' => self::CHILD], [0 => 2, self::STORE => 1])],
                [20 => 'configurable'],
            ],
            'store view value without a status' => [
                [20 => $parent(520, ['configurable' => self::CHILD], [0 => 1, self::STORE => null])], [],
            ],
            'disabled in another store view' => [
                [20 => $parent(520, ['configurable' => self::CHILD], [0 => 1, 9 => 2])], [20 => 'configurable'],
            ],
        ];
        $result = [];
        foreach (['entity_id' => 'Open Source', 'row_id' => 'simulated Commerce'] as $linkField => $edition) {
            foreach ($cases as $name => [$parents, $expected]) {
                $result[$edition . ': ' . $name] = [$linkField, $parents, $expected];
            }
        }
        return $result;
    }

    /**
     * @return array<int|string, string>
     */
    private function lookup(): array
    {
        $om = Bootstrap::getObjectManager();
        $product = $om->create(Product::class);
        $product->setData(['entity_id' => self::CHILD, 'type_id' => 'simple', 'visibility' => 4]);
        $website = $this->createMock(\Magento\Store\Model\Website::class);
        $website->method('getId')->willReturn(1);
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getWebsite')->willReturn($website);
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()
            ->onlyMethods(['getStore', 'isProductTypeEnabled'])->getMock();
        $feed->setData('store_id', self::STORE);
        $feed->method('getStore')->willReturn($store);
        $feed->method('isProductTypeEnabled')->willReturn(true);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection());
        $resource->method('getTableName')->willReturnCallback(function ($table): string {
            $this->requestedTables[] = $table;
            return $this->prefix . $table;
        });
        $adapter = $this->getMockBuilder(Simple::class)->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getFeed'])->getMock();
        $adapter->method('getProduct')->willReturn($product);
        $adapter->method('getFeed')->willReturn($feed);
        (new \ReflectionProperty(AdapterAbstract::class, 'eavLinkField'))->setValue($adapter, $this->linkField);
        (new \ReflectionProperty(AdapterAbstract::class, 'dbResource'))->setValue($adapter, $resource);
        return (new \ReflectionMethod(AdapterAbstract::class, 'getProductInComplexProduct'))->invoke($adapter);
    }

    private function createTables(string $linkField): void
    {
        $this->linkField = $linkField;
        foreach ($this->tables() as $name => $columns) {
            $table = $this->connection()->newTable($this->prefix . $name);
            foreach ($columns as $column) {
                $text = in_array($column, ['code', 'attribute_code'], true);
                $table->addColumn($column, $text ? Table::TYPE_TEXT : Table::TYPE_INTEGER, 64);
            }
            $this->connection()->createTable($table);
        }
        // Read only by versions of the lookup that join it.
        $this->insert('eav_attribute', ['attribute_id' => $this->statusAttribute, 'attribute_code' => 'status']);
        $this->insert('eav_attribute', ['attribute_id' => $this->statusAttribute + 1, 'attribute_code' => 'other']);
    }

    /** @return array<string, string[]> */
    private function tables(): array
    {
        return [
            'catalog_product_entity' => $this->linkField === 'row_id' ? ['row_id', 'entity_id'] : ['entity_id'],
            'catalog_product_entity_int' => ['value_id', $this->linkField, 'attribute_id', 'store_id', 'value'],
            'catalog_product_super_link' => ['parent_id', 'product_id'],
            'catalog_product_bundle_selection' => ['parent_product_id', 'product_id'],
            'catalog_product_link' => ['product_id', 'linked_product_id', 'link_type_id'],
            'catalog_product_link_type' => ['link_type_id', 'code'],
            'catalog_product_website' => ['product_id', 'website_id'],
            'eav_attribute' => ['attribute_id', 'attribute_code'],
        ];
    }

    /** @param array<string, int|string|null> $row */
    private function insert(string $table, array $row): void
    {
        $this->connection()->insert($this->prefix . $table, $row);
    }

    private function connection(): AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }
}
