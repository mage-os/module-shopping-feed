<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Helper\Stock;
use Magento\Framework\DB\Select;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Product\CollectionProvider;
use MageOS\ShoppingFeed\Test\Unit\CompatibilityTestCase;

/**
 * Selection of in-stock products, with the price index joined.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CollectionProviderStockTest extends CompatibilityTestCase
{
    public function testProductsWithoutPriceIndexStayAndTheStockOfTheFeedStoreIsChecked(): void
    {
        $select = $this->createMock(Select::class);
        $select->method('getPart')->with(Select::FROM)
            ->willReturn(['e' => ['joinType' => 'from'], 'price_index' => ['joinType' => Select::INNER_JOIN]]);
        $select->expects(self::once())->method('setPart')->with(
            Select::FROM,
            ['e' => ['joinType' => 'from'], 'price_index' => ['joinType' => Select::LEFT_JOIN]]
        );
        $select->method('group')->willReturnSelf();
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $collection = $this->createMock(Collection::class);
        foreach (['setFlag', 'setStoreId', 'addStoreFilter', 'addAttributeToFilter', 'addPriceData'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getConnection')->willReturn($connection);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);
        $feed = $this->createCompatibleMock(Feed::class, ['getStoreId', 'getConfig']);
        $feed->method('getStoreId')->willReturn(2);
        $feed->method('getConfig')->willReturnCallback(static fn (string $key, $default = null) => match ($key) {
            'filters_product_types' => ['simple'],
            'categories_include_all_products' => true,
            default => $default,
        });

        $currentStore = 1;
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getStore')->willReturnCallback(function () use (&$currentStore) {
            $store = $this->createMock(\Magento\Store\Api\Data\StoreInterface::class);
            $store->method('getId')->willReturn($currentStore);
            return $store;
        });
        $stores->method('setCurrentStore')->willReturnCallback(static function ($store) use (&$currentStore): void {
            $currentStore = $store;
        });
        $filteredIn = null;
        $stock = $this->createMock(Stock::class);
        $stock->method('addInStockFilterToCollection')->willReturnCallback(
            static function () use (&$currentStore, &$filteredIn): void {
                $filteredIn = $currentStore;
                throw new \RuntimeException('stock filter failed');
            }
        );

        try {
            (new CollectionProvider($factory, $stock, $stores))->getCollection($feed);
            self::fail('The stock filter failure is reported.');
        } catch (\RuntimeException $exception) {
            self::assertSame('stock filter failed', $exception->getMessage());
        }
        self::assertSame(2, $filteredIn, 'The stock filter runs in the store of the feed.');
        self::assertSame(1, $currentStore, 'The current store is restored, also after a failure.');
    }
}
