<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea crontab
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class GenerationFailureTest extends TestCase
{
    /** @var string */
    private $file = '';

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '.tmp'] as $file) {
            if ($this->file !== '' && is_file($file)) {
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
        self::assertFileDoesNotExist($this->file . '.tmp');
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
        $feed = $this->feed(['output_params_format' => $format, 'file_feed' => 'generation_empty_%s.' . $extension]);
        $this->map($feed, 'sku');

        $this->configure($feed, 'filters_attribute_sets', '["999999"]');
        self::assertFalse($this->generate($feed));
        self::assertFileDoesNotExist($this->file, 'A feed without a published file must not get an empty one.');

        $this->configure($feed, 'filters_attribute_sets', '[]');
        self::assertTrue($this->generate($feed));
        $published = (string)file_get_contents($this->file);
        self::assertStringContainsString('simple', $published);

        // Nothing matches.
        $this->configure($feed, 'filters_attribute_sets', '["999999"]');
        $this->assertFailedWithPublishedFile($feed, $published);

        // The product matches but its only column is empty, so its row is skipped.
        $this->configure($feed, 'filters_attribute_sets', '[]');
        $this->configure($feed, 'filters_skip_column_empty', '["value"]');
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
        self::assertFileDoesNotExist($this->file . '.tmp');
        self::assertSame($published, file_get_contents($this->file));
    }

    /**
     * Save a feed with one mapped column.
     *
     * @param array<string, mixed> $config
     */
    private function feed(array $config = []): Feed
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class);
        $feed->setType('generic')->setStoreId(1)->setName('Generation failure')->setStatus(Status::STATUS_SCHEDULED)
            ->setUseMicrodata(0)->setSchedules([])->setUploads([]);
        $feed->getConfig()->setData('file_feed', 'generation_failure_%s.txt')
            ->setData('filters_skip_column_empty', [])
            ->setData('filters_add_out_of_stock', 1)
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
        $this->configure($feed, 'columns_product_columns', (string)json_encode($columns));
    }

    private function configure(Feed $feed, string $path, string $value): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('mageos_shopping_feed_feed_config'),
            ['value' => $value],
            ['feed_id = ?' => $feed->getId(), 'path = ?' => $path]
        );
    }

    /**
     * Queue the feed and process it as the console and cron do.
     */
    private function generate(Feed $feed): bool
    {
        Bootstrap::getObjectManager()->create(Queue::class)->add($feed);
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
}
