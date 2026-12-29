<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\SalesRule\Model\Rule;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\ObjectManager;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\Generator\Batch;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\Promotions\Provider;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Collection;
use MageOS\ShoppingFeed\Model\Uploader\UploaderFactory;
use MageOS\ShoppingFeed\Model\Uploader\UploaderInterface;
use MageOS\ShoppingFeed\Observer\Promotions;
use MageOS\ShoppingFeed\Plugin\PromotionCacheBatch;
use PHPUnit\Framework\TestCase;

/**
 * The product file and its promotions file reach the upload destination with the same promotion IDs.
 *
 * @magentoAppArea crontab
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PromotionDeliveryTest extends TestCase
{
    /** @var Feed */
    private $feed;

    /** @var int */
    private $ruleId;

    /** @var array<string, string> contents at the destination by file name */
    private $destination = [];

    /** @var string[] names in the order of their transfer */
    private $transfers = [];

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $uploader = $this->createStub(UploaderInterface::class);
        $uploader->method('upload')->willReturnCallback(function (string $file): bool {
            $name = basename($file);
            $this->transfers[] = $name;
            $this->destination[$name] = (string)file_get_contents($file);
            return true;
        });
        $factory = $this->createStub(UploaderFactory::class);
        $factory->method('create')->willReturn($uploader);
        $this->sharedInstances()->addSharedInstance($factory, UploaderFactory::class);

        foreach ([1, 2] as $number) {
            $product = $objectManager->create(Product::class);
            $product->setTypeId('simple')->setAttributeSetId(4)->setWebsiteIds([1])->setSku('promoted-' . $number)
                ->setName('Promoted ' . $number)->setPrice(10)->setWeight(1)->setVisibility(4)->setStatus(1)
                ->setStockData(['use_config_manage_stock' => 1, 'qty' => 10, 'is_in_stock' => 1]);
            $objectManager->get(ProductRepositoryInterface::class)->save($product);
        }
        $rule = $objectManager->create(Rule::class);
        $rule->setName('Sale')->setIsActive(1)->setWebsiteIds([1])->setCustomerGroupIds([0])
            ->setCouponType(Rule::COUPON_TYPE_NO_COUPON)->setSimpleAction('by_percent')->setDiscountAmount(10)
            ->setStopRulesProcessing(0)->save();
        $this->ruleId = (int)$rule->getId();

        $feed = $objectManager->create(Feed::class);
        $feed->setType('google_shopping')->setStoreId(1)->setName('Promotion delivery')
            ->setStatus(Status::STATUS_SCHEDULED)->setUseMicrodata(0)->setSchedules([])
            ->setUploads([[
                'mode' => 'ftp', 'host' => 'ftp.example.test', 'port' => 21, 'username' => 'feed',
                'password' => 'test', 'path' => '', 'gzip' => 0,
            ]]);
        $feed->getConfig()->setData('file_feed', 'offers_%s.txt')->setData('file_promotion', 'discounts_%s.txt')
            ->setData('filters_skip_column_empty', [])->setData('filters_attribute_sets', [])
            ->setData('filters_add_out_of_stock', 1)->setData('promotions_enabled', 1)
            ->setData('columns_product_columns', [
                ['column' => 'id', 'attribute' => 'sku', 'param' => '', 'order' => '10'],
                ['column' => 'promotion_id', 'attribute' => 'directive_promotions_id', 'param' => '', 'order' => '20'],
            ]);
        $feed->save();
        $this->feed = $feed;
        $this->promotion(1);
    }

    protected function tearDown(): void
    {
        $paths = Bootstrap::getObjectManager()->get(OutputPath::class);
        foreach ([$paths->getFeedFile($this->feed), $paths->getPromotionFile($this->feed)] as $path) {
            foreach (glob($path . '*') ?: [] as $file) {
                unlink($file);
            }
        }
        $this->sharedInstances()->removeSharedInstance(UploaderFactory::class);
    }

    public function testPromotionsOfAnEmptyRunAreDeliveredWithTheNextProducts(): void
    {
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_1_');
        $published = $this->publishedPromotions();

        // The promotion changes and a filter that matches nothing stops the run.
        $this->promotion(2);
        $this->attributeSets('["999999"]');
        self::assertFalse($this->generate());
        self::assertCount(2, $this->transfers);
        self::assertSame($published, $this->publishedPromotions(), 'The local files stay together as well.');

        $this->attributeSets('[]');
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_2_');

        self::assertTrue($this->generate());
        self::assertCount(5, $this->transfers, 'Unchanged promotions are not sent again.');
    }

    public function testPromotionsArePublishedAndUploadedAfterTheLastBatch(): void
    {
        self::assertTrue($this->generate(1));
        self::assertSame([], $this->transfers);
        self::assertSame('', $this->publishedPromotions());

        self::assertTrue($this->work());
        $this->assertDestination('PROMO_1_');
    }

    private function assertDestination(string $prefix): void
    {
        $id = $prefix . $this->ruleId;
        $offers = $this->destination['offers_' . $this->feed->getId() . '.txt'] ?? '';
        $discounts = $this->destination['discounts_' . $this->feed->getId() . '.txt'] ?? '';
        self::assertSame(2, substr_count($offers, $id), $offers);
        self::assertSame(1, substr_count($discounts, $id . "\t"), $discounts);
        self::assertSame(1, substr_count($discounts, 'PROMO_'), $discounts);
    }

    private function publishedPromotions(): string
    {
        $file = Bootstrap::getObjectManager()->get(OutputPath::class)->getPromotionFile($this->feed);
        return is_file($file) ? (string)file_get_contents($file) : '';
    }

    /**
     * Save the promotion as the feed form does, which keeps the hash of the last run.
     */
    private function promotion(int $counter): void
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class)->load($this->feed->getId());
        $widget = (array)$feed->getConfig('promotions_provider_widget', []);
        $widget['counter'] = $counter;
        $widget['promotion'] = [$this->ruleId => ['include' => 1, 'title' => 'Sale']];
        Bootstrap::getObjectManager()->get(Collection::class)->updatePromotionsData($feed, $widget);
    }

    private function attributeSets(string $value): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('mageos_shopping_feed_feed_config'),
            ['value' => $value],
            ['feed_id = ?' => $this->feed->getId(), 'path = ?' => 'filters_attribute_sets']
        );
    }

    private function generate(int $batchSize = 0): bool
    {
        $queue = Bootstrap::getObjectManager()->create(Queue::class);
        if ($batchSize > 0) {
            $queue->setBatch(new Batch(['enabled' => true, 'limit' => $batchSize, 'offset' => 0]));
        }
        $queue->add($this->feed);
        return $this->work();
    }

    /**
     * Process the queue item in a worker that remembers nothing of the previous one.
     */
    private function work(): bool
    {
        foreach ([
            Provider::class, PromotionCacheBatch::class,
            Promotions\Generator::class, Promotions\Publisher::class, Promotions\Uploader::class,
        ] as $class) {
            $this->sharedInstances()->removeSharedInstance($class);
        }
        return Bootstrap::getObjectManager()->create(Process::class)
            ->setDetached()->setFeedId($this->feed->getId())->execute();
    }

    private function sharedInstances(): ObjectManager
    {
        $objectManager = Bootstrap::getObjectManager();
        self::assertInstanceOf(ObjectManager::class, $objectManager);
        return $objectManager;
    }
}
