<?php
declare(strict_types=1);
namespace MageOS\ShoppingFeed\Test\Unit\Model\Generator;

use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Batch;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class RecoveryTest extends TestCase
{
    public function testAutomaticBatchSwitchWithoutSchedulesPersistsOnlyTheQueue(): void
    {
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setId(1);
        $queue->expects(self::once())->method('save')->willReturnSelf();
        $generator = $this->generatorAtPhpLimit($queue);
        try {
            $generator->processProductCallback(['row' => ['type_id' => 'simple', 'sku' => 'SKU', 'entity_id' => 1]]);
            self::fail('Expected a resumable batch checkpoint.');
        } catch (\MageOS\ShoppingFeed\Model\Generator\PausedException $exception) {
            self::assertStringContainsString('EARLY END', $exception->getMessage());
        }
        self::assertTrue($queue->getBatch()->isEnabled());
        self::assertSame(1, $queue->getBatch()->getOffset());
        self::assertSame(1, $queue->getBatch()->getLimit());
    }

    public function testPhpLimitWithoutAQueueItemFailsBecauseNothingCanResume(): void
    {
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->expects(self::never())->method('save');
        $generator = $this->generatorAtPhpLimit($queue);
        try {
            $generator->processProductCallback(['row' => ['type_id' => 'simple', 'sku' => 'SKU', 'entity_id' => 1]]);
            self::fail('Expected the generation to fail.');
        } catch (\MageOS\ShoppingFeed\Model\Exception $exception) {
            self::assertNotInstanceOf(\MageOS\ShoppingFeed\Model\Generator\PausedException::class, $exception);
            self::assertStringContainsString('memory_limit', $exception->getMessage());
        }
    }

    /**
     * Generator whose next product reaches a PHP limit.
     */
    private function generatorAtPhpLimit(Queue $queue): Generator
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('isProductTypeEnabled')->willReturn(true);
        $feed->method('getSchedules')->willReturn([]);
        $product = $this->createMock(\Magento\Catalog\Model\Product::class);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('load')->willReturnSelf();
        $productFactory = $this->createMock(\Magento\Catalog\Model\ProductFactory::class);
        $productFactory->method('create')->willReturn($product);
        $adapters = $this->createMock(\MageOS\ShoppingFeed\Model\Product\Adapter\AdapterFactory::class);
        $adapters->method('create')->willReturn(false);
        $memory = $this->createMock(\MageOS\ShoppingFeed\Model\Generator\Memory::class);
        $memory->method('format')->willReturn('memory');
        $memory->method('isCloseToPhpLimit')->willReturn(true);
        $scheduleFactory = $this->createMock(\MageOS\ShoppingFeed\Model\Feed\ScheduleFactory::class);
        $scheduleFactory->expects(self::never())->method('create');
        $batch = new Batch();
        $generator = $this->getMockBuilder(Generator::class)->disableOriginalConstructor()
            ->onlyMethods(['logProgress', 'getLogger'])->getMock();
        $generator->method('getLogger')->willReturn($this->createMock(\MageOS\ShoppingFeed\Model\Logger::class));
        foreach ([
            'feed' => $feed, 'productFactory' => $productFactory, 'adapterFactory' => $adapters,
            'memory' => $memory, 'scheduleFactory' => $scheduleFactory, 'batch' => $batch, 'queue' => $queue,
            'logger' => $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class),
        ] as $key => $value) {
            (new \ReflectionProperty($generator, $key))->setValue($generator, $value);
        }
        // The checkpoint records the output it belongs to.
        $generator->setData('feed_file', '/tmp/feed.txt');
        return $generator;
    }

    public function testFailureDiscardsPartialOutputAndQueueButKeepsThePublishedFile(): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getId')->willReturn(7);
        // A status that cannot be saved must not stop the rest of the cleanup.
        $feed->expects(self::once())->method('saveStatus')
            ->with(\MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_ERROR)
            ->willThrowException(new \RuntimeException('status not saved'));
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['delete'])->getMock();
        $queue->setId(1);
        $queue->expects(self::once())->method('delete');
        $logger = $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('status not saved'));
        $file = tempnam(sys_get_temp_dir(), 'shopping-feed-failure-');
        file_put_contents($file, 'published');
        file_put_contents($file . '.7.tmp', 'partial');
        $generator = $this->generator(new Batch(['enabled' => true, 'offset' => 5]), $queue);
        foreach (['feed' => $feed, 'logger' => $logger] as $key => $value) {
            (new \ReflectionProperty($generator, $key))->setValue($generator, $value);
        }
        $handle = fopen($file . '.7.tmp', 'a');
        $generator->setData('feed_file', $file)->setData('temporary_handle', $handle);
        try {
            $generator->fail();
            self::assertFalse(is_resource($handle));
            self::assertFileDoesNotExist($file . '.7.tmp');
            self::assertSame('published', file_get_contents($file));
        } finally {
            if (is_file($file . '.7.tmp')) {
                unlink($file . '.7.tmp');
            }
            unlink($file);
        }
    }

    public function testFailureRemovesOnlyThePartialFileOfItsOwnFeed(): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getId')->willReturn(7);
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['delete'])->getMock();
        $file = tempnam(sys_get_temp_dir(), 'shopping-feed-shared-');
        $own = $file . '.7.tmp';
        $other = $file . '.8.tmp';
        file_put_contents($own, 'checkpoint of this feed');
        file_put_contents($other, 'checkpoint of a feed with the same file name');
        // The run failed before it opened its output, with an offset from the previous batch.
        $generator = $this->generator(new Batch(['enabled' => true, 'offset' => 5]), $queue);
        (new \ReflectionProperty($generator, 'feed'))->setValue($generator, $feed);
        $generator->setData('feed_file', $file);
        try {
            $generator->fail();
            self::assertFileDoesNotExist($own);
            self::assertFileExists($other);
        } finally {
            foreach ([$own, $other, $file] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function testFailureOfAMissingFeedDoesNotSaveAnEmptyOne(): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->expects(self::never())->method('saveStatus');
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['delete'])->getMock();
        $queue->expects(self::never())->method('delete');
        $generator = $this->generator(new Batch(), $queue);
        (new \ReflectionProperty($generator, 'feed'))->setValue($generator, $feed);
        $generator->fail();
    }

    private function generator(Batch $batch, Queue $queue): Generator
    {
        $generator = (new \ReflectionClass(Generator::class))->newInstanceWithoutConstructor();
        $feed = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Feed::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData('type', 'google_shopping');
        $dependencies = [
            'batch' => $batch,
            'queue' => $queue,
            'feed' => $feed,
            'fileDriver' => new \Magento\Framework\Filesystem\Driver\File(),
        ];
        foreach ($dependencies as $key => $value) {
            (new \ReflectionProperty($generator, $key))->setValue($generator, $value);
        }
        $generator->setData('feed_file', '/tmp/feed.txt');
        return $generator;
    }

    public function testCheckpointClosesOutputBeforeSavingTheNextOffset(): void
    {
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setId(1);
        $batch = new Batch(['enabled' => true, 'offset' => 100]);
        $generator = $this->generator($batch, $queue);
        $handle = tmpfile();
        $generator->setData('temporary_handle', $handle);
        (new \ReflectionProperty($generator, 'currentIteration'))->setValue($generator, 200);
        $queue->expects($this->once())->method('save')->willReturnCallback(function () use ($queue, $handle) {
            $this->assertFalse(is_resource($handle));
            $this->assertSame(200, $queue->getBatch()->getOffset());
            // A resume compares this with the current settings before appending to the partial file.
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $queue->getBatch()->getData('output_signature'));
            $this->assertSame(0, $queue->getData('is_read'));
            return $queue;
        });
        try {
            $this->assertTrue($generator->updateBatchQueue());
        } finally {
            (new \ReflectionMethod($generator, 'closeTemporaryHandle'))->invoke($generator);
            (new \ReflectionProperty($generator, 'batch'))->setValue($generator, null);
        }
    }

    public function testInterruptedBatchReplacesPartialFileInsteadOfAppendingDuplicates(): void
    {
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setId(1)->setData('is_read', 1);
        $batch = new Batch(['enabled' => true, 'offset' => 500, 'limit' => 100]);
        $queue->setBatch($batch)->setRunning();
        $file = tempnam(sys_get_temp_dir(), 'shopping-feed-recovery-');
        $partial = $file . '.0.tmp';
        file_put_contents($partial, "old batch\npartial row\n");
        $generator = $this->generator($batch, $queue);
        $generator->setData('feed_file', $file);
        try {
            $handle = (new \ReflectionMethod($generator, 'getTemporaryHandle'))->invoke($generator);
            fwrite($handle, "new batch\n");
            (new \ReflectionMethod($generator, 'closeTemporaryHandle'))->invoke($generator);
            $this->assertSame(Generator::UTF8_BOM . "new batch\n", file_get_contents($partial));
        } finally {
            (new \ReflectionMethod($generator, 'closeTemporaryHandle'))->invoke($generator);
            (new \ReflectionProperty($generator, 'batch'))->setValue($generator, null);
            unlink($partial);
            unlink($file);
        }
    }
}
