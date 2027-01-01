<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product\Adapter;

use Magento\Framework\DataObject;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Source\Product\AssociatedMode;
use MageOS\ShoppingFeed\Model\FeedTypes\Config;
use MageOS\ShoppingFeed\Model\Product\Adapter\AdapterAbstract;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Configurable;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple;
use PHPUnit\Framework\TestCase;

/**
 * A column mapped more than once: what each adapter hands to the writers for it.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class RepeatedColumnValuesTest extends TestCase
{
    private const COLUMNS = [
        ['column' => 'extra', 'attribute' => 'first'],
        ['column' => 'id', 'attribute' => 'sku'],
        ['column' => 'extra', 'attribute' => 'second'],
        ['column' => 'extra', 'attribute' => 'third'],
    ];

    /**
     * @dataProvider values
     * @param array<string, mixed> $mapped value of each mapping, by its attribute
     * @param mixed $delimited the "extra" column of a delimited row
     * @param mixed $xml the "extra" column of an XML row
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function testEachAdapterKeepsOneEntryForEachMappingInDelimitedOutput(
        array $mapped,
        mixed $delimited,
        mixed $xml
    ): void {
        foreach (['delimited' => $delimited, 'xml' => $xml] as $format => $extra) {
            $expected = ['extra' => $extra, 'id' => 'SKU'];
            $feed = $this->feed($format);

            $simple = $this->adapter(Simple::class, $feed, $mapped, ['isDuplicate']);
            self::assertSame([$expected], $simple->internalMap(), "simple product, $format");

            $child = $this->adapter(Simple::class, $feed, $mapped, ['isDuplicate', 'isSkipped']);
            $parent = $this->adapter(
                Configurable::class,
                $feed,
                $mapped,
                ['getAssociatedProductsMode', 'getAssociatedMapInheritance']
            );
            $parent->method('getAssociatedProductsMode')->willReturn(AssociatedMode::BOTH_PARENT_ASSOCIATED);
            $parent->method('getAssociatedMapInheritance')->willReturn([]);
            $parent->setData('associated_product_adapters', [$child]);
            self::assertSame([$expected, $expected], $parent->internalMap(), "parent and child rows, $format");
        }
    }

    /** @return array<string, array{array<string, mixed>, mixed, mixed}> */
    public static function values(): array
    {
        return [
            'scalars' => [
                ['first' => 'A', 'second' => 'B', 'third' => 'C'], ['A', 'B', 'C'], ['A', 'B', 'C'],
            ],
            'the first mapping returns a list' => [
                ['first' => ['Red', 'Blue'], 'second' => 'Green', 'third' => 'C'],
                [['Red', 'Blue'], 'Green', 'C'],
                ['Red', 'Blue', 'Green', 'C'],
            ],
            'the first mapping returns an empty list' => [
                ['first' => [], 'second' => 'Green', 'third' => 'C'], [[], 'Green', 'C'], ['Green', 'C'],
            ],
            'the first mapping returns no value' => [
                ['first' => null, 'second' => 'Green', 'third' => 'C'], [null, 'Green', 'C'], ['Green', 'C'],
            ],
            'a later mapping returns a list' => [
                ['first' => 'A', 'second' => ['Red', 'Blue'], 'third' => 'C'],
                ['A', ['Red', 'Blue'], 'C'],
                ['A', ['Red', 'Blue'], 'C'],
            ],
            'a blank value' => [
                ['first' => '', 'second' => 0, 'third' => ''], ['', 0, ''], ['', 0, ''],
            ],
        ];
    }

    public function testTheFormatFollowsTheFeedOfAReusedAdapter(): void
    {
        $mapped = ['first' => ['Red', 'Blue'], 'second' => 'Green', 'third' => 'C'];
        $adapter = $this->adapter(Simple::class, $this->feed('delimited'), $mapped, ['isDuplicate']);
        self::assertSame([['Red', 'Blue'], 'Green', 'C'], $adapter->internalMap()[0]['extra']);

        $adapter->setFeed($this->feed('xml'));
        self::assertSame(['Red', 'Blue', 'Green', 'C'], $adapter->internalMap()[0]['extra']);
    }

    private function feed(string $format): Feed
    {
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()
            ->onlyMethods(['getColumnsMap', 'getStore'])->getMock();
        $feed->method('getColumnsMap')->willReturn(self::COLUMNS);
        $feed->setData(['id' => 1, 'type' => 'generic', 'config' => new DataObject([
            'output_params_format' => $format,
            // The stock of the associated products does not matter here.
            'filters_add_out_of_stock' => 1,
        ])]);
        return $feed;
    }

    /**
     * @template T of AdapterAbstract
     * @param class-string<T> $class
     * @param array<string, mixed> $mapped
     * @param list<non-empty-string> $stubs methods that return false
     * @return T&\PHPUnit\Framework\MockObject\MockObject
     */
    private function adapter(string $class, Feed $feed, array $mapped, array $stubs): AdapterAbstract
    {
        $stubs[] = 'isExcludedByConditions';
        $adapter = $this->getMockBuilder($class)->disableOriginalConstructor()
            ->onlyMethods(['getMapValue', ...$stubs])->getMock();
        $adapter->method('getMapValue')->willReturnCallback(
            static fn (array $column) => $column['attribute'] === 'sku' ? 'SKU' : $mapped[$column['attribute']]
        );
        foreach ($stubs as $method) {
            if (!in_array($method, ['getAssociatedProductsMode', 'getAssociatedMapInheritance'], true)) {
                $adapter->method($method)->willReturn(false);
            }
        }
        $types = $this->createMock(Config::class);
        $types->method('getDirective')->willReturn([]);
        foreach (['feed' => $feed, 'feedTypesConfig' => $types] as $name => $value) {
            (new \ReflectionProperty($adapter, $name))->setValue($adapter, $value);
        }
        return $adapter;
    }
}
