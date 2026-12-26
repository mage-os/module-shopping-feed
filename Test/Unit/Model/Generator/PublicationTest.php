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
        file_put_contents($this->file . '.tmp', 'new');
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '.tmp'] as $file) {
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
        self::assertFileDoesNotExist($this->file . '.tmp');
    }

    public function testUnfinishedBatchWithoutRowsIsNotAFailure(): void
    {
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setId(1);
        $generator = $this->generator($this->feed(), new Batch(['enabled' => true, 'limit' => 5]), 20, 0);
        (new \ReflectionProperty($generator, 'queue'))->setValue($generator, $queue);

        $this->publish($generator);

        self::assertSame('published', file_get_contents($this->file));
        self::assertSame(0, $queue->getBatch()->getData('exported'));
    }

    /**
     * The progress messages can be older than the checkpoint, and an older version saved no counts in it.
     *
     * @dataProvider resumedCounts
     * @param array<string, int> $checkpoint
     */
    #[DataProvider('resumedCounts')]
    public function testResumedBatchCountsTheRowsOfEarlierBatches(array $checkpoint, int $exported, int $skipped): void
    {
        $feed = $this->feed();
        $feed->method('getMessages')->willReturn(['exported' => 0, 'skipped' => 1]);
        $queue = $this->getMockBuilder(Queue::class)->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
        $queue->setBatch(new Batch($checkpoint + ['enabled' => true, 'limit' => 5, 'offset' => 5]));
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

        self::assertSame($exported, $generator->getCountProductsExported());
        self::assertSame($skipped, $generator->getCountProductsSkipped());
    }

    /** @return array<string, array{array<string, int>, int, int}> */
    public static function resumedCounts(): array
    {
        return [
            'counts from the checkpoint' => [['exported' => 4, 'skipped' => 3], 4, 3],
            'checkpoint of 1.3.0' => [[], 0, 1],
        ];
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
