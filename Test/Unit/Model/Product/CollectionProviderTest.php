<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Product\CollectionProvider;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Helper\Stock;
use Magento\Framework\DB\Select;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use MageOS\ShoppingFeed\Model\Inventory\Api;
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

        $provider = new CollectionProvider(
            $factory,
            $this->createMock(Stock::class),
            $this->createMock(Api::class),
            $this->createMock(StoreManagerInterface::class)
        );

        self::assertSame($collection, $provider->getCollection($feed));
    }

    /**
     * @dataProvider priceIndexJoins
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('priceIndexJoins')]
    public function testProductsWithoutPriceIndexStayAndOnlyUnconfirmedOnesAreMarked(
        bool $sameStock,
        string $expected
    ): void {
        $select = $this->createMock(Select::class);
        $select->method('getPart')->with(Select::FROM)
            ->willReturn(['e' => ['joinType' => 'from'], 'price_index' => ['joinType' => Select::INNER_JOIN]]);
        $select->expects(self::once())->method('setPart')->with(
            Select::FROM,
            ['e' => ['joinType' => 'from'], 'price_index' => ['joinType' => Select::LEFT_JOIN]]
        );
        $select->expects(self::once())->method('columns')
            ->with([CollectionProvider::PRICE_UNCONFIRMED => $expected]);
        $select->method('group')->willReturnSelf();
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->method('quoteInto')->willReturnCallback(
            static fn (string $text, string $value): string => str_replace('?', "'" . $value . "'", $text)
        );
        $connection->method('getCheckSql')->willReturnCallback(
            static fn (string $condition, string $true, string $false): string => "IF($condition, $true, $false)"
        );
        $collection = $this->createMock(Collection::class);
        foreach (['setFlag', 'setStoreId', 'addStoreFilter', 'addAttributeToFilter', 'addPriceData'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getSelect')->willReturn($select);
        $collection->method('getConnection')->willReturn($connection);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $feedWebsite = $this->createMock(Website::class);
        $feedWebsite->method('getCode')->willReturn('second');
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getWebsiteId')->willReturn(2);
        $feed = $this->createCompatibleMock(Feed::class, ['getStoreId', 'getConfig', 'getStore']);
        $feed->method('getStoreId')->willReturn(2);
        $feed->method('getStore')->willReturn($store);
        $feed->method('getConfig')->willReturnCallback(static fn (string $key, $default = null) => match ($key) {
            'filters_product_types' => ['simple', 'configurable', 'bundle', 'virtual', 'downloadable', 'grouped'],
            'categories_include_all_products' => true,
            default => $default,
        });
        $current = $this->createMock(Website::class);
        $current->method('getCode')->willReturn('base');
        $stores = $this->createMock(StoreManagerInterface::class);
        $stores->method('getWebsite')->willReturnCallback(
            static fn ($id = null) => $id === 2 ? $feedWebsite : $current
        );
        $inventory = $this->createMock(Api::class);
        $inventory->method('isSameStock')->with('second', 'base')->willReturn($sameStock);
        $stock = $this->createMock(Stock::class);
        $stock->expects(self::once())->method('addInStockFilterToCollection')->with($collection);

        (new CollectionProvider($factory, $stock, $inventory, $stores))->getCollection($feed);
    }

    /** @return array<string, array{bool, string}> */
    public static function priceIndexJoins(): array
    {
        return [
            'stock filter checked the stock of this website' => [
                true, "IF(price_index.entity_id IS NULL AND e.type_id = 'bundle', 1, 0)",
            ],
            'website with another stock' => [false, 'IF(price_index.entity_id IS NULL, 1, 0)'],
        ];
    }
}
