<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Promotions;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote\ItemFactory;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Promotions\Provider;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Collection;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Map;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ProviderTest extends TestCase
{
    public function testExcludedPromotionRulesAreNeverLookedUpOrReferenced(): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getConfig')->willReturnCallback(static fn ($key) => $key === 'promotions_enabled'
            ? true : ['hash' => 'test', 'counter' => 1,
                'promotion' => [12 => ['include' => 0], 34 => ['include' => false]]]);
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::never())->method('getPromotionRules');
        $provider = $this->createProvider($collection, $this->createMock(ItemFactory::class));
        $provider->setFeed($feed);
        self::assertSame([], $provider->getPromotionIds($this->createMock(\Magento\Catalog\Model\Product::class)));
    }

    public function testEachGenerationReadsTheRulesAndProductsAgain(): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getConfig')->willReturnCallback(static fn ($key) => $key === 'promotions_enabled'
            ? true : ['hash' => 'test', 'counter' => 1, 'promotion' => [12 => ['include' => 1]]]);
        $inCategory = [1 => true, 2 => false];
        $actions = $this->createMock(\Magento\SalesRule\Model\Rule\Condition\Product\Combine::class);
        $actions->method('validate')->willReturnCallback(
            static function ($item) use (&$inCategory): bool {
                return $inCategory[$item->getData('product')->getId()];
            }
        );
        $rule = $this->createMock(\Magento\SalesRule\Model\Rule::class);
        $rule->method('getId')->willReturn(12);
        $rule->method('getActions')->willReturn($actions);
        $rules = $this->createMock(\Magento\SalesRule\Model\ResourceModel\Rule\Quote\Collection::class);
        $rules->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$rule]));
        $collection = $this->createMock(Collection::class);
        $collection->expects(self::exactly(2))->method('getPromotionRules')->willReturn($rules);
        $items = $this->createMock(ItemFactory::class);
        $items->method('create')->willReturnCallback(function () {
            $item = $this->getMockBuilder(\Magento\Quote\Model\Quote\Item::class)->disableOriginalConstructor()
                ->onlyMethods(['setProduct'])->getMock();
            $item->method('setProduct')
                ->willReturnCallback(static fn ($product) => $item->setData('product', $product));
            return $item;
        });
        $provider = $this->createProvider($collection, $items);
        $ids = function (int $productId) use ($provider, $feed): array {
            $product = $this->createMock(\Magento\Catalog\Model\Product::class);
            $product->method('getId')->willReturn($productId);
            // The mapper does this for every product.
            return $provider->setFeed($feed)->getPromotionIds($product);
        };
        self::assertSame([[12 => 'PROMO_1_12'], []], [$ids(1), $ids(2)]);

        $inCategory = [1 => false, 2 => true];
        self::assertSame([[12 => 'PROMO_1_12'], []], [$ids(1), $ids(2)], 'A generation looks at a product once.');

        $provider->clearPromotionCache();
        self::assertSame([[], [12 => 'PROMO_1_12']], [$ids(1), $ids(2)]);
    }

    /** @dataProvider malformedWidgetConfiguration */
    #[DataProvider('malformedWidgetConfiguration')]
    public function testMalformedWidgetConfigurationDoesNotBreakRuleValidation($config): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getConfig')->willReturn($config);
        $rules = $this->createMock(\Magento\SalesRule\Model\ResourceModel\Rule\Quote\Collection::class);
        $rules->method('getAllIds')->willReturn([]);
        $collection = $this->createMock(Collection::class);
        $collection->method('getPromotionRules')->willReturn($rules);
        $collection->expects($this->never())->method('updatePromotionsData');
        $provider = (new \ReflectionClass(Provider::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Provider::class, 'promotionsCollection'))->setValue($provider, $collection);
        $provider->setFeed($feed);
        self::assertSame($provider, $provider->validateGooglePromotions());
    }

    public static function malformedWidgetConfiguration(): array
    {
        return [[null], [''], [['promotion' => 'invalid']], [['promotion' => 1]]];
    }

    public function testMultipleIncludedRulesAreFilteredAsSeparateIds(): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $config = [
            'promotions_enabled' => true,
            'promotions_provider_widget' => [
                'hash' => 'test', 'counter' => 1,
                'promotion' => [12 => ['include' => 1], 34 => ['include' => 1]],
            ],
        ];
        $feed->method('getConfig')->willReturnCallback(static fn($key) => $config[$key] ?? null);
        $rules = $this->createMock(\Magento\SalesRule\Model\ResourceModel\Rule\Quote\Collection::class);
        $rules->expects($this->once())->method('addFieldToFilter')
            ->with('rule_id', ['in' => [12, 34]])->willReturnSelf();
        $rules->method('getIterator')->willReturn(new \ArrayIterator([]));
        $collection = $this->createMock(Collection::class);
        $collection->method('getPromotionRules')->with($feed)->willReturn($rules);
        $provider = $this->createProvider($collection, $this->createMock(ItemFactory::class));
        $provider->setFeed($feed);
        $product = $this->createMock(\Magento\Catalog\Model\Product::class);
        $product->method('getId')->willReturn(1);
        $this->assertSame([], $provider->getPromotionIds($product));
    }

    private function createProvider(Collection $collection, ItemFactory $items): Provider
    {
        return new Provider(
            $this->createMock(JsonHelper::class),
            $this->createMock(StoreManagerInterface::class),
            $items,
            $this->createMock(DirectoryList::class),
            $this->createMock(ObjectManagerInterface::class),
            new Map($this->createMock(\Magento\Framework\Serialize\SerializerInterface::class)),
            $collection,
            $this->createMock(OutputPath::class),
            $this->createMock(File::class)
        );
    }
}
