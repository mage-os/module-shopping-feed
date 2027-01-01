<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Generator;

use Magento\Framework\Filesystem\Driver\File;
use MageOS\ShoppingFeed\Model\Exception as FeedException;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Batch;
use MageOS\ShoppingFeed\Model\Generator\PausedException;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Publication replaces the last good file only when the finished generation has at least one row.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class PublicationTest extends TestCase
{
    /** @var string */
    private $file = '';

    protected function setUp(): void
    {
        $this->file = (string)tempnam(sys_get_temp_dir(), 'shopping-feed-publication-');
        file_put_contents($this->file, 'published');
        file_put_contents($this->file . '.7.tmp', 'new');
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '.7.tmp'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @dataProvider emptyGenerations
     * @param array<string, mixed> $batch
     */
    #[DataProvider('emptyGenerations')]
    public function testEmptyGenerationKeepsThePublishedFileAndSkipsUploads(
        array $batch,
        int $total,
        string $reason
    ): void {
        $feed = $this->feed();
        $feed->expects(self::never())->method('getUploadCollection');
        $feed->expects(self::never())->method('saveStatus');
        $generator = $this->generator($feed, new Batch($batch), $total, 0);

        try {
            $this->publish($generator);
            self::fail('Expected the empty generation to fail.');
        } catch (FeedException $exception) {
            // A pause would leave the feed on Processing and report success.
            self::assertNotInstanceOf(PausedException::class, $exception);
            self::assertStringContainsString($reason, $exception->getMessage());
        }
        self::assertSame('published', file_get_contents($this->file));
    }

    /** @return array<string, array{array<string, mixed>, int, string}> */
    public static function emptyGenerations(): array
    {
        $lastBatch = ['enabled' => true, 'limit' => 5, 'offset' => 5];
        return [
            'nothing matched' => [[], 0, 'No products match'],
            'every product rejected' => [[], 7, 'None of the 7 matching products'],
            'nothing matched in batch mode' => [$lastBatch, 0, 'No products match'],
            'every product rejected across batches' => [$lastBatch, 7, 'None of the 7 matching products'],
        ];
    }

    public function testGenerationWithRowsIsPublished(): void
    {
        $feed = $this->feed();
        $feed->expects(self::once())->method('saveStatus')->with(Status::STATUS_COMPLETED);
        $feed->expects(self::once())->method('getUploadCollection')->willReturn([]);

        $this->publish($this->generator($feed, new Batch(), 7, 1));

        self::assertSame('new', file_get_contents($this->file));
        self::assertFileDoesNotExist($this->file . '.7.tmp');
    }

    /**
     * @dataProvider unfinishedBatches
     */
    #[DataProvider('unfinishedBatches')]
    public function testUnfinishedBatchSavesItsCountsAndIsNotAFailure(int $exported): void
    {
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setId(1);
        $generator = $this->generator($this->feed(), new Batch(['enabled' => true, 'limit' => 5]), 20, $exported);
        (new \ReflectionProperty($generator, 'queue'))->setValue($generator, $queue);
        (new \ReflectionProperty($generator, 'countProductsSkipped'))->setValue($generator, 2);

        $this->publish($generator);

        self::assertSame('published', file_get_contents($this->file));
        self::assertSame($exported, $queue->getBatch()->getData('exported'));
        self::assertSame(2, $queue->getBatch()->getData('skipped'));
    }

    /** @return array<string, array{int}> */
    public static function unfinishedBatches(): array
    {
        return ['no rows yet' => [0], 'rows only in the first batch' => [3]];
    }

    public function testResumedBatchCountsTheRowsOfEarlierBatches(): void
    {
        $feed = $this->feed();
        // Progress messages are saved at intervals and can be older than the checkpoint.
        $feed->method('getMessages')->willReturn(['exported' => 0, 'skipped' => 1]);
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setBatch(new Batch(['exported' => 4, 'skipped' => 3, 'enabled' => true, 'limit' => 5, 'offset' => 5]));
        $arguments = [];
        foreach ((new \ReflectionMethod(Generator::class, '__construct'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($parameter->isOptional() || !$type instanceof \ReflectionNamedType) {
                continue;
            }
            /** @var class-string $class */
            $class = $type->getName();
            $arguments[$parameter->getName()] = $this->createMock($class);
        }

        $generator = (new \ReflectionClass(Generator::class))
            ->newInstanceArgs(['feed' => $feed, 'queue' => $queue] + $arguments);

        self::assertSame(4, $generator->getCountProductsExported());
        self::assertSame(3, $generator->getCountProductsSkipped());
    }

    /**
     * @dataProvider rejectedProducts
     */
    #[DataProvider('rejectedProducts')]
    public function testRejectedProductAdvancesTheBatch(bool $typeEnabled): void
    {
        $feed = $this->feed();
        $feed->method('isProductTypeEnabled')->willReturn($typeEnabled);
        $product = $this->createMock(\Magento\Catalog\Model\Product::class);
        $product->method('setStoreId')->willReturnSelf();
        $product->method('load')->willThrowException(new \RuntimeException('broken product'));
        $factory = $this->createMock(\Magento\Catalog\Model\ProductFactory::class);
        $factory->method('create')->willReturn($product);
        $generator = $this->generator($feed, new Batch(['enabled' => true, 'limit' => 1]), 1, 0);
        foreach ([
            'productFactory' => $factory,
            'memory' => $this->createMock(\MageOS\ShoppingFeed\Model\Generator\Memory::class),
            'currentIteration' => 0,
        ] as $name => $value) {
            (new \ReflectionProperty($generator, $name))->setValue($generator, $value);
        }

        $generator->processProductCallback(['row' => ['type_id' => 'custom', 'sku' => 'SKU', 'entity_id' => 1]]);

        // The page is consumed, so the generation ends here instead of queueing the same page again.
        $this->expectException(FeedException::class);
        $this->expectExceptionMessage('None of the 1 matching products');
        $this->publish($generator);
    }

    /** @return array<string, array{bool}> */
    public static function rejectedProducts(): array
    {
        return ['disabled type' => [false], 'product cannot be loaded' => [true]];
    }

    /** @return Feed&MockObject */
    private function feed(): Feed
    {
        $feed = $this->createMock(Feed::class);
        $feed->method('getId')->willReturn(7);
        return $feed;
    }

    /**
     * Generator that has walked every product of its last or only batch.
     */
    private function generator(Feed $feed, Batch $batch, int $total, int $exported): Generator
    {
        $generator = (new \ReflectionClass(Generator::class))->newInstanceWithoutConstructor();
        foreach ([
            'feed' => $feed,
            'batch' => $batch,
            'fileDriver' => new File(),
            'logger' => $this->createMock(Logger::class),
            'eventManager' => $this->createMock(\Magento\Framework\Event\ManagerInterface::class),
            'countProductsExported' => $exported,
            'currentIteration' => min($total, 7),
        ] as $name => $value) {
            (new \ReflectionProperty($generator, $name))->setValue($generator, $value);
        }
        return $generator->setData(['feed_file' => $this->file, 'feed_log_file' => '/log', 'total_items' => $total]);
    }

    private function publish(Generator $generator): void
    {
        (new \ReflectionMethod($generator, 'copyDataFromTemporaryFeedFile'))->invoke($generator);
    }
}
