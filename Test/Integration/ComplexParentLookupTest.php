<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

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
 * @magentoDbIsolation disabled
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ComplexParentLookupTest extends TestCase
{
    private const PREFIX = 'sho60_';
    private const CHILD = 10;
    private const STATUS_ATTRIBUTE = 97;
    private const STORE = 5;

    /** @var string */
    private $linkField = 'entity_id';

    protected function tearDown(): void
    {
        foreach (array_keys($this->tables()) as $table) {
            $this->connection()->dropTable(self::PREFIX . $table);
        }
    }

    /**
     * @dataProvider parents
     * @param array<int, array{row: int, links: array<string, int>, status: array<int, int>, websites: int[]}> $parents
     * @param array<int, string> $expected
     */
    #[DataProvider('parents')]
    public function testChildIsMatchedOnlyToItsOwnEnabledParents(
        string $linkField,
        array $parents,
        array $expected
    ): void {
        $this->linkField = $linkField;
        foreach ($this->tables() as $name => $columns) {
            $table = $this->connection()->newTable(self::PREFIX . $name);
            foreach ($columns as $column) {
                $table->addColumn($column, $column === 'code' || $column === 'attribute_code'
                    ? Table::TYPE_TEXT : Table::TYPE_INTEGER, 64);
            }
            $this->connection()->createTable($table);
        }
        $this->insert('eav_attribute', ['attribute_id' => self::STATUS_ATTRIBUTE, 'attribute_code' => 'status']);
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
                    $linkField => $key, 'attribute_id' => self::STATUS_ATTRIBUTE, 'store_id' => $store,
                    'value' => $value,
                ]);
            }
            foreach ($parent['websites'] as $website) {
                $this->insert('catalog_product_website', ['product_id' => $entityId, 'website_id' => $website]);
            }
        }

        self::assertSame($expected, $this->lookup());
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
                    20 => $parent(520, ['configurable' => self::CHILD], [0 => 2]),
                    21 => $parent(521, ['configurable' => self::CHILD]),
                    22 => $parent(519, ['configurable' => self::CHILD]),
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
        $resource->method('getTableName')->willReturnCallback(static fn ($table): string => self::PREFIX . $table);
        $adapter = $this->getMockBuilder(Simple::class)->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getFeed'])->getMock();
        $adapter->method('getProduct')->willReturn($product);
        $adapter->method('getFeed')->willReturn($feed);
        (new \ReflectionProperty(AdapterAbstract::class, 'eavLinkField'))->setValue($adapter, $this->linkField);
        (new \ReflectionProperty(AdapterAbstract::class, 'dbResource'))->setValue($adapter, $resource);
        return (new \ReflectionMethod(AdapterAbstract::class, 'getProductInComplexProduct'))->invoke($adapter);
    }

    /** @return array<string, string[]> */
    private function tables(): array
    {
        return [
            'catalog_product_entity' => $this->linkField === 'row_id' ? ['row_id', 'entity_id'] : ['entity_id'],
            'catalog_product_entity_int' => [$this->linkField, 'attribute_id', 'store_id', 'value'],
            'catalog_product_super_link' => ['parent_id', 'product_id'],
            'catalog_product_bundle_selection' => ['parent_product_id', 'product_id'],
            'catalog_product_link' => ['product_id', 'linked_product_id', 'link_type_id'],
            'catalog_product_link_type' => ['link_type_id', 'code'],
            'catalog_product_website' => ['product_id', 'website_id'],
            'eav_attribute' => ['attribute_id', 'attribute_code'],
        ];
    }

    /** @param array<string, int|string> $row */
    private function insert(string $table, array $row): void
    {
        $this->connection()->insert(self::PREFIX . $table, $row);
    }

    private function connection(): AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }
}
