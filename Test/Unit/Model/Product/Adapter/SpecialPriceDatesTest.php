<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product\Adapter;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\Price;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ScopeInterface;
use Magento\Framework\App\ScopeResolverInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Stdlib\DateTime;
use Magento\Framework\Stdlib\DateTime\Timezone;
use MageOS\ShoppingFeed\Model\Product\Adapter\AdapterAbstract;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Bundle;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple;
use MageOS\ShoppingFeed\Model\Product\Helper;
use MageOS\ShoppingFeed\Test\Unit\Model\FrozenClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Special price dates against Magento's own price model and timezone classes, on a frozen clock.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class SpecialPriceDatesTest extends TestCase
{
    /** @var string */
    private string $defaultTimezone = 'UTC';

    protected function setUp(): void
    {
        // Magento runs PHP in UTC, and its price dates rely on that. Its unit test configuration does not.
        $this->defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        FrozenClock::$now = null;
        date_default_timezone_set($this->defaultTimezone);
    }

    /** @dataProvider activeCases */
    #[DataProvider('activeCases')]
    public function testSpecialPriceIsActiveExactlyWhenMagentoSellsAtIt(
        string $now,
        ?string $from,
        ?string $to,
        bool $active
    ): void {
        $adapter = $this->adapter($now, $from, $to);
        self::assertSame($active ? 79.99 : 99.99, $this->magentoFinalPrice($adapter), 'Magento reference price');
        self::assertSame($active, $adapter->hasSpecialPrice());
        self::assertSame($active, is_array($adapter->getSalePriceEffectiveDates()));
    }

    /** @return array<string, array{string, ?string, ?string, bool}> */
    public static function activeCases(): array
    {
        $day = '2026-12-26 00:00:00';
        return [
            'during the last day' => ['2026-12-26T11:33:00-05:00', null, $day, true],
            'last second of the last day' => ['2026-12-26T23:59:59-05:00', null, $day, true],
            'after the last day' => ['2026-12-27T00:00:01-05:00', null, $day, false],
            'before the last day' => ['2026-12-25T12:00:00-05:00', null, $day, true],
            'evening before the first day, already that day in UTC' => ['2026-12-25T19:30:00-05:00', $day, null, false],
            'last second before the first day' => ['2026-12-25T23:59:59-05:00', $day, null, false],
            'first second of the first day' => ['2026-12-26T00:00:00-05:00', $day, null, true],
            'one day only' => ['2026-12-26T18:00:00-05:00', $day, $day, true],
            'no dates' => ['2026-12-26T12:00:00-05:00', null, null, true],
            'open end that started over five years ago' => [
                '2026-12-26T12:00:00-05:00', '2019-01-01 00:00:00', null, true,
            ],
            'end of the 23-hour day' => ['2026-03-08T23:59:59-04:00', null, '2026-03-08 00:00:00', true],
            'after the 23-hour day' => ['2026-03-09T00:00:01-04:00', null, '2026-03-08 00:00:00', false],
            'end of the 25-hour day' => ['2026-11-01T23:59:59-05:00', null, '2026-11-01 00:00:00', true],
            'after the 25-hour day' => ['2026-11-02T00:00:01-05:00', null, '2026-11-01 00:00:00', false],
        ];
    }

    /** @dataProvider rangeCases */
    #[DataProvider('rangeCases')]
    public function testEffectiveDatesCoverWholeStoreDays(
        string $now,
        ?string $from,
        ?string $to,
        string $start,
        string $end
    ): void {
        $dates = $this->adapter($now, $from, $to)->getSalePriceEffectiveDates();
        self::assertIsArray($dates);
        self::assertSame($start, $dates['start']->format('c'));
        self::assertSame($end, $dates['end']->format('c'));
    }

    /** @return array<string, array{string, ?string, ?string, string, string}> */
    public static function rangeCases(): array
    {
        $now = '2026-12-26T11:33:51-05:00';
        return [
            'both dates' => [
                $now, '2026-12-20 00:00:00', '2026-12-26 00:00:00',
                '2026-12-20T00:00:00-05:00', '2026-12-26T23:59:59-05:00',
            ],
            'no start' => [
                $now, null, '2026-12-27 00:00:00',
                '2026-11-26T11:33:51-05:00', '2026-12-27T23:59:59-05:00',
            ],
            'no end' => [
                $now, '2026-12-20 00:00:00', null,
                '2026-12-20T00:00:00-05:00', '2031-12-20T00:00:00-05:00',
            ],
            'no end, started over five years ago' => [
                $now, '2019-01-01 00:00:00', null,
                '2019-01-01T00:00:00-05:00', '2029-01-01T00:00:00-05:00',
            ],
            'clocks go forward on the last day' => [
                '2026-03-08T12:00:00-04:00', '2026-03-08 00:00:00', '2026-03-08 00:00:00',
                '2026-03-08T00:00:00-05:00', '2026-03-08T23:59:59-04:00',
            ],
            'clocks go back on the last day' => [
                '2026-11-01T12:00:00-05:00', '2026-11-01 00:00:00', '2026-11-01 00:00:00',
                '2026-11-01T00:00:00-04:00', '2026-11-01T23:59:59-05:00',
            ],
            'end date with a time' => [
                $now, '2026-12-20 00:00:00', '2026-12-26 17:00:00',
                '2026-12-20T00:00:00-05:00', '2026-12-26T17:00:00-05:00',
            ],
        ];
    }

    /** @dataProvider midnightTransitions */
    #[DataProvider('midnightTransitions')]
    public function testRangeCoversDaysOnWhichClocksChangeAtMidnight(
        string $zone,
        string $now,
        string $to,
        string $end
    ): void {
        $adapter = $this->adapter($now, null, $to, $zone);
        self::assertTrue($adapter->hasSpecialPrice());
        $dates = $adapter->getSalePriceEffectiveDates();
        self::assertIsArray($dates);
        self::assertSame($end, $dates['end']->format('c'));
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function midnightTransitions(): array
    {
        return [
            'day without a midnight' => [
                'America/Santiago', '2026-09-06T12:00:00-03:00', '2026-09-06 00:00:00', '2026-09-06T23:59:59-03:00',
            ],
            'day before the one without a midnight' => [
                'America/Santiago', '2026-09-05T12:00:00-04:00', '2026-09-05 00:00:00', '2026-09-05T23:59:59-04:00',
            ],
            'day whose last hour repeats' => [
                'America/Santiago', '2026-04-04T12:00:00-03:00', '2026-04-04 00:00:00', '2026-04-04T23:59:59-04:00',
            ],
        ];
    }

    public function testEastOfUtcUsesTheSameLocalDays(): void
    {
        // 2026-12-26 08:00 in Tokyo is still 2026-12-25 in UTC.
        $adapter = $this->adapter(
            '2026-12-26T08:00:00+09:00',
            '2026-12-26 00:00:00',
            '2026-12-26 00:00:00',
            'Asia/Tokyo'
        );
        self::assertTrue($adapter->hasSpecialPrice());
        $dates = $adapter->getSalePriceEffectiveDates();
        self::assertIsArray($dates);
        self::assertSame('2026-12-26T00:00:00+09:00', $dates['start']->format('c'));
        self::assertSame('2026-12-26T23:59:59+09:00', $dates['end']->format('c'));
    }

    /** @dataProvider activeCases */
    #[DataProvider('activeCases')]
    public function testBundleFollowsTheSameDates(string $now, ?string $from, ?string $to, bool $active): void
    {
        $source = $this->adapter($now, $from, $to);
        $bundle = $this->getMockBuilder(Bundle::class)->disableOriginalConstructor()
            ->onlyMethods(['hasPriceByCatalogRules', 'getProductPrices'])->getMock();
        $bundle->method('hasPriceByCatalogRules')->willReturn(false);
        // A bundle can be cheaper for other reasons, so the dates alone must decide here.
        $bundle->method('getProductPrices')->willReturn(['sp_incl_tax' => 80.0, 'p_incl_tax' => 100.0]);
        // Everything the simple product has, so that older versions of the check also get as far as the dates.
        foreach (['product', 'helper', 'localeResolver', 'timezone', 'date'] as $name) {
            $property = new \ReflectionProperty(AdapterAbstract::class, $name);
            $property->setValue($bundle, $property->getValue($source));
        }

        self::assertSame($active, $bundle->hasSpecialPrice());
    }

    public function testExpiredSpecialPriceDoesNotHideATierPrice(): void
    {
        $adapter = $this->adapter('2026-12-27T12:00:00-05:00', null, '2026-12-26 00:00:00');
        $product = $adapter->getProduct();
        self::assertNotNull($product);
        $product->setData('tier_price', [[
            'cust_group' => 0, 'price_qty' => 1, 'price' => 90, 'website_price' => 90, 'website_id' => 0,
        ]]);
        self::assertTrue($adapter->hasSpecialPrice());
        self::assertFalse($adapter->getSalePriceEffectiveDates());
    }

    /**
     * Magento evaluates special prices in the default timezone, whatever the website overrides.
     */
    private function adapter(string $now, ?string $from, ?string $to, string $zone = 'America/New_York'): Simple
    {
        FrozenClock::$now = (new \DateTimeImmutable($now))->getTimestamp();
        $admin = $this->createMock(ScopeInterface::class);
        $scopes = $this->createMock(ScopeResolverInterface::class);
        $scopes->method('getScope')->with('admin')->willReturn($admin);
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            static fn ($path, $type, $scope) => $scope === $admin || $scope === 'admin' ? $zone : 'Pacific/Kiritimati'
        );
        $arguments = [
            $scopes, $this->createMock(ResolverInterface::class), new DateTime(), $config,
            'store', 'general/locale/timezone',
        ];
        // Later Magento versions also take a formatter factory, which these tests do not use.
        $timezone = (new \ReflectionClass(Timezone::class))->newInstanceWithoutConstructor();
        $constructor = new \ReflectionMethod(Timezone::class, '__construct');
        foreach (array_slice($constructor->getParameters(), count($arguments)) as $parameter) {
            /** @var \ReflectionNamedType $type */
            $type = $parameter->getType();
            /** @var class-string $class */
            $class = $type->getName();
            $arguments[] = $this->createMock($class);
        }
        $constructor->invokeArgs($timezone, $arguments);
        $priceModel = $this->getMockBuilder(Price::class)->disableOriginalConstructor()
            ->onlyMethods(['getAllCustomerGroupsId'])->getMock();
        $priceModel->method('getAllCustomerGroupsId')->willReturn(32000);
        $priceClass = new \ReflectionClass(Price::class);
        $priceClass->getProperty('_localeDate')->setValue($priceModel, $timezone);
        if ($priceClass->hasProperty('specialPriceService')) {
            /** @var class-string $service */
            $service = 'Magento\\Catalog\\Model\\Pricing\\SpecialPriceService';
            $priceClass->getProperty('specialPriceService')->setValue($priceModel, new $service());
        }

        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getPriceModel', 'getFinalPrice', 'getStore'])->getMock();
        $product->method('getPriceModel')->willReturn($priceModel);
        $product->method('getStore')->willReturn($this->createMock(\Magento\Store\Model\Store::class));
        $product->setData([
            'price' => 99.99, 'special_price' => 79.99, 'special_from_date' => $from, 'special_to_date' => $to,
            'tier_price' => [],
        ]);
        $product->method('getFinalPrice')->willReturnCallback(
            static fn () => $priceModel->calculateSpecialPrice(99.99, 79.99, (string)$from, (string)$to, 'admin')
        );

        $adapter = $this->getMockBuilder(Simple::class)->disableOriginalConstructor()
            ->onlyMethods(['hasPriceByCatalogRules'])->getMock();
        $adapter->method('hasPriceByCatalogRules')->willReturn(false);
        foreach ([
            'product' => $product,
            'helper' => $this->createMock(Helper::class),
            'localeResolver' => $this->createMock(\Magento\Framework\Locale\Resolver::class),
            'timezone' => $timezone,
            'date' => new DateTime(),
        ] as $property => $value) {
            (new \ReflectionProperty(Simple::class, $property))->setValue($adapter, $value);
        }
        return $adapter;
    }

    private function magentoFinalPrice(Simple $adapter): float
    {
        $product = $adapter->getProduct();
        self::assertNotNull($product);
        return (float)$product->getFinalPrice();
    }
}
