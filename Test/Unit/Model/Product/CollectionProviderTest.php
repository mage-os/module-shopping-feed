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
}
