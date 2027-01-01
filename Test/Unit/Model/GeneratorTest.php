<?php
/**
 * RocketWeb
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @category  RocketWeb
 * @package   MageOS_ShoppingFeed
 * @copyright Copyright (c) 2016 RocketWeb (http://rocketweb.com)
 * @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 * @author    Rocket Web Inc.
 */


namespace MageOS\ShoppingFeed\Test\Unit\Model;

use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as ObjectManagerHelper;

/**
 * Class GeneratorTest
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class GeneratorTest extends ModelFramework
{
    /**
     * @var \MageOS\ShoppingFeed\Model\Generator|null
     */
    protected $model;

    /**
     * @var array
     */
    protected $objectData = [];

    public function setUp(): void
    {
        global $setGlobalMockFunctionLimit;
        parent::setUp();

        $this->expectSelf($this->dateTimeMock, 'date');
        $this->expectSelf($this->feedMock, ['saveMessages', 'saveStatus']);

        $this->objectData = [
            'productRepositoryInterface'    => $this->productRepositoryMock,
            'fileDriver'        => $this->fileDriverMock,
            'iterator'          => $this->iteratorMock,
            'dateTime'          => $this->dateTimeMock,
            'collectionProvider'=> $this->productCollectionProviderMock,
            'logger'            => $this->loggerMock,
            'adapterFactory'    => $this->adapterFactoryMock,
            'batch'             => $this->batchMock,
            'memory'            => $this->memoryMock,
            'processCollectionFactory' => $this->processCollectionFactoryMock,
            'queue'             => $this->queueMock,
            'feed'              => $this->feedMock,
            'productFactory'    => $this->productFactoryMock,
            'scheduleFactory'   => $this->scheduleFactoryMock
        ];

        $setGlobalMockFunctionLimit = false;
    }

    protected function createModel()
    {
        $this->objectManagerHelper = new ObjectManagerHelper($this);
        $this->model = $this->objectManagerHelper->getObject(
            'MageOS\ShoppingFeed\Model\Generator',
            $this->objectData
        );
    }

    public function testSelectionFailureBindsTheFeedLoggerBeforeValidation(): void
    {
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData('id', 123);
        $logger = $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class);
        $selection = $this->createMock(\MageOS\ShoppingFeed\Model\ProductSelection\Selection::class);
        $exception = new \Magento\Framework\Exception\LocalizedException(__('Invalid rule'));
        $selection->method('validate')->willThrowException($exception);
        $selection->method('beginRun')->willThrowException($exception);
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods(['getLogger', 'updateStatus'])->getMock();
        // Each run starts with an empty shared cache, before anything else can fail.
        $cache = $this->createMock(\MageOS\ShoppingFeed\Model\Generator\Cache::class);
        $cache->expects(self::once())->method('reset');
        $dependencies = ['feed' => $feed, 'logger' => $logger, 'productSelection' => $selection, 'cache' => $cache];
        foreach ($dependencies as $name => $value) {
            (new \ReflectionProperty(\MageOS\ShoppingFeed\Model\Generator::class, $name))
                ->setValue($generator, $value);
        }
        $generator->expects(self::once())->method('getLogger')->willReturn($logger);
        $logger->expects(self::once())->method('error')->with('Invalid rule');
        $generator->expects(self::once())->method('updateStatus')->with(5);
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $generator->run();
    }

    public function testRepeatedSelectionChecksCountOneCandidatePerParentContext(): void
    {
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $generator->addSelectionExclusion(7);
        $generator->addSelectionExclusion(7);
        $generator->addSelectionExclusion(7, 10);
        $generator->addSelectionExclusion(7, 10);
        $generator->addSelectionExclusion(7, 20);
        self::assertSame(3, $generator->getCountProductsSkipped());
        $logged = (new \ReflectionProperty($generator, 'skippedData'))->getValue($generator);
        self::assertCount(3, $logged);
        foreach ($logged as $ids) {
            self::assertSame([7], $ids);
        }
    }

    /**
     * The CLI command adds a console handler before the run; a failure reason must still reach it.
     */
    public function testGenerationKeepsConsoleHandlerAndReplacesPreviousFeedLogFile(): void
    {
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods(['saveStatus'])->getMock();
        $feed->setData('id', 123);
        $previousFile = $this->createMock(\Magento\Framework\Logger\Handler\Base::class);
        $currentFile = $this->createMock(\Magento\Framework\Logger\Handler\Base::class);
        $handlerFactory = $this->createMock(\MageOS\ShoppingFeed\Model\Logger\HandlerFactory::class);
        $handlerFactory->expects(self::once())->method('create')->willReturn($currentFile);
        $logger = new \MageOS\ShoppingFeed\Model\Logger($handlerFactory);
        $console = new \Monolog\Handler\TestHandler();
        $logger->pushHandler($previousFile)->pushHandler($console);
        $selection = $this->createMock(\MageOS\ShoppingFeed\Model\ProductSelection\Selection::class);
        $selection->method('beginRun')->willThrowException(
            new \Magento\Framework\Exception\LocalizedException(__('Invalid selection rule'))
        );
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        foreach ([
            'feed' => $feed,
            'logger' => $logger,
            'productSelection' => $selection,
            'outputPath' => $this->createMock(\MageOS\ShoppingFeed\Model\Feed\OutputPath::class),
            'scopeConfig' => $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class),
            'cache' => new \MageOS\ShoppingFeed\Model\Generator\Cache(),
        ] as $name => $value) {
            (new \ReflectionProperty(\MageOS\ShoppingFeed\Model\Generator::class, $name))
                ->setValue($generator, $value);
        }
        try {
            $generator->run();
            self::fail('Expected the invalid selection to fail.');
        } catch (\Magento\Framework\Exception\LocalizedException $exception) {
            self::assertSame('Invalid selection rule', $exception->getMessage());
        }
        self::assertSame([$console, $currentFile], $logger->getHandlers());
        self::assertTrue($console->hasErrorThatContains('Invalid selection rule'));
    }

    public function testPreviewKeepsMemoryDiagnosticsAndDropsPreviousFeedHandlers(): void
    {
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData('id', 123);
        $logger = new \MageOS\ShoppingFeed\Model\Logger(
            $this->createMock(\MageOS\ShoppingFeed\Model\Logger\HandlerFactory::class)
        );
        $memory = new \MageOS\ShoppingFeed\Model\Logger\Handler\MemoryStream();
        $previousHandler = new \Monolog\Handler\TestHandler();
        // A CLI SKU test (generate <id> <sku> -v) adds the console handler before the run.
        $console = new \MageOS\ShoppingFeed\Model\Logger\Handler\Console();
        $logger->pushHandler($previousHandler)->pushHandler($console)->pushHandler($memory);
        $selection = $this->createMock(\MageOS\ShoppingFeed\Model\ProductSelection\Selection::class);
        $selection->method('beginRun')->willThrowException(
            new \Magento\Framework\Exception\LocalizedException(__('Invalid preview rule'))
        );
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $dependencies = [
            'feed' => $feed, 'logger' => $logger, 'productSelection' => $selection,
            'cache' => new \MageOS\ShoppingFeed\Model\Generator\Cache(),
        ];
        foreach ($dependencies as $name => $value) {
            (new \ReflectionProperty(\MageOS\ShoppingFeed\Model\Generator::class, $name))
                ->setValue($generator, $value);
        }
        $generator->setTestSku('preview-sku');
        try {
            $generator->run();
            self::fail('Expected invalid preview selection to fail.');
        } catch (\Magento\Framework\Exception\LocalizedException $exception) {
            self::assertSame('Invalid preview rule', $exception->getMessage());
        }
        $log = $memory->getLogContent();
        self::assertIsString($log);
        self::assertStringContainsString('Invalid preview rule', $log);
        self::assertSame([$memory, $console], $logger->getHandlers());
        self::assertFalse($previousHandler->hasErrorRecords());
    }

    /** @dataProvider temporaryFileEncodingCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('temporaryFileEncodingCases')]
    public function testTemporaryFileEncoding(string $type, bool $batchEnabled, bool $newBatch, bool $expectBom): void
    {
        $this->feedMock->method('getData')->willReturn($type);
        $this->objectData['batch'] = new \MageOS\ShoppingFeed\Model\Generator\Batch([
            'enabled' => $batchEnabled,
            'offset' => $newBatch ? 0 : 100,
        ]);
        $mode = !$batchEnabled || $newBatch ? 'w' : 'a';
        $this->fileDriverMock->expects($this->once())->method('fileOpen')
            ->with('/tmp/feed.txt.0.tmp', $mode)->willReturn('handle');
        $this->fileDriverMock->expects($expectBom ? $this->once() : $this->never())->method('fileWrite')
            ->with('handle', \MageOS\ShoppingFeed\Model\Generator::UTF8_BOM);
        $this->createModel();
        $this->model->setData('feed_file', '/tmp/feed.txt');
        $method = new \ReflectionMethod($this->model, 'getTemporaryHandle');
        $firstHandle = $method->invoke($this->model);
        $this->assertSame('handle', $firstHandle);
        $secondHandle = $method->invoke($this->model);
        $this->assertSame('handle', $secondHandle);
    }

    public static function temporaryFileEncodingCases(): array
    {
        return [
            'Microsoft full feed' => ['microsoft_merchant_center', false, false, false],
            'Microsoft first batch' => ['microsoft_merchant_center', true, true, false],
            'Microsoft later batch' => ['microsoft_merchant_center', true, false, false],
            'Google full feed' => ['google_shopping', false, false, true],
            'Google first batch' => ['google_shopping', true, true, true],
            'Google later batch' => ['google_shopping', true, false, false],
            'Generic full feed' => ['generic', false, false, true],
        ];
    }

    /** @dataProvider batchResumeCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('batchResumeCases')]
    public function testBatchResumeRestartsWhenThePartialFileNoLongerMatches(
        string $change,
        bool $partialFileExists,
        int $expectedOffset
    ): void {
        // Like Feed::getConfig(), the settings are a DataObject, and the store view is kept outside them.
        $settings = new \Magento\Framework\DataObject(
            ['output_params_format' => 'delimited', 'xml_root' => 'products']
        );
        $store = 1;
        $name = 'Google feed';
        /** @var \MageOS\ShoppingFeed\Model\Feed&\PHPUnit\Framework\MockObject\MockObject $feed */
        $feed = $this->feedMock;
        /** @var \Magento\Framework\Filesystem\Driver\File&\PHPUnit\Framework\MockObject\MockObject $driver */
        $driver = $this->fileDriverMock;
        $feed->method('getConfig')->willReturnCallback(
            static function ($key = null, $default = null) use ($settings) {
                return $key === null ? $settings : ($settings->getData($key) ?? $default);
            }
        );
        $feed->method('getStoreId')->willReturnCallback(static function () use (&$store) {
            return $store;
        });
        // RSS presets write the feed name, which is stored outside the settings, into the channel header.
        $feed->method('getData')->willReturnCallback(static function ($key = '') use (&$name) {
            return ['name' => $name, 'type' => 'generic'][$key] ?? null;
        });
        $feed->method('getType')->willReturn('generic');
        $batch = new \MageOS\ShoppingFeed\Model\Generator\Batch(
            ['enabled' => true, 'offset' => 100] + ($change === 'no_counts' ? [] : ['exported' => 0])
        );
        $this->objectData['batch'] = $batch;
        $driver->method('isExists')->with('/tmp/feed.xml.0.tmp')->willReturn($partialFileExists);
        // The published file is only replaced after a complete run.
        $driver->expects($this->never())->method('rename');
        $this->createModel();
        $model = $this->model;
        self::assertNotNull($model);
        $model->setData('feed_file', '/tmp/feed.xml');
        $batch->setData('output_signature', (new \ReflectionMethod($model, 'getOutputSignature'))->invoke($model));
        if ($change === 'xml_root') {
            $settings->setData('xml_root', 'catalog');
        } elseif ($change === 'store') {
            $store = 2;
        } elseif ($change === 'name') {
            $name = 'Renamed feed';
        } elseif ($change === 'version') {
            // 1.3.0 signs the feed file. Its rows are in another partial file than the one that exists here.
            $batch->setData('output_signature', hash('sha256', (string)json_encode(
                ['/tmp/feed.xml', 'generic', (string)$store, $settings->getData(), $name]
            )));
        } elseif ($change === 'cells' || $change === 'cells_xml') {
            // Before #59 the same settings gave a repeated column more cells. XML did not change.
            $settings->setData('output_params_format', $change === 'cells' ? 'delimited' : 'xml');
            $batch->setData('output_signature', hash('sha256', (string)json_encode(
                ['/tmp/feed.xml.0.tmp', 'generic', (string)$store, $settings->getData(), $name]
            )));
        }

        foreach (['countProductsExported', 'countProductsSkipped'] as $count) {
            (new \ReflectionProperty($model, $count))->setValue($model, 7);
        }

        (new \ReflectionMethod($model, 'prepareBatchResume'))->invoke($model);

        self::assertSame($expectedOffset, $batch->getOffset());
        $expectedCount = $expectedOffset === 0 ? 0 : 7;
        self::assertSame($expectedCount, $model->getCountProductsExported(), 'A restart counts from the beginning.');
        self::assertSame($expectedCount, $model->getCountProductsSkipped());
    }

    /** @return array<string, array{string, bool, int}> */
    public static function batchResumeCases(): array
    {
        return [
            'unchanged settings' => ['', true, 100],
            'XML root changed' => ['xml_root', true, 0],
            'store view changed' => ['store', true, 0],
            'feed name changed' => ['name', true, 0],
            'partial file missing' => ['', false, 0],
            'checkpoint of 1.3.0' => ['version', true, 0],
            'checkpoint without row counts' => ['no_counts', true, 0],
            'delimited checkpoint with other cells' => ['cells', true, 0],
            'XML checkpoint from before the cells changed' => ['cells_xml', true, 100],
        ];
    }

    public function testRejectedVariantRowIsSkippedWhileItsSiblingsAreWritten(): void
    {
        $product = $this->getMockBuilder(\Magento\Catalog\Model\Product::class)
            ->disableOriginalConstructor()->onlyMethods(['getSku'])->getMock();
        $product->method('getSku')->willReturn('JACKET');
        $adapter = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class)
            ->disableOriginalConstructor()->onlyMethods(['isSkipped', 'map', 'getProduct'])->getMock();
        $adapter->method('isSkipped')->willReturn(false);
        $adapter->method('getProduct')->willReturn($product);
        // A merchant column may carry any name, including the one an earlier draft used as a marker.
        $merchantColumns = ['id' => 'other', '__mageos_rejected_row' => 'merchant value'];
        $adapter->method('map')->willReturn([
            ['id' => 'good', 'title' => 'JACKET'],
            new \MageOS\ShoppingFeed\Model\Output\RejectedRow(
                ['id' => 'bad', 'title' => 'x'],
                'Invalid UTF-8 text in column title.'
            ),
            $merchantColumns,
        ]);
        $logger = $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class);
        $logger->expects(self::once())->method('warning')
            ->with(self::stringContains('Skipped row bad for product SKU JACKET: Invalid UTF-8 text in column title.'));
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods(['getLogger', 'writeFeed', 'isTestMode'])->getMock();
        $generator->method('getLogger')->willReturn($logger);
        $generator->method('isTestMode')->willReturn(false);
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData('type', 'google_shopping');
        (new \ReflectionProperty($generator, 'feed'))->setValue($generator, $feed);
        $written = [];
        $generator->expects(self::exactly(2))->method('writeFeed')->willReturnCallback(
            function (array $row) use (&$written, $generator) {
                $written[] = $row;
                return $generator;
            }
        );

        (new \ReflectionMethod($generator, 'addProductToFeed'))->invoke($generator, $adapter);

        self::assertSame([['id' => 'good', 'title' => 'JACKET'], $merchantColumns], $written);
        self::assertSame(1, (new \ReflectionProperty($generator, 'countProductsSkipped'))->getValue($generator));
    }

    public function testRssPresetContentIsPartOfTheBatchSignature(): void
    {
        $preset = ['header' => '<rss><channel>', 'item' => 'item', 'footer' => '</channel></rss>'];
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getBaseUrl')->willReturn('https://store.test/');
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods(['getXmlPreset', 'getStore'])->getMock();
        $feed->setData('config', new \Magento\Framework\DataObject(['output_params_format' => 'xml']));
        $feed->method('getStore')->willReturn($store);
        $feed->method('getXmlPreset')->willReturnCallback(static function () use (&$preset) {
            return $preset;
        });
        $generator = (new \ReflectionClass(\MageOS\ShoppingFeed\Model\Generator::class))
            ->newInstanceWithoutConstructor();
        (new \ReflectionProperty($generator, 'feed'))->setValue($generator, $feed);
        $generator->setData('feed_file', '/tmp/feed.xml');
        $signature = new \ReflectionMethod($generator, 'getOutputSignature');

        $before = $signature->invoke($generator);
        // A module update can change the canonical preset without touching saved settings.
        $preset['footer'] = '</channel></rss><!-- v2 -->';

        self::assertNotSame($before, $signature->invoke($generator));
    }

    public function testValueRejectedWhileMappingSkipsOnlyThatProduct(): void
    {
        $product = $this->getMockBuilder(\Magento\Catalog\Model\Product::class)
            ->disableOriginalConstructor()->onlyMethods(['getSku'])->getMock();
        $product->method('getSku')->willReturn('BAD-TEXT');
        $adapter = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class)
            ->disableOriginalConstructor()->onlyMethods(['isSkipped', 'map', 'getProduct'])->getMock();
        $adapter->method('isSkipped')->willReturn(false);
        $adapter->method('getProduct')->willReturn($product);
        $adapter->method('map')->willThrowException(
            new \MageOS\ShoppingFeed\Model\Output\InvalidValueException(__('Invalid UTF-8 text in column description.'))
        );
        $logger = $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class);
        $logger->expects(self::once())->method('warning')
            ->with(self::stringContains('Skipped product SKU BAD-TEXT: Invalid UTF-8 text in column description.'));
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods(['getLogger', 'writeFeed', 'isTestMode'])->getMock();
        $generator->method('getLogger')->willReturn($logger);
        $generator->method('isTestMode')->willReturn(false);
        $generator->expects(self::never())->method('writeFeed');

        (new \ReflectionMethod($generator, 'addProductToFeed'))->invoke($generator, $adapter);

        self::assertSame(1, (new \ReflectionProperty($generator, 'countProductsSkipped'))->getValue($generator));
    }

    public function testConfiguredEnclosureEscapeAndDefaultValueAreUsed(): void
    {
        $settings = [
            'output_params_delimiter' => '|',
            'output_params_enclose_cell' => '"',
            'output_params_enclose_escape' => '"',
            'output_params_default_value' => 'missing',
        ];
        $this->feedMock->method('getConfig')->willReturnCallback(
            static fn($key, $default = '') => $settings[$key] ?? $default
        );
        $this->feedMock->method('getColumnsMap')->willReturn([
            ['column' => 'title'], ['column' => 'empty'], ['column' => 'zero'],
        ]);
        $this->fileDriverMock->expects($this->once())->method('fileWrite')
            ->with('handle', PHP_EOL . '"A|""B"""|"missing"|"0"');
        $this->createModel();
        $this->model->setData('temporary_handle', 'handle');
        (new \ReflectionMethod($this->model, 'writeFeed'))->invoke(
            $this->model,
            ['title' => 'A|"B"', 'empty' => '', 'zero' => 0]
        );
    }

    public function testSkippedProductsAreNamedBeforeTheNextWorkerContinues(): void
    {
        $warnings = [];
        $logger = $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class);
        $logger->method('warning')->willReturnCallback(static function ($message) use (&$warnings): void {
            $warnings[] = (string)$message;
        });
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        foreach ([
            'logger' => $logger, 'feed' => $feed, 'queue' => null,
            'batch' => new \MageOS\ShoppingFeed\Model\Generator\Batch(['enabled' => true]),
        ] as $name => $value) {
            (new \ReflectionProperty($generator, $name))->setValue($generator, $value);
        }
        $generator->setData('feed_file', '/tmp/feed.txt');
        $generator->addSkippedProduct('no price', 'SKU KIT-1');

        $generator->updateBatchQueue();
        $generator->updateBatchQueue();

        self::assertSame(['Skipped product(s) [SKU KIT-1] - no price'], $warnings);
    }

    public function testDestructionDoesNotCommitPartialBatchProgress(): void
    {
        $generator = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator::class)
            ->disableOriginalConstructor()->onlyMethods(['updateBatchQueue'])->getMock();
        (new \ReflectionProperty($generator, 'batch'))->setValue(
            $generator,
            new \MageOS\ShoppingFeed\Model\Generator\Batch(['enabled' => true, 'offset' => 100])
        );
        $generator->expects($this->never())->method('updateBatchQueue');
        try {
            $generator->__destruct();
        } finally {
            (new \ReflectionProperty($generator, 'batch'))->setValue($generator, null);
        }
    }

    public function testWriteFeedKeepsGoogleRowsAlignedWithoutTrailingTabs(): void
    {
        $this->expectReturn($this->feedMock, 'getData', 'google_shopping');
        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->willReturnCallback(static function ($key, $default = '') {
                return $key === 'output_params_delimiter' ? '\\t' : $default;
            });
        $this->feedMock->expects($this->once())
            ->method('getColumnsMap')
            ->willReturn([
                ['column' => 'id'],
                ['column' => 'promotion_id'],
            ]);
        $this->fileDriverMock->expects($this->once())
            ->method('fileWrite')
            ->with('handle', PHP_EOL . "\t1");

        $this->createModel();
        $this->model->setData('temporary_handle', 'handle');

        $method = new \ReflectionMethod($this->model, 'writeFeed');
        $method->invoke($this->model, ['id' => '1']);
    }

    /**
     * @dataProvider repeatedColumns
     * @param array<int, scalar> $columns
     * @param array<int|string, mixed> $fields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('repeatedColumns')]
    public function testRepeatedColumnsWriteOneCellPerMapping(
        string $type,
        array $columns,
        array $fields,
        string $header,
        string $row,
        string $delimiter = '\\t'
    ): void {
        $settings = ['output_params_delimiter' => $delimiter, 'output_params_default_value' => 'none'];
        /** @var \MageOS\ShoppingFeed\Model\Feed&\PHPUnit\Framework\MockObject\MockObject $feed */
        $feed = $this->feedMock;
        /** @var \Magento\Framework\Filesystem\Driver\File&\PHPUnit\Framework\MockObject\MockObject $driver */
        $driver = $this->fileDriverMock;
        $feed->method('getData')->willReturn($type);
        $feed->method('getConfig')->willReturnCallback(static fn ($key, $default = '') => $settings[$key] ?? $default);
        $feed->method('getColumnsMap')->willReturn(
            array_map(static fn ($column): array => ['column' => $column], $columns)
        );
        $written = [];
        $driver->method('fileWrite')->willReturnCallback(static function ($handle, $line) use (&$written): int {
            $written[] = $line;
            return strlen($line);
        });
        $this->createModel();
        $model = $this->model;
        self::assertNotNull($model);
        $model->setData('temporary_handle', 'handle');
        $write = new \ReflectionMethod($model, 'writeFeed');
        $write->invoke($model, (new \ReflectionMethod($model, 'getHeader'))->invoke($model), false);
        $write->invoke($model, $fields);

        self::assertSame([$header, PHP_EOL . $row], $written);
    }

    /**
     * @return array<string, array{
     *     0: string, 1: array<int, scalar>, 2: array<int|string, mixed>, 3: string, 4: string, 5?: string
     * }>
     */
    public static function repeatedColumns(): array
    {
        return [
            'adjacent' => [
                'generic', ['id', 'extra', 'extra'], ['id' => 7, 'extra' => ['A', 'B']],
                "id\textra\textra", "7\tA\tB",
            ],
            'interleaved' => [
                'generic', ['extra', 'id', 'extra', 'title', 'extra'],
                ['id' => 7, 'title' => 'T', 'extra' => ['A', 'B', 'C']],
                "extra\tid\textra\ttitle\textra", "A\t7\tB\tT\tC",
            ],
            'blank first value keeps its cell' => [
                'generic', ['extra', 'extra', 'extra'], ['extra' => ['', 'B', 0]],
                "extra\textra\textra", "none\tB\t0",
            ],
            'missing values' => [
                'generic', ['extra', 'id', 'extra'], ['id' => 7], "extra\tid\textra", "none\t7\tnone",
            ],
            'id is moved last' => [
                'google_shopping', ['id', 'extra', 'extra'], ['id' => 7, 'extra' => ['A', 'B']],
                "extra\textra\tid", "A\tB\t7",
            ],
            'the first id mapping is moved with its own value' => [
                'google_shopping', ['id', 'title', 'id'], ['id' => ['first', 'second'], 'title' => 'T'],
                "title\tid\tid", "T\tsecond\tfirst",
            ],
            'one value set for the whole column' => [
                'generic', ['size', 'size'], ['size' => 'XL'], "size\tsize", "XL\tXL",
            ],
            'a list from one mapping stays in its cell' => [
                'generic', ['extra', 'id'], ['id' => 7, 'extra' => ['A', 'B']], "extra\tid", "A,B\t7",
            ],
            'a list does not split an unenclosed comma row' => [
                'google_shopping', ['extra', 'id'], ['id' => 7, 'extra' => ['A', 'B']], 'extra,id', 'A|B,7', ',',
            ],
            'a list in a repeated column' => [
                'generic', ['extra', 'extra'], ['extra' => ['A', ['B', 'C']]], "extra\textra", "A\tB,C",
            ],
            'a formatter cleared the repeated column' => [
                'generic', ['cost', 'id', 'cost'], ['id' => 7, 'cost' => ''], "cost\tid\tcost", "none\t7\tnone",
            ],
            'a list from the first of two mappings stays in its cell' => [
                'generic', ['extra', 'id', 'extra'], ['id' => 7, 'extra' => [['Red', 'Blue'], 'Green']],
                "extra\tid\textra", "Red,Blue\t7\tGreen",
            ],
            'an empty list from the first mapping keeps its cell' => [
                'generic', ['extra', 'id', 'extra'], ['id' => 7, 'extra' => [[], 'Green']],
                "extra\tid\textra", "none\t7\tGreen",
            ],
            'a missing first value keeps its cell' => [
                'generic', ['extra', 'id', 'extra'], ['id' => 7, 'extra' => [null, 'Green']],
                "extra\tid\textra", "none\t7\tGreen",
            ],
            // Feed::validate() accepts any scalar name. PHP stores true under the array key 1.
            'a boolean heading' => ['generic', ['id', true], ['id' => 7, 1 => 'x'], "id\t1", "7\tx"],
            'a boolean heading mapped twice' => [
                'generic', [true, 'id', true], ['id' => 7, 1 => ['A', 'B']], "1\tid\t1", "A\t7\tB",
            ],
        ];
    }

    /**
     * @dataProvider outputFormats
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('outputFormats')]
    public function testOutputColumnsAreBuiltOncePerGeneration(string $format): void
    {
        $settings = ['output_params_format' => $format];
        /** @var \MageOS\ShoppingFeed\Model\Feed&\PHPUnit\Framework\MockObject\MockObject $feed */
        $feed = $this->feedMock;
        $feed->method('getData')->willReturn('generic');
        $feed->method('getConfig')->willReturnCallback(static fn ($key, $default = '') => $settings[$key] ?? $default);
        $feed->expects(self::once())->method('getColumnsMap')->willReturn([
            ['column' => 'id'], ['column' => 'extra'], ['column' => 'extra'],
        ]);
        $this->createModel();
        $model = $this->model;
        self::assertNotNull($model);
        $model->setData('temporary_handle', 'handle');
        (new \ReflectionProperty($model, 'xmlWriter'))->setValue(
            $model,
            new \MageOS\ShoppingFeed\Model\Output\Xml('<feed>', 'item', '</feed>')
        );
        $write = new \ReflectionMethod($model, 'writeFeed');
        foreach ([1, 2, 3] as $id) {
            $write->invoke($model, ['id' => $id, 'extra' => ['A', 'B']]);
        }
    }

    /** @return array<string, array{string}> */
    public static function outputFormats(): array
    {
        return ['delimited' => ['delimited'], 'xml' => ['xml']];
    }

    public function testWriteFeedPreservesGoogleColumnNames(): void
    {
        $this->expectReturn($this->feedMock, 'getData', 'google_shopping');
        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->willReturnCallback(static function ($key, $default = '') {
                return $key === 'output_params_delimiter' ? '\\t' : $default;
            });
        $this->feedMock->expects($this->once())
            ->method('getColumnsMap')
            ->willReturn([
                ['column' => 'id'],
                ['column' => 'price'],
                ['column' => 'sale_price'],
                ['column' => 'sale_price_effective_date'],
            ]);
        $this->fileDriverMock->expects($this->once())
            ->method('fileWrite')
            ->with('handle', "price\tsale_price\tsale_price_effective_date\tid");

        $this->createModel();
        $this->model->setData('temporary_handle', 'handle');

        $method = new \ReflectionMethod($this->model, 'writeFeed');
        $method->invoke(
            $this->model,
            [
                'id' => 'id',
                'price' => 'price',
                'sale_price' => 'sale_price',
                'sale_price_effective_date' => 'sale_price_effective_date',
            ],
            false
        );
    }

    public function testWriteFeedOmitsSalePriceWhenItIsNotLowerThanPrice(): void
    {
        $this->expectReturn($this->feedMock, 'getData', 'google_shopping');
        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->willReturnCallback(static function ($key, $default = '') {
                return $key === 'output_params_delimiter' ? '\\t' : $default;
            });
        $this->feedMock->expects($this->once())
            ->method('getColumnsMap')
            ->willReturn([
                ['column' => 'price'],
                ['column' => 'sale_price'],
                ['column' => 'sale_price_effective_date'],
                ['column' => 'id'],
            ]);
        $this->fileDriverMock->expects($this->once())
            ->method('fileWrite')
            ->with('handle', PHP_EOL . "10.00 EUR\t\t\t72");

        $this->createModel();
        $this->model->setData('temporary_handle', 'handle');

        $method = new \ReflectionMethod($this->model, 'writeFeed');
        $method->invoke(
            $this->model,
            [
                'price' => '10.00 EUR',
                'sale_price' => '10.00 EUR',
                'sale_price_effective_date' => '2026-08-18T00:00:00+00:00/2027-08-18T00:00:00+00:00',
                'id' => '72',
            ]
        );
    }

    public function testGetTotalItems()
    {
        $this->expectReturn($this->dateTimeMock, 'timestamp', 1000000);

        $this->expectSelf($this->productCollectionMock, ['setStoreId', 'addStoreFilter', 'getSelect', 'getConnection']);
        $this->expectReturn($this->productCollectionMock, 'getPart', ['cat_product' => []]);
        $this->expectReturn($this->productCollectionMock, 'getSize', 5);

        $this->expectReturn($this->productCollectionProviderMock, 'getCollection', $this->productCollectionMock);

        $this->expectReturn($this->feedMock, 'getId', 1);

        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->will($this->returnCallback(function ($key, $default = '') {
                switch ($key) {
                    case 'filters_product_types':
                        return ['simple','configurable','bundle','virtual','downloadable'];
                    case 'filters_add_out_of_stock':
                        return false;
                    case 'categories_include_all_products':
                        return true;
                    case 'filters_attribute_sets':
                        return ['', 'attribute_set'];
                    case 'categories_provider_taxonomy_by_category':
                        return [['category' => 5, 'disabled' => true]];
                    default:
                        break;
                }
                return $default;
            }));

        $this->createModel();
        $this->model->setTestSku('testSku');

        $this->assertEquals(5, $this->model->getTotalItems());
    }

    public function testGetCollection()
    {
        $this->expectReturn($this->dateTimeMock, 'timestamp', 1000000);

        $this->expectSelf($this->productCollectionMock, ['setStoreId', 'addStoreFilter', 'getSelect', 'getConnection']);
        $this->expectReturn($this->productCollectionMock, 'getPart', ['cat_product' => []]);
        $this->expectReturn($this->productCollectionMock, 'getSize', 5);

        $this->expectReturn($this->productCollectionProviderMock, 'getCollection', $this->productCollectionMock);
        $this->expectReturn($this->batchMock, 'isEnabled', true);
        $this->expectReturn($this->queueMock, 'getBatch', $this->batchMock);

        $this->createModel();
        $this->model->setTestSku('testSku');

        $this->assertInstanceOf(
            'Magento\Catalog\Model\ResourceModel\Product\Collection',
            $this->model->getCollection()
        );
    }

    /** @dataProvider collectionScopeMethods */
    #[\PHPUnit\Framework\Attributes\DataProvider('collectionScopeMethods')]
    public function testFullGenerationClearsSharedPreviewScope(string $method): void
    {
        $provider = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Product\CollectionProvider::class)
            ->disableOriginalConstructor()->onlyMethods(['getCollection'])->getMock();
        $activeSku = new \ReflectionProperty($provider, 'testSku');
        $collection = $this->createMock(\Magento\Catalog\Model\ResourceModel\Product\Collection::class);
        $provider->method('getCollection')->willReturn($collection);
        $this->objectData['collectionProvider'] = $provider;
        $collection->method('getSelect')->willReturn($this->createMock(\Magento\Framework\DB\Select::class));
        $collection->method('getSize')->willReturnCallback(
            static function () use ($activeSku, $provider): int {
                return $activeSku->getValue($provider) === null ? 2 : 1;
            }
        );

        $this->objectData['testSku'] = 'preview-sku';
        $this->createModel();
        $preview = $this->model->$method();
        self::assertSame(1, $method === 'getCollection' ? $preview->getSize() : $preview);

        $this->objectData['testSku'] = null;
        $this->createModel();
        $full = $this->model->$method();
        self::assertSame(2, $method === 'getCollection' ? $full->getSize() : $full);
    }

    /** @return list<array{string}> */
    public static function collectionScopeMethods(): array
    {
        return [['getCollection'], ['getTotalItems']];
    }

    public function testProcessProductCallbackSkippedPhpLimit()
    {
        $args = [
            'row' => [
                'type_id' => 'simple',
                'entity_id' => 1,
                'sku' => 'fakeSku'
            ]
        ];

        $this->setProcessProductCallbackMocks();
        $this->expectReturn($this->queueMock, 'isEnabled', false);
        $this->expectReturn($this->dateTimeMock, 'getTimestamp', 1000);
        $this->expectReturn($this->dateTimeMock, 'formatDate', '01-01-2010');
        $this->expectReturn($this->memoryMock, 'isCloseToPhpLimit', true);
        $this->expectReturn($this->productFactoryMock, 'create', $this->productMock);

        $this->expectReturn($this->feedMock, 'getSchedules', [0 => ['id' => 1]]);
        $this->expectReturn($this->scheduleFactoryMock, 'create', $this->scheduleMock);

        $this->createModel();
        $this->model->setData('total_items', 100);

        $this->setExpectedException('Exception');

        $this->model->processProductCallback($args);
    }

    public function testProcessProductCallbackSkipped()
    {
        $args = [
            'row' => [
                'type_id' => 'simple',
                'entity_id' => 1,
                'sku' => 'fakeSku'
            ]
        ];

        $this->setProcessProductCallbackMocks();
        $this->expectReturn($this->dateTimeMock, 'formatDateTime', '01-01-2010');

        $this->createModel();
        $this->model->setData('total_items', 100);

        $this->assertEquals(null, $this->model->processProductCallback($args));
    }

    protected function setProcessProductCallbackMocks()
    {
        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->will($this->returnCallback(static function ($key, $default = '') {
                return $key === 'filters_product_types' ? ['simple'] : $default;
            }));
        $this->expectReturn($this->feedMock, 'getId', 1);

        $this->expectReturn($this->productFactoryMock, 'create', $this->productMock);
        $this->expectReturn($this->productFactoryMock, 'load', $this->productMock);

        $this->expectReturn($this->adapterFactoryMock, 'create', $this->adapterMock);
        $this->expectReturn($this->adapterMock, 'isSkipped', false);
        $this->expectReturn($this->adapterMock, 'map', []);
        $this->expectReturn($this->adapterMock, 'getSkipProduct', true);
        $this->expectReturn($this->adapterMock, 'getSkipMessage', 'Skip message');

        $this->expectReturn($this->queueMock, 'getBatch', $this->batchMock);
        $this->expectReturn($this->queueMock, 'getId', 1);
        $this->expectSelf($this->queueMock, ['setBatch', 'setData', 'save']);

        $this->expectSelf($this->productMock, 'load');
    }

    public function testProcessProductCallback()
    {
        $args = [
            'row' => [
                'type_id' => 'simple',
                'entity_id' => 1,
                'sku' => 'fakeSku'
            ]
        ];

        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->will($this->returnCallback(static function ($key, $default = '') {
                return $key === 'filters_product_types' ? ['simple'] : $default;
            }));
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->feedMock, 'getData', [
            'cell_enclose' => '"',
            'cell_enclose_escape' => '\"'
        ]);
        $this->expectReturn($this->feedMock, 'getColumnsMap', [
            ['column' => 'columnName'],
            ['column' => 'columnEmptyName']
        ]);

        $this->expectReturn($this->productFactoryMock, 'create', $this->productMock);
        $this->expectReturn($this->productFactoryMock, 'load', $this->productMock);

        $this->expectReturn($this->adapterFactoryMock, 'create', $this->adapterMock);
        $this->expectReturn($this->adapterMock, 'isSkipped', false);
        $this->expectReturn($this->adapterMock, 'map', [['columnName' => 'columnValue']]);
        $this->expectReturn($this->adapterMock, 'getSkipProduct', false);

        $this->expectReturn($this->queueMock, 'getBatch', $this->batchMock);
        $this->expectSelf($this->queueMock, ['setBatch', 'setData', 'save']);

        $this->setProcessProductCallbackMocks();

        $this->createModel();
        $this->model->setData('total_items', 100);

        $this->assertEquals(null, $this->model->processProductCallback($args));
    }

    public function testProcessProductCallbackAdapterError()
    {
        $args = [
            'row' => [
                'type_id' => 'simple',
                'entity_id' => 1,
                'sku' => 'fakeSku'
            ]
        ];

        $this->feedMock->expects($this->any())->method('getConfig')
            ->will($this->returnCallback(static function ($key, $default = '') {
                return $key === 'filters_product_types' ? ['simple'] : $default;
            }));

        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->productMock, 'toFlatArray', []);
        $this->expectSelf($this->productMock, 'load');
        $this->expectReturn($this->productFactoryMock, 'create', $this->productMock);
        $this->expectReturn($this->productFactoryMock, 'load', $this->productMock);
        $this->expectReturn($this->adapterFactoryMock, 'create', false);

        $this->createModel();
        $this->model->setData('total_items', 100);

        $this->assertEquals(false, $this->model->processProductCallback($args));
    }

    public function testProcessProductCallbackProductTypeError()
    {
        $args = [
            'row' => [
                'type_id' => 'unknown',
            ]
        ];

        $this->expectReturn($this->feedMock, 'getConfig', ['simple']);
        $this->expectReturn($this->feedMock, 'getId', 1);

        $this->createModel();

        $this->assertEquals(false, $this->model->processProductCallback($args));
    }

    public function testProcessProductCallbackTestMode()
    {
        $args = [
            'row' => [
                'type_id' => 'simple',
                'entity_id' => 1,
                'sku' => 'fakeSku'
            ]
        ];

        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->will($this->returnCallback(static function ($key, $default = '') {
                return $key === 'filters_product_types' ? ['simple'] : $default;
            }));
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->feedMock, 'getData', [
            'cell_enclose' => '"',
            'cell_enclose_escape' => '\"'
        ]);
        $this->expectReturn($this->feedMock, 'getColumnsMap', [
            ['column' => 'columnName'],
            ['column' => 'columnEmptyName']
        ]);

        $this->expectReturn($this->productFactoryMock, 'create', $this->productMock);
        $this->expectReturn($this->productFactoryMock, 'load', $this->productMock);
        $this->expectSelf($this->productMock, 'load');

        $this->expectReturn($this->adapterFactoryMock, 'create', $this->adapterMock);
        $this->expectReturn($this->adapterMock, 'isSkipped', false);
        $this->expectReturn($this->adapterMock, 'map', [['columnName' => 'columnValue']]);
        $this->expectReturn($this->adapterMock, 'getSkipProduct', false);

        $this->expectReturn($this->queueMock, 'getBatch', $this->batchMock);
        $this->expectSelf($this->queueMock, ['setBatch', 'setData', 'save']);

        $this->createModel();
        $this->model->setData('total_items', 100);
        $this->model->setTestSku('test-sku');
        $this->model->processProductCallback($args);

        $output = $this->model->getTestOutput();
        $expected = [[
            [
                'label' => 'columnName',
                'value' => 'columnValue'
            ],[
                'label' => 'columnEmptyName',
                'value' => null
            ]
        ]];

        $this->assertEquals($expected, $output);
    }

    public function testRunWithBatchFinished()
    {
        $this->setTestRunMocks();
        $this->expectReturn($this->feedMock, 'getId', 1);

        $this->expectReturn($this->batchMock, 'isEnabled', true);
        $this->expectReturn($this->batchMock, 'getOffset', 20);

        $this->expectReturn($this->queueMock, 'getBatch', $this->batchMock);
        $this->expectReturn($this->queueMock, 'getId', 5);

        $this->objectData['queue'] = $this->queueMock;

        $this->createModel();
        $this->model->setTestSku('testSku');
        $this->model->setData('total_items', 10);

        $this->assertInstanceOf('MageOS\ShoppingFeed\Model\Generator', $this->model->run());
        $this->assertEquals([], $this->model->getTestOutput());
    }

    public function testRunWithBatch()
    {
        $this->setTestRunMocks();
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->batchMock, 'isEnabled', true);

        $this->createModel();
        $this->model->setData('total_items', 10);

        $this->assertInstanceOf('MageOS\ShoppingFeed\Model\Generator', $this->model->run());
    }

    public function testRunHeader()
    {
        $this->expectReturn($this->feedMock, 'getColumnsMap', [
            ['column' => 'columnName'],
            ['column' => 'columnName'],
            ['column' => 'columnName']
        ]);
        $this->setTestRunMocks();
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->batchMock, 'isEnabled', true);

        $this->createModel();
        $this->model->setData('total_items', 10);

        $this->assertInstanceOf('MageOS\ShoppingFeed\Model\Generator', $this->model->run());
    }

    public function testRun()
    {
        $this->setTestRunMocks();
        $this->expectReturn($this->fileDriverMock, 'isExists', false);
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->feedMock, 'getUploadCollection', []);
        $this->expectReturn($this->batchMock, 'isEnabled', false);

        $this->objectData['queue'] = $this->queueMock;
        $this->createModel();

        $this->markRowExported();
        $this->assertInstanceOf('MageOS\ShoppingFeed\Model\Generator', $this->model->run());
    }

    /** @dataProvider invalidRotationLimits */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRotationLimits')]
    public function testInvalidLogRotationSettingDoesNotAbortGeneration($limit): void
    {
        $this->setTestRunMocks();
        $this->feedMock->method('getId')->willReturn(1);
        $this->feedMock->method('getUploadCollection')->willReturn([]);
        $config = $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($limit);
        $directory = $this->createMock(\Magento\Framework\App\Filesystem\DirectoryList::class);
        $directory->method('getRoot')->willReturn('');
        $this->objectData['scopeConfig'] = $config;
        $this->objectData['directoryList'] = $directory;
        $this->createModel();
        $path = tempnam(sys_get_temp_dir(), 'feed-log-');
        file_put_contents($path, 'original log');
        $this->model->setData('feed_log_file', $path);
        $this->markRowExported();
        try {
            self::assertSame($this->model, $this->model->run());
            self::assertSame('original log', file_get_contents($path));
        } finally {
            unlink($path);
            foreach (glob($path . '.*.gz') as $archive) {
                unlink($archive);
            }
        }
    }

    public static function invalidRotationLimits(): array
    {
        return [['abc'], [''], [null], [-1], [0], [[]]];
    }

    public function testProcessUploadsCompressesAndRemovesGzipArtifact()
    {
        $upload = $this->getModelMock(
            'MageOS\ShoppingFeed\Model\Feed\Upload',
            ['getGzip', 'getHost', 'getPath']
        );
        $this->expectReturn($upload, 'getGzip', 1);
        $this->expectReturn($upload, 'getHost', 'merchant.example');
        $this->expectReturn($upload, 'getPath', '/feeds');
        $this->expectReturn($this->feedMock, 'getUploadCollection', [$upload]);
        $this->expectReturn($this->fileDriverMock, 'isExists', true);

        $uploader = $this->createMock('MageOS\ShoppingFeed\Model\Uploader\UploaderInterface');
        $uploader->expects($this->once())->method('upload')->with('/tmp/feed.txt.gz')->willReturn(true);
        $uploaderFactory = $this->getModelMock(
            'MageOS\ShoppingFeed\Model\Uploader\UploaderFactory',
            ['create']
        );
        $uploaderFactory->expects($this->once())->method('create')->with($upload)->willReturn($uploader);

        $compressor = $this->getModelMock(
            'MageOS\ShoppingFeed\Model\Uploader\GzipCompressor',
            ['compress', 'remove']
        );
        $compressor->expects($this->once())->method('compress')->with('/tmp/feed.txt')->willReturn('/tmp/feed.txt.gz');
        $compressor->expects($this->once())->method('remove')->with('/tmp/feed.txt.gz');

        $eventManager = $this->createMock('Magento\Framework\Event\ManagerInterface');
        $eventManager->expects($this->once())->method('dispatch')->with(
            'mageos_shopping_feed_upload_after',
            $this->callback(static function (array $data) use ($upload): bool {
                return $data['upload'] === $upload && $data['result'] === true;
            })
        );

        $this->objectData['queue'] = null;
        $this->objectData['uploaderFactory'] = $uploaderFactory;
        $this->objectData['gzipCompressor'] = $compressor;
        $this->objectData['eventManager'] = $eventManager;
        $this->createModel();
        $this->model->setData('feed_file', '/tmp/feed.txt');

        $method = new \ReflectionMethod($this->model, 'processUploads');
        $this->assertSame($this->model, $method->invoke($this->model));
    }

    public function testRunException()
    {
        $this->setTestRunMocks();

        $this->expectReturn($this->batchMock, 'isEnabled', false);

        $this->createModel();
        $this->setExpectedException(
            'MageOS\ShoppingFeed\Model\Exception',
            'Generator must be created using existing feed - no Feed Id found!'
        );

        $this->assertInstanceOf('MageOS\ShoppingFeed\Model\Generator', $this->model->run());
    }

    /**
     * Count one written row, because the mocked iterator walks no products and an empty feed is not published.
     */
    private function markRowExported(): \MageOS\ShoppingFeed\Model\Generator
    {
        self::assertNotNull($this->model);
        (new \ReflectionProperty(\MageOS\ShoppingFeed\Model\Generator::class, 'countProductsExported'))
            ->setValue($this->model, 1);
        return $this->model;
    }

    /**
     * Configure the generation collaborators.
     *
     * @param array<string, mixed> $settings
     */
    protected function setTestRunMocks(array $settings = [])
    {
        $this->expectReturn($this->dateTimeMock, 'getTimestamp', 1000000);
        $this->expectReturn($this->feedMock, 'getType', 'generic');
        $this->expectSelf(
            $this->productCollectionProviderMock,
            ['getCollection', 'setStoreId', 'addStoreFilter', 'getSelect']
        );

        $this->expectReturn($this->feedMock, 'getColumnsMap', []);
        $this->feedMock->expects($this->any())
            ->method('getConfig')
            ->will($this->returnCallback(function ($key = null, $default = '') use ($settings) {
                // Like Feed::getConfig(), no key returns the whole settings object.
                if ($key === null) {
                    return new \Magento\Framework\DataObject($settings);
                }
                if (array_key_exists($key, $settings)) {
                    return $settings[$key];
                }
                switch ($key) {
                    case 'filters_product_types':
                        return ['simple','configurable','bundle','virtual','downloadable'];
                    case 'filters_add_out_of_stock':
                    case 'categories_include_all_products':
                        return true;
                    case 'filters_attribute_sets':
                    case 'categories_provider_taxonomy_by_category':
                        return [];
                    default:
                        break;
                }
                return $default;
            }));
        $this->feedMock->expects($this->any())
            ->method('getFile')
            ->will($this->returnCallback(function ($key) {
                switch ($key) {
                    case 'feed':
                        return 'feed_%s.txt';
                    default:
                        return 'log_%s.txt';
                }
            }));

        $this->expectSelf($this->iteratorMock, 'walk');

        $this->objectData['queue'] = null;
    }

    /** @dataProvider xmlBatchCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('xmlBatchCases')]
    public function testXmlBatchDocumentBoundaries(bool $enabled, int $offset, int $total, string $expected): void
    {
        $this->setTestRunMocks(['output_params_format' => 'xml', 'output_params_xml_header' => '<products>']);
        /** @var \MageOS\ShoppingFeed\Model\Feed&\PHPUnit\Framework\MockObject\MockObject $feed */
        $feed = $this->feedMock;
        /** @var \Magento\Framework\Filesystem\Driver\File&\PHPUnit\Framework\MockObject\MockObject $driver */
        $driver = $this->fileDriverMock;
        $feed->method('getId')->willReturn(1);
        $feed->method('getUploadCollection')->willReturn([]);
        $batch = new \MageOS\ShoppingFeed\Model\Generator\Batch([
            'enabled' => $enabled, 'offset' => $offset, 'exported' => $offset,
        ]);
        $this->objectData['batch'] = $batch;
        // Later batches resume a checkpoint written with the same settings and partial file.
        $driver->method('isExists')->willReturn(true);
        $writes = [];
        $driver->method('fileWrite')->willReturnCallback(
            function ($handle, $value) use (&$writes) {
                $writes[] = $value;
                return strlen($value);
            }
        );
        $driver->expects($total <= $offset ? $this->once() : $this->never())->method('rename');
        $this->createModel();
        self::assertNotNull($this->model);
        $model = $this->model;
        $model->setData('total_items', $total);
        $batch->setData('output_signature', (new \ReflectionMethod($model, 'getOutputSignature'))->invoke($model));
        (new \ReflectionProperty($this->model, 'currentIteration'))->setValue($this->model, $offset);
        $this->markRowExported()->run();
        self::assertSame($expected, implode('', $writes));
    }

    /** @return array<string, array{bool, int, int, string}> */
    public static function xmlBatchCases(): array
    {
        return [
            'full feed' => [false, 0, 0, "<products>\n</products>\n"],
            'first batch' => [true, 0, 2, "<products>\n"],
            'middle batch' => [true, 1, 2, ''],
            'last batch' => [true, 2, 2, "</products>\n"],
        ];
    }

    public function testDesctruct()
    {
        $this->expectReturn($this->queueMock, 'getBatch', $this->batchMock);
        $this->createModel();

        $this->model = null;
        $this->assertEmpty($this->model);
    }
}
