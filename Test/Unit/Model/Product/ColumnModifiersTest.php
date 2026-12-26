<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use Magento\Framework\DataObject;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Generator\Cache;
use MageOS\ShoppingFeed\Model\Product\Filter;
use MageOS\ShoppingFeed\Model\Product\ModifierChain;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ColumnModifiersTest extends TestCase
{
    public function testCleaningPreservesMarkupForExplicitChainAndLimitsFinalValue(): void
    {
        $filter = $this->filter([
            ['column' => 'escaped', 'operation' => 'escape'],
            ['column' => 'plain', 'operation' => 'strip_tags'],
            ['column' => 'title', 'operation' => 'prepend', 'value' => 'AB ']
        ], ['filters_output_limit' => [['column' => 'title', 'limit' => 6]]]);
        $row = [];
        foreach (['escaped', 'plain', 'legacy', 'title'] as $column) {
            $row[$column] = $filter->cleanField('<b>Hello</b>', ['column' => $column]);
        }
        self::assertSame('Hello', $row['legacy']);
        self::assertSame('<b>Hello</b>', $row['escaped']);
        self::assertSame('Hello', $row['title']);
        self::assertSame([[
            'escaped' => '&lt;b&gt;Hello&lt;/b&gt;', 'plain' => 'Hello', 'legacy' => 'Hello', 'title' => 'AB Hel'
        ]], $filter->modifyRows([$row]));
    }

    public function testRepeatedCellsSeparatorsAndUnmodifiedColumns(): void
    {
        $filter = $this->filter([
            ['column' => 'links', 'operation' => 'secure_url'],
            ['column' => 'title', 'operation' => 'append', 'value' => "\tline\nbreak"]
        ]);
        self::assertSame([[
            'links' => ['https://a.test', 'https://b.test'], 'title' => 'A line break', 'zero' => 0
        ]], $filter->modifyRows([['links' => ['http://a.test', '//b.test'], 'title' => 'A', 'zero' => 0]]));
    }

    public function testNoModifiersPreservesRowsExactlyAndLegacyLimit(): void
    {
        $filter = $this->filter([], ['filters_output_limit' => [['column' => 'title', 'limit' => 3]]]);
        self::assertSame('Hel', $filter->cleanField('Hello', ['column' => 'title']));
        $rows = [['number' => 1.25, 'empty' => null, 'repeated' => ['A', 'B']]];
        self::assertSame($rows, $filter->modifyRows($rows));
    }

    public function testModifiedValuesRoundTripThroughTheRealCsvWriter(): void
    {
        $feed = $this->feed([
            ModifierChain::CONFIG_KEY => [
                ['column' => 'title', 'operation' => 'append', 'value' => ', "café"'],
                ['column' => 'html', 'operation' => 'escape']
            ],
            'output_params_delimiter' => ',',
            'columns_product_columns' => [
                ['column' => 'title', 'attribute' => 'name', 'order' => 1],
                ['column' => 'html', 'attribute' => 'description', 'order' => 2]
            ]
        ]);
        $filter = Modifiers::filter()->setFeed($feed);
        $row = $filter->modifyRows([['title' => 'Red', 'html' => '<b>A & B</b>']])[0];
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        (new \ReflectionProperty($generator, 'feed'))->setValue($generator, $feed);
        $driver = new \Magento\Framework\Filesystem\Driver\File();
        (new \ReflectionProperty($generator, 'fileDriver'))->setValue($generator, $driver);
        $handle = $driver->fileOpen('php://temp', 'w+');
        $generator->setData('temporary_handle', $handle);
        try {
            (new \ReflectionMethod($generator, 'writeFeed'))->invoke($generator, $row);
            rewind($handle);
            $output = stream_get_contents($handle);
            self::assertSame(['Red, "café"', '&lt;b&gt;A &amp; B&lt;/b&gt;'], str_getcsv(trim($output), ',', '"', ''));
        } finally {
            $generator->unsetData('temporary_handle');
            $driver->fileClose($handle);
        }
    }

    public function testMalformedStoredFalseIsRejectedAtGeneration(): void
    {
        $filter = Modifiers::filter()->setFeed($this->feed([ModifierChain::CONFIG_KEY => false]));
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $filter->modifyRows([['x' => 'value']]);
    }

    public function testFeedBindingInvalidatesCompiledChains(): void
    {
        $filter = $this->filter([['column' => 'x', 'operation' => 'append', 'value' => 'first']]);
        self::assertSame([['x' => 'first']], $filter->modifyRows([['x' => '']]));
        $filter->setFeed($this->feed([]));
        self::assertSame([['x' => '']], $filter->modifyRows([['x' => '']]));
    }

    public function testAdapterAppliesChainAfterFormattingBeforeEmptyChecks(): void
    {
        $feed = $this->feed([ModifierChain::CONFIG_KEY => [
            ['column' => 'title', 'operation' => 'prepend', 'value' => 'prefix '],
            ['column' => 'price', 'operation' => 'price']
        ], 'filters_skip_column_empty' => ['title']]);
        $filter = Modifiers::filter()->setFeed($feed);
        $adapter = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class)
            ->disableOriginalConstructor()->onlyMethods(['getAdditionalProcessors', 'filterAndFormatRows'])->getMock();
        $adapter->method('getAdditionalProcessors')->willReturn([]);
        $adapter->expects(self::once())->method('filterAndFormatRows')->with([
            ['title' => '', 'price' => 12.3], ['title' => 'child', 'price' => 2]
        ])->willReturn([['title' => '', 'price' => '12.30'], ['title' => 'child', 'price' => '2.00']]);
        foreach (['feed' => $feed, 'filter' => $filter, 'cache' => new Cache()] as $name => $value) {
            (new \ReflectionProperty($adapter, $name))->setValue($adapter, $value);
        }
        $adapter->setData('store_currency_code', 'CAD');
        $result = (new \ReflectionMethod($adapter, 'afterMap'))->invoke($adapter, [
            ['title' => '', 'price' => 12.3], ['title' => 'child', 'price' => 2]
        ]);
        self::assertSame([
            ['title' => 'prefix ', 'price' => '12.30 CAD'], ['title' => 'prefix child', 'price' => '2.00 CAD']
        ], $result);
    }

    public function testRepeatedColumnFormatsEachValueWithItsOwnDirective(): void
    {
        $feed = $this->feed(['columns_product_columns' => [
            ['column' => 'price', 'attribute' => 'directive_price', 'order' => 1],
            ['column' => 'price', 'attribute' => 'name', 'order' => 2],
            ['column' => 'price', 'attribute' => 'directive_price', 'order' => 3],
        ]]);
        $types = $this->createMock(\MageOS\ShoppingFeed\Model\FeedTypes\Config::class);
        $types->method('isAllowedDirective')->willReturnCallback(
            static fn ($type, $attribute): bool => $attribute === 'directive_price'
        );
        $types->method('getDirective')->willReturn(['name' => 'directive_price']);
        $formatter = $this->createMock(\MageOS\ShoppingFeed\Model\Product\Formatter\Price\Currency::class);
        $formatter->method('setColumn')->willReturnSelf();
        $formatter->method('run')->willReturnCallback(
            static fn ($value): string => is_numeric($value) ? $value . ' USD' : ''
        );
        $formatters = $this->createMock(\MageOS\ShoppingFeed\Model\Product\Formatter\FormatterFactory::class);
        $formatters->method('getFormatterData')->willReturn(['type' => 'currency']);
        $formatters->method('create')->willReturn($formatter);
        $adapter = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        foreach ([
            'feed' => $feed, 'feedTypesConfig' => $types, 'formatterFactory' => $formatters,
            'mapperFactory' => $this->createMock(\MageOS\ShoppingFeed\Model\Product\Mapper\MapperFactory::class),
        ] as $name => $value) {
            (new \ReflectionProperty($adapter, $name))->setValue($adapter, $value);
        }

        $rows = (new \ReflectionMethod($adapter, 'filterAndFormatRows'))->invoke(
            $adapter,
            [['price' => ['10.00', 'Red', '12.00']]]
        );

        self::assertSame([['price' => ['10.00 USD', 'Red', '12.00 USD']]], $rows);
    }

    public function testInvalidTextRejectsOnlyItsOwnVariantRow(): void
    {
        $feed = $this->feed([ModifierChain::CONFIG_KEY => [
            ['column' => 'title', 'operation' => 'uppercase'],
        ]]);
        $filter = Modifiers::filter()->setFeed($feed);
        $rows = $filter->modifyRows([
            ['id' => 'parent', 'title' => 'jacket'],
            ['id' => 'bad-variant', 'title' => "bad\xC3\x28text"],
            ['id' => 'good-variant', 'title' => 'jacket m'],
        ]);
        self::assertSame(['id' => 'parent', 'title' => 'JACKET'], $rows[0]);
        self::assertSame(['id' => 'bad-variant', 'title' => "bad\xC3\x28text"], $rows[1]);
        self::assertSame([1 => 'Invalid UTF-8 text in column title.'], $filter->takeRejections());
        self::assertSame([], $filter->takeRejections());
        self::assertSame(['id' => 'good-variant', 'title' => 'JACKET M'], $rows[2]);
    }

    public function testAdapterWrapsOnlyTheRejectedRow(): void
    {
        $feed = $this->feed([ModifierChain::CONFIG_KEY => [['column' => 'title', 'operation' => 'uppercase']]]);
        $filter = Modifiers::filter()->setFeed($feed);
        $adapter = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class)
            ->disableOriginalConstructor()->onlyMethods(['getAdditionalProcessors', 'filterAndFormatRows'])->getMock();
        $adapter->method('getAdditionalProcessors')->willReturn([]);
        $adapter->method('filterAndFormatRows')->willReturnArgument(0);
        foreach (['feed' => $feed, 'filter' => $filter, 'cache' => new Cache()] as $name => $value) {
            (new \ReflectionProperty($adapter, $name))->setValue($adapter, $value);
        }
        $result = (new \ReflectionMethod($adapter, 'afterMap'))->invoke($adapter, [
            ['title' => 'jacket'], ['title' => "bad\xC3\x28text"],
        ]);
        self::assertSame(['title' => 'JACKET'], $result[0]);
        self::assertInstanceOf(\MageOS\ShoppingFeed\Model\Output\RejectedRow::class, $result[1]);
        self::assertSame('Invalid UTF-8 text in column title.', $result[1]->reason);
    }

    public function testMappingFailureStillClearsTheRowCache(): void
    {
        $cache = new Cache();
        $cache->setCache('row', ['title' => 'previous product']);
        $adapter = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class)
            ->disableOriginalConstructor()->onlyMethods(['internalMap'])->getMock();
        $adapter->method('internalMap')->willThrowException(
            new \MageOS\ShoppingFeed\Model\Output\InvalidValueException(__('Invalid compound value.'))
        );
        (new \ReflectionProperty($adapter, 'cache'))->setValue($adapter, $cache);
        try {
            $adapter->map();
            self::fail('Expected the mapping failure to propagate.');
        } catch (\MageOS\ShoppingFeed\Model\Output\InvalidValueException $exception) {
            self::assertSame([], $cache->getCache('row'));
        }
    }

    public function testSaveReloadTransportPreservesOrderLiteralTextAndClearing(): void
    {
        $form = new \MageOS\ShoppingFeed\Model\Adminhtml\FeedFormData();
        $data = $form->decode($form->encodeForProvider(['config' => [ModifierChain::CONFIG_KEY => [
            ['column' => 'x', 'operation' => 'uppercase', 'position' => 2, 'record_id' => '1'],
            ['column' => 'x', 'operation' => 'prepend', 'value' => '${ literal } 0 ', 'position' => 1]
        ]]]));
        $expected = [
            ['column' => 'x', 'operation' => 'prepend', 'value' => '${ literal } 0 '],
            ['column' => 'x', 'operation' => 'uppercase']
        ];
        self::assertSame($expected, $data['config'][ModifierChain::CONFIG_KEY]);
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()
            ->onlyMethods(['getSchedules', 'getUploads'])->getMock();
        $feed->method('getSchedules')->willReturn([]);
        $feed->method('getUploads')->willReturn([]);
        $feed->setData('config', new DataObject($data['config']));
        $reopened = $form->project($feed, [ModifierChain::CONFIG_KEY]);
        self::assertSame(1, $reopened['config'][ModifierChain::CONFIG_KEY][0]['position']);
        $decoded = $form->decode($form->encodeForProvider($reopened));
        self::assertSame($expected, $decoded['config'][ModifierChain::CONFIG_KEY]);
        $feed->getConfig()->setData(ModifierChain::CONFIG_KEY, null);
        $observer = new \Magento\Framework\Event\Observer([
            'event' => new \Magento\Framework\Event(['object' => $feed])
        ]);
        (new \MageOS\ShoppingFeed\Observer\ValidateColumnModifiers(Modifiers::chain()))->execute($observer);
        self::assertSame([], $feed->getConfig(ModifierChain::CONFIG_KEY, []));
    }

    public function testNonUtf8TextUsesTheOutputEncodingAndCharacterLimit(): void
    {
        $filter = $this->filter([
            ['column' => 'x', 'operation' => 'prepend', 'value' => 'café '],
            ['column' => 'x', 'operation' => 'uppercase']
        ], ['output_params_encoding' => 'ISO-8859-1', 'filters_output_limit' => [['column' => 'x', 'limit' => 6]]]);
        $value = mb_convert_encoding('déjà', 'ISO-8859-1', 'UTF-8');
        $result = $filter->modifyRows([['x' => $value]])[0]['x'];
        self::assertSame('CAFÉ D', mb_convert_encoding($result, 'UTF-8', 'ISO-8859-1'));
    }

    /**
     * @param array<array<string, mixed>> $rows
     * @param array<string, mixed> $config
     * @return Filter
     */
    private function filter(array $rows, array $config = []): Filter
    {
        return Modifiers::filter()->setFeed($this->feed([ModifierChain::CONFIG_KEY => $rows] + $config));
    }

    /**
     * @param array<string, mixed> $config
     * @return Feed
     */
    private function feed(array $config): Feed
    {
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData(['id' => 1, 'type' => 'generic', 'config' => new DataObject($config)]);
        return $feed;
    }

    /**
     * A reused feed object must not keep modifiers compiled for an earlier generation.
     */
    public function testFilterRecompilesModifiersForANewGeneration(): void
    {
        $chains = [['column' => 'title', 'operation' => 'uppercase', 'value' => '', 'order' => 1]];
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods(['getConfig', 'getColumnsMap'])->getMock();
        $feed->method('getConfig')->willReturnCallback(static fn (string $path, $default = null) => $default);
        $config = new \Magento\Framework\DataObject();
        $feed->setData('config', $config);
        $config->setData(\MageOS\ShoppingFeed\Model\Product\ModifierChain::CONFIG_KEY, $chains);
        $feed->method('getColumnsMap')->willReturn([['column' => 'title', 'attribute' => 'name']]);
        $filter = Modifiers::filter();

        $feed->setData('generation_run_id', 'first');
        $filter->setFeed($feed);
        self::assertSame('RED', $filter->modifyRows([['title' => 'Red']])[0]['title']);

        $chains[0]['operation'] = 'lowercase';
        $config->setData(\MageOS\ShoppingFeed\Model\Product\ModifierChain::CONFIG_KEY, $chains);
        $filter->setFeed($feed);
        self::assertSame('RED', $filter->modifyRows([['title' => 'Red']])[0]['title'], 'reused within a run');

        $feed->setData('generation_run_id', 'second');
        $filter->setFeed($feed);
        self::assertSame('red', $filter->modifyRows([['title' => 'Red']])[0]['title']);
    }

    /**
     * A store override written for 1.2 declares limitOutput(&$string, $column). PHP refuses to load it if
     * the parent method takes a third parameter, even an optional one.
     */
    public function testLimitOutputKeepsTheSignatureOfRelease12(): void
    {
        $method = new \ReflectionMethod(Filter::class, 'limitOutput');
        self::assertSame(2, $method->getNumberOfParameters());
        self::assertTrue($method->getParameters()[0]->isPassedByReference());
    }

    public function testAnOverrideWrittenForRelease12LoadsAndRunsAfterModifiers(): void
    {
        $filter = new class (new Cache(), Modifiers::chainFactory(), Modifiers::markupFactory()) extends Filter {
            /** @var string[] */
            public array $columns = [];

            public function limitOutput(&$string, $column)
            {
                $this->columns[] = (string)$column;
                parent::limitOutput($string, $column);
            }
        };
        $filter->setFeed($this->feed([
            ModifierChain::CONFIG_KEY => [
                ['column' => 'title', 'operation' => 'uppercase', 'value' => '', 'order' => 1],
            ],
            'filters_output_limit' => [['column' => 'title', 'limit' => 3]],
            'columns_product_columns' => [['column' => 'title', 'attribute' => 'name']],
        ]));

        self::assertSame('ÉTÉ', $filter->modifyRows([['title' => 'été chaud']])[0]['title']);
        self::assertSame(['title'], $filter->columns);
    }

    public function testLimitOutputCountsCharactersInTheFeedOutputEncoding(): void
    {
        $limit = ['filters_output_limit' => [['column' => 'title', 'limit' => 2]]];
        $filter = Modifiers::filter();

        $filter->setFeed($this->feed($limit + ['output_params_encoding' => 'ISO-8859-1']));
        $latin1 = "\xE9\xE9\xE9";
        $filter->limitOutput($latin1, 'title');
        self::assertSame("\xE9\xE9", $latin1, 'two ISO-8859-1 characters are two bytes');

        $filter->setFeed($this->feed(
            $limit + ['output_params_encoding' => 'ISO-8859-1', 'output_params_format' => 'xml']
        ));
        $utf8 = 'ééé';
        $filter->limitOutput($utf8, 'title');
        self::assertSame('éé', $utf8, 'XML is always written in UTF-8');

        $filter->setFeed($this->feed($limit + ['output_params_encoding' => 'no-such-encoding']));
        $fallback = 'ééé';
        $filter->limitOutput($fallback, 'title');
        self::assertSame('éé', $fallback, 'an unsupported setting counts in UTF-8');
    }
}
