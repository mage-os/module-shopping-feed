<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Batch;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use PHPUnit\Framework\TestCase;

/**
 * Not in the crontab area: on Magento 2.4.9 the test framework deletes its test modules before open sessions close,
 * and closing one that was opened in that area then fails the whole run while it reads their configuration.
 *
 * @magentoAppArea global
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class GenerationFailureTest extends TestCase
{
    /** @var string */
    private $file = '';

    protected function tearDown(): void
    {
        if ($this->file === '') {
            return;
        }
        $shared = glob(dirname($this->file) . '/shared*.t*') ?: [];
        foreach (array_merge([$this->file], glob($this->file . '*.tmp') ?: [], $shared) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testFailedQueueRunIsReportedCleanedUpAndRecoverable(): void
    {
        $feed = $this->feed();
        $this->map($feed, 'name');
        self::assertTrue($this->generate($feed), 'The first generation publishes a file.');
        self::assertSame(Status::STATUS_COMPLETED, $this->feedStatus($feed));
        $published = (string)file_get_contents($this->file);
        self::assertStringContainsString('Simple Product', $published);

        // An attribute deleted after the feed was saved.
        $this->map($feed, 'removed_attribute');
        self::assertFalse($this->generate($feed));
        self::assertSame(Status::STATUS_ERROR, $this->feedStatus($feed));
        self::assertSame(0, $this->queued($feed), 'Cron must not find the failed run again.');
        self::assertSame([], glob($this->file . '*.tmp'));
        self::assertSame($published, file_get_contents($this->file));

        $this->map($feed, 'sku');
        self::assertTrue($this->generate($feed));
        self::assertSame(Status::STATUS_COMPLETED, $this->feedStatus($feed));
        self::assertStringContainsString("\nsimple", (string)file_get_contents($this->file));
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @dataProvider formats
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('formats')]
    public function testEmptyGenerationKeepsThePublishedFile(string $format, string $extension): void
    {
        $feed = $this->feed('generation_empty_%s.' . $extension, ['output_params_format' => $format]);
        $this->map($feed, 'sku');

        $this->config($feed, 'filters_attribute_sets', '["999999"]');
        self::assertFalse($this->generate($feed));
        self::assertFileDoesNotExist($this->file, 'A feed without a published file must not get an empty one.');

        $this->config($feed, 'filters_attribute_sets', '[]');
        self::assertTrue($this->generate($feed));
        $published = (string)file_get_contents($this->file);
        self::assertStringContainsString('simple', $published);

        // Nothing matches.
        $this->config($feed, 'filters_attribute_sets', '["999999"]');
        $this->assertFailedWithPublishedFile($feed, $published);

        // The product matches but its only column is empty, so its row is skipped.
        $this->config($feed, 'filters_attribute_sets', '[]');
        $this->config($feed, 'filters_skip_column_empty', '["value"]');
        $this->map($feed, 'manufacturer');
        $this->assertFailedWithPublishedFile($feed, $published);

        $this->map($feed, 'sku');
        self::assertTrue($this->generate($feed));
        self::assertSame(Status::STATUS_COMPLETED, $this->feedStatus($feed));
    }

    /** @return array<string, array{string, string}> */
    public static function formats(): array
    {
        return ['delimited' => ['delimited', 'txt'], 'xml' => ['xml', 'xml']];
    }

    private function assertFailedWithPublishedFile(Feed $feed, string $published): void
    {
        self::assertFalse($this->generate($feed));
        self::assertSame(Status::STATUS_ERROR, $this->feedStatus($feed));
        self::assertSame(0, $this->queued($feed));
        self::assertSame([], glob($this->file . '*.tmp'));
        self::assertSame($published, file_get_contents($this->file));
    }

    /**
     * Two feeds that write to the same file are each waiting for their next batch when one of them fails.
     *
     * @dataProvider sharedFiles
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sharedFiles')]
    public function testAFailedFeedKeepsTheCheckpointOfAnotherFeed(bool $renamed): void
    {
        $this->products(6);
        $failing = $this->feed($renamed ? 'shared_before.txt' : 'shared.txt');
        $waiting = $this->feed('shared.txt');
        $this->map($failing, 'sku');
        $this->map($waiting, 'name');
        self::assertTrue($this->generate($failing, 2));
        self::assertTrue($this->generate($waiting, 2));
        $partial = "value\nBatch 1\nBatch 2";
        self::assertContains($partial, $this->partialFiles());
        if ($renamed) {
            self::assertSame(1, $this->config($failing, 'file_feed', 'shared.txt'));
        }

        // A log that cannot be written fails the run before it opens its output.
        $log = Bootstrap::getObjectManager()->get(OutputPath::class)->getLogFile($failing);
        unlink($log);
        mkdir($log);
        try {
            self::assertFalse($this->resume($failing));
        } catch (\UnexpectedValueException $exception) {
            // The worker reports the unwritable log after it has cleaned up.
            self::assertStringContainsString('could not be opened', $exception->getMessage());
        } finally {
            rmdir($log);
        }
        self::assertSame(Status::STATUS_ERROR, $this->feedStatus($failing));
        self::assertSame(0, $this->queued($failing));
        self::assertContains($partial, $this->partialFiles(), 'The other feed can still resume.');

        self::assertTrue($this->resume($waiting));
        self::assertSame(4, $this->offset($waiting), 'It continued instead of starting again.');
        self::assertTrue($this->resume($waiting));
        self::assertSame(Status::STATUS_COMPLETED, $this->feedStatus($waiting));
        self::assertSame($this->rows('Batch '), $this->published());

        self::assertTrue($this->generate($failing), 'The repaired feed runs again.');
        self::assertSame($this->rows('batch-'), $this->published());
        // A feed cannot know the path from before a rename, so that partial file stays where it was.
        $left = $renamed ? ["value\nbatch-1\nbatch-2"] : [];
        self::assertSame($left, $this->partialFiles());
    }

    /** @return array<string, array{bool}> */
    public static function sharedFiles(): array
    {
        return ['file name changed between batches' => [true], 'settings unchanged' => [false]];
    }

    /**
     * Each feed publishes its own rows, also when their batches alternate.
     */
    public function testFeedsWithTheSameFileDoNotMixTheirBatches(): void
    {
        $this->products(4);
        $first = $this->feed('shared.txt');
        $second = $this->feed('shared.txt');
        $this->map($first, 'sku');
        $this->map($second, 'name');
        self::assertTrue($this->generate($first, 2));
        self::assertTrue($this->generate($second, 2));

        self::assertTrue($this->resume($first));
        self::assertSame($this->rows('batch-', 4), $this->published());
        self::assertTrue($this->resume($second));
        self::assertSame($this->rows('Batch ', 4), $this->published());
        self::assertSame([], $this->partialFiles());
    }

    /**
     * Save a feed with one mapped column, delimited unless the settings say otherwise.
     *
     * @param array<string, mixed> $config
     */
    private function feed(string $fileName = 'generation_failure_%s.txt', array $config = []): Feed
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class);
        $feed->setType('generic')->setStoreId(1)->setName('Generation failure')->setStatus(Status::STATUS_SCHEDULED)
            ->setUseMicrodata(0)->setSchedules([])->setUploads([]);
        $feed->getConfig()->setData('file_feed', $fileName)
            ->setData('filters_skip_column_empty', [])
            ->setData('filters_add_out_of_stock', 1)
            ->setData('output_params_enclose_cell', '')
            ->setData('columns_product_columns', [['column' => 'value', 'attribute' => 'sku', 'order' => '10']])
            ->addData($config);
        $feed->save();
        $this->file = Bootstrap::getObjectManager()->get(OutputPath::class)->getFeedFile($feed);
        return $feed;
    }

    /**
     * Point the only column at an attribute code without the save-time validation.
     */
    private function map(Feed $feed, string $attribute): void
    {
        $columns = [['column' => 'value', 'attribute' => $attribute, 'param' => '', 'order' => '10']];
        $this->config($feed, 'columns_product_columns', (string)json_encode($columns));
    }

    private function config(Feed $feed, string $path, string $value): int
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        return $resource->getConnection()->update(
            $resource->getTableName('mageos_shopping_feed_feed_config'),
            ['value' => $value],
            ['feed_id = ?' => $feed->getId(), 'path = ?' => $path]
        );
    }

    /**
     * Queue the feed and process it as the console and cron do.
     */
    private function generate(Feed $feed, int $batchSize = 0): bool
    {
        $queue = Bootstrap::getObjectManager()->create(Queue::class);
        if ($batchSize > 0) {
            $queue->setBatch(new Batch(['enabled' => true, 'limit' => $batchSize, 'offset' => 0]));
        }
        $queue->add($feed);
        return $this->resume($feed);
    }

    /**
     * Process the queue item of the feed, as the next worker does.
     */
    private function resume(Feed $feed): bool
    {
        return Bootstrap::getObjectManager()->create(Process::class)
            ->setDetached()->setFeedId($feed->getId())->execute();
    }

    private function feedStatus(Feed $feed): int
    {
        return (int)Bootstrap::getObjectManager()->create(Feed::class)->load($feed->getId())->getStatus();
    }

    private function queued(Feed $feed): int
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        return (int)$connection->fetchOne(
            $connection->select()->from($resource->getTableName('mageos_shopping_feed_feed_queue'), 'COUNT(*)')
                ->where('feed_id = ?', $feed->getId())
        );
    }

    private function offset(Feed $feed): int
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $message = $connection->fetchOne(
            $connection->select()->from($resource->getTableName('mageos_shopping_feed_feed_queue'), 'message')
                ->where('feed_id = ?', $feed->getId())
        );
        return (int)(json_decode((string)$message, true)['offset'] ?? -1);
    }

    private function products(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $product = Bootstrap::getObjectManager()->create(\Magento\Catalog\Model\Product::class);
            $product->setTypeId('simple')->setAttributeSetId(4)->setWebsiteIds([1])->setSku('batch-' . $i)
                ->setName('Batch ' . $i)->setPrice(10)->setWeight(1)->setVisibility(4)->setStatus(1)
                ->setStockData(['use_config_manage_stock' => 1, 'qty' => 10, 'is_in_stock' => 1]);
            Bootstrap::getObjectManager()->get(\Magento\Catalog\Api\ProductRepositoryInterface::class)
                ->save($product);
        }
    }

    /**
     * @return string The published file of a complete run, without its byte order mark
     */
    private function rows(string $prefix, int $count = 6): string
    {
        return "value\n" . $prefix . implode("\n" . $prefix, range(1, $count));
    }

    private function published(): string
    {
        return $this->withoutMark((string)file_get_contents(dirname($this->file) . '/shared.txt'));
    }

    /**
     * @return string[] Contents of every partial file in the feed directory
     */
    private function partialFiles(): array
    {
        return array_map(
            fn (string $file): string => $this->withoutMark((string)file_get_contents($file)),
            glob(dirname($this->file) . '/shared*.tmp') ?: []
        );
    }

    private function withoutMark(string $contents): string
    {
        return str_replace([Generator::UTF8_BOM, "\r\n"], ['', "\n"], $contents);
    }
}
