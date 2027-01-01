<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Source\Product\AssociatedMode;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\FeedTypes\Config;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Factory;
use MageOS\ShoppingFeed\Test\Integration\Fixture\ListValue;
use PHPUnit\Framework\TestCase;

/**
 * A column mapped more than once, generated from a saved feed to the published file and to Test Feed.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class RepeatedColumnsTest extends TestCase
{
    private const LIST = 'directive_test_list';
    private const STATIC = 'directive_static_value';

    protected function setUp(): void
    {
        $types = Bootstrap::getObjectManager()->get(Config::class);
        $directive = $types->getDirective('generic', self::STATIC);
        $directive['mappers']['default']['type'] = ListValue::class;
        $types->merge(['feed' => ['generic' => ['directives' => [self::LIST => $directive]]]]);
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @dataProvider firstValues
     * @param string[] $list
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('firstValues')]
    public function testAListFromTheFirstMappingStaysInItsCell(array $list, string $cell): void
    {
        $feed = $this->feed([['extra', self::LIST, $list], ['id', 'sku', ''], ['extra', self::STATIC, 'Green']]);

        self::assertSame(["extra\tid\textra", "$cell\tsimple\tGreen"], $this->publish($feed));
        self::assertSame(
            [[['extra', $cell], ['id', 'simple'], ['extra', 'Green']]],
            $this->preview($feed, 'simple')
        );
    }

    /**
     * XML writes one element for each value, grouped by column, as it did before delimited cells were fixed.
     *
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @dataProvider lists
     * @param string[] $list
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testXmlOutputKeepsOneElementForEachValue(array $list): void
    {
        $feed = $this->feed(
            [['extra', self::LIST, $list], ['id', 'sku', ''], ['extra', self::STATIC, 'Green']],
            ['output_params_format' => 'xml', 'output_params_xml_header' => '<products>',
                'output_params_xml_item' => 'product', 'output_params_xml_footer' => '</products>'],
            'xml'
        );
        $extra = '';
        foreach ([...$list, 'Green'] as $value) {
            $extra .= "<extra>$value</extra>";
        }

        self::assertSame(
            ['<products>', "<product>$extra<id>simple</id></product>", '</products>'],
            $this->publish($feed)
        );
    }

    /** @return array<string, array{string[], string}> */
    public static function firstValues(): array
    {
        return ['a list' => [['Red', 'Blue'], 'Red,Blue'], 'an empty list' => [[], '']];
    }

    /** @return array<string, array{string[]}> */
    public static function lists(): array
    {
        return ['a list' => [['Red', 'Blue']], 'an empty list' => [[]]];
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testParentAndChildRowsKeepTheListInItsCell(): void
    {
        $feed = $this->feed([
            ['extra', self::LIST, ['Red', 'Blue']], ['id', 'sku', ''], ['extra', self::STATIC, 'Green'],
        ], ['configurable_associated_products_mode' => AssociatedMode::BOTH_PARENT_ASSOCIATED]);

        self::assertSame([
            "extra\tid\textra",
            "Red,Blue\tconfigurable\tGreen",
            "Red,Blue\tsimple_10\tGreen",
            "Red,Blue\tsimple_20\tGreen",
        ], $this->publish($feed));
    }

    /**
     * Modifiers run on each value of a cell, and Append leaves the empty cell of a repeated column empty (#58).
     *
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAppendKeepsTheEmptyCellOfARepeatedColumn(): void
    {
        $feed = $this->feed(
            [
                ['extra', self::LIST, ['Red', 'Blue']], ['id', 'sku', ''],
                ['extra', self::STATIC, ''], ['extra', self::STATIC, 'Green'],
            ],
            ['filters_column_modifiers' => [['column' => 'extra', 'operation' => 'append', 'value' => '!']]]
        );

        self::assertSame(["extra\tid\textra\textra", "Red!,Blue!\tsimple\t\tGreen!"], $this->publish($feed));
        self::assertSame(
            [[['extra', 'Red!,Blue!'], ['id', 'simple'], ['extra', ''], ['extra', 'Green!']]],
            $this->preview($feed, 'simple')
        );
    }

    /**
     * Feed::validate() accepts any scalar column name, so a feed saved through the model can hold one.
     *
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAScalarHeadingSavedThroughTheModelStillGenerates(): void
    {
        $feed = $this->feed([['id', 'sku', ''], [true, self::STATIC, 'x']]);
        self::assertSame([true], array_slice(array_column($feed->getColumnsMap(), 'column'), 1));

        self::assertSame(["id\t1", "simple\tx"], $this->publish($feed));
        self::assertSame([[['id', 'simple'], [true, 'x']]], $this->preview($feed, 'simple'));
        self::assertSame(
            (string)Status::STATUS_COMPLETED,
            (string)$this->reload($feed)->getStatus()
        );
    }

    /**
     * Save a Generic feed and read it back, as generation does.
     *
     * @param array<int, array{mixed, string, mixed}> $columns column, attribute or directive, param
     * @param array<string, mixed> $config
     */
    private function feed(array $columns, array $config = [], string $extension = 'txt'): Feed
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class)->setType('generic')->setStoreId(1)
            ->setName('Repeated columns regression')->setStatus(0)->setUseMicrodata(0)
            ->setSchedules([])->setUploads([]);
        $map = [];
        foreach ($columns as [$column, $attribute, $param]) {
            $map[] = ['column' => $column, 'attribute' => $attribute, 'param' => $param, 'order' => count($map)];
        }
        $feed->getConfig()->addData($config + [
            'file_feed' => 'repeated_columns_' . bin2hex(random_bytes(4)) . '.' . $extension,
            'shipping_cache_enabled' => 0,
            'filters_skip_column_empty' => [],
            'categories_include_all_products' => 1,
            'general_complex_duplicates_check' => 1,
            'columns_product_columns' => $map,
        ]);
        $feed->save();
        return $this->reload($feed);
    }

    private function reload(Feed $feed): Feed
    {
        return Bootstrap::getObjectManager()->create(Feed::class)->load($feed->getId());
    }

    /**
     * Generate the feed file and return its lines.
     *
     * @return string[]
     */
    private function publish(Feed $feed): array
    {
        /** @var Generator $generator */
        $generator = Bootstrap::getObjectManager()->get(Factory::class)->create($feed);
        $generator->run();
        $file = $generator->getFeedFile();
        self::assertFileExists($file);
        $content = (string)file_get_contents($file);
        unlink($file);
        return explode(PHP_EOL, rtrim(ltrim($content, Generator::UTF8_BOM), PHP_EOL));
    }

    /**
     * Test Feed rows for one SKU, each cell as [label, value].
     *
     * @return array<int, array<int, array{mixed, mixed}>>
     */
    private function preview(Feed $feed, string $sku): array
    {
        $generator = Bootstrap::getObjectManager()->get(Factory::class)->create($feed, null, $sku);
        $generator->run();
        return array_map(
            static fn (array $row): array => array_map(
                static fn (array $cell): array => [$cell['label'], $cell['value']],
                $row
            ),
            array_values($generator->getTestOutput())
        );
    }
}
