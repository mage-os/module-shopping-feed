<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Product\CollectionProvider;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Helper\Stock;
use Magento\Framework\DB\Select;
use MageOS\ShoppingFeed\Test\Unit\CompatibilityTestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CollectionProviderTest extends CompatibilityTestCase
{
    public function testProductsAreGroupedAndSortedByEntityId(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects(self::once())->method('group')->with('e.entity_id')->willReturnSelf();
        $select->expects(self::once())->method('order')->with('e.entity_id ASC')->willReturnSelf();
        $collection = $this->createMock(Collection::class);
        foreach (['setFlag', 'setStoreId', 'addStoreFilter', 'addAttributeToFilter'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getSelect')->willReturn($select);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $feed = $this->createCompatibleMock(Feed::class, ['getStoreId', 'getConfig']);
        $feed->method('getStoreId')->willReturn(1);
        $feed->method('getConfig')->willReturnCallback(static fn (string $key, $default = null) => match ($key) {
            'filters_product_types' => ['simple', 'configurable', 'bundle', 'virtual', 'downloadable', 'grouped'],
            'categories_include_all_products', 'filters_add_out_of_stock' => true,
            default => $default,
        });

        $provider = new CollectionProvider($factory, $this->createMock(Stock::class));

        self::assertSame($collection, $provider->getCollection($feed));
    }

    /**
     * Another component may have joined the category table already; the filter then takes over its join.
     *
     * @dataProvider existingJoins
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('existingJoins')]
    public function testExistingCategoryJoinKeepsUnassignedProductsWhenAllAreIncluded(
        bool $includeAll,
        string $expectedType
    ): void {
        $from = ['cat_product' => [
            'joinType' => Select::INNER_JOIN, 'schema' => null, 'tableName' => 'catalog_category_product',
            'joinCondition' => 'cat_product.product_id = e.entity_id AND cat_product.category_id = 3',
        ]];
        $select = $this->createMock(Select::class);
        $select->method('getPart')->with(Select::FROM)->willReturn($from);
        $select->expects(self::never())->method('joinInner');
        $select->expects(self::never())->method('joinLeft');
        $select->expects(self::once())->method('setPart')->with(
            Select::FROM,
            self::callback(static fn (array $part): bool => $part['cat_product']['joinType'] === $expectedType
                && $part['cat_product']['joinCondition'] === 'cat_product.product_id=e.entity_id')
        );
        $select->method('group')->willReturnSelf();
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->method('quoteInto')->willReturnArgument(0);
        $collection = $this->createMock(Collection::class);
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getConnection')->willReturn($connection);
        $provider = new CollectionProvider(
            $this->createMock(CollectionFactory::class),
            $this->createMock(Stock::class)
        );

        (new \ReflectionMethod($provider, 'addCategoriesToFilter'))->invoke($provider, $collection, [7], $includeAll);
    }

    /** @return array<string, array{bool, string}> */
    public static function existingJoins(): array
    {
        return ['all products' => [true, Select::LEFT_JOIN], 'categories only' => [false, Select::INNER_JOIN]];
    }
}
