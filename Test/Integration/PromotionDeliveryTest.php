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
use MageOS\ShoppingFeed\Model\Feed\Upload;
use MageOS\ShoppingFeed\Model\Generator\Batch;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\Promotions\Provider;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Collection;
use MageOS\ShoppingFeed\Model\Uploader\UploaderFactory;
use MageOS\ShoppingFeed\Model\Uploader\UploaderInterface;
use MageOS\ShoppingFeed\Observer\Promotions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The product file and its promotions file reach the upload destination with the same promotion IDs.
 *
 * In the global area for the same reason as GenerationFailureTest.
 *
 * @magentoAppArea global
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PromotionDeliveryTest extends TestCase
{
    /** @var Feed */
    private $feed;

    /** @var int */
    private $ruleId;

    /** @var array<string, string> contents at the first destination by file name */
    private $destination = [];

    /** @var string[] names in the order of their transfer */
    private $transfers = [];

    /** @var string[] the same transfers with their port and folder */
    private $targets = [];

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $factory = $this->createStub(UploaderFactory::class);
        $factory->method('create')->willReturnCallback(function (Upload $upload): UploaderInterface {
            $uploader = $this->createStub(UploaderInterface::class);
            $uploader->method('upload')->willReturnCallback(function (string $file) use ($upload): bool {
                $name = basename($file);
                $this->transfers[] = $name;
                $this->targets[] = $upload->getData('port') . $upload->getData('path') . '/' . $name;
                $this->destination[$name] = (string)file_get_contents($file);
                return true;
            });
            return $uploader;
        });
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
        $directory = dirname($paths->getFeedFile($this->feed));
        foreach (glob($directory . '/*[_.]' . $this->feed->getId() . '.t*') ?: [] as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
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

    public function testAChangedRuleAndAChangedProductAreSentWithoutAChangeToTheFeed(): void
    {
        self::assertTrue($this->generate());
        self::assertSame(['promoted-1', 'promoted-2'], $this->promotedProducts());

        $this->limitRule('SAVE10', 'sale');
        $this->renameProduct('promoted-1', 'promoted-1-sale');
        self::assertTrue($this->generate());
        $promotions = $this->destination['discounts_' . $this->feed->getId() . '.txt'] ?? '';
        self::assertStringContainsString("\tspecific_products\t", $promotions);
        self::assertStringContainsString("\tSAVE10\t", $promotions);
        self::assertSame(['promoted-1-sale'], $this->promotedProducts());
        self::assertCount(4, $this->transfers);
        $feed = Bootstrap::getObjectManager()->create(Feed::class)->load($this->feed->getId());
        self::assertSame(['PROMO_1_' . $this->ruleId], $feed->getMessages()['promotion_changed'] ?? null);

        $this->renameProduct('promoted-2', 'promoted-2-sale');
        self::assertTrue($this->generate());
        self::assertSame(['promoted-1-sale', 'promoted-2-sale'], $this->promotedProducts());
        self::assertCount(5, $this->transfers, 'Only the products have changed this time.');
    }

    /**
     * Two empty runs stage the promotions under two names, and only the last ones belong to the saved settings.
     */
    public function testAStagedFileOfAnEarlierNameIsNotPublished(): void
    {
        self::assertTrue($this->generate());
        $this->attributeSets('["999999"]');
        $this->promotion(2);
        self::assertFalse($this->generate());
        $this->edit(['file_promotion' => 'winter_%s.tsv']);
        $this->promotion(3);
        self::assertFalse($this->generate());

        $this->edit(['file_promotion' => 'discounts_%s.txt']);
        $this->attributeSets('[]');
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_3_');

        $sent = count($this->transfers);
        self::assertTrue($this->generate());
        self::assertCount($sent + 1, $this->transfers, 'Only the products are sent again.');
        $id = $this->feed->getId();
        self::assertEqualsCanonicalizing(
            ['discounts_' . $id . '.txt', 'offers_' . $id . '.txt'],
            array_map('basename', glob(dirname($this->promotionFile()) . '/*[_.]' . $id . '.t*') ?: []),
            'No staged file is left behind.'
        );
    }

    public function testPromotionsArePublishedAndUploadedAfterTheLastBatch(): void
    {
        self::assertTrue($this->generate(1));
        self::assertSame([], $this->transfers);
        self::assertSame('', $this->publishedPromotions());

        self::assertTrue($this->work());
        $this->assertDestination('PROMO_1_');
    }

    /**
     * The two files are replaced one after the other, so the first can be new while the second is not.
     */
    public function testAProductFileThatCannotBeReplacedIsRepairedByTheNextRun(): void
    {
        self::assertTrue($this->generate());
        $this->promotion(2);
        $products = Bootstrap::getObjectManager()->get(OutputPath::class)->getFeedFile($this->feed);
        unlink($products);
        mkdir($products);

        self::assertFalse($this->generate());
        self::assertStringContainsString('PROMO_2_', $this->publishedPromotions());
        self::assertCount(2, $this->transfers, 'Destinations keep the matching pair.');

        rmdir($products);
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_2_');
    }

    /**
     * The promotions stay the same, so only the edit can make the file go out again.
     *
     * @dataProvider deliveryEdits
     * @param array<string, string> $config
     * @param array<string, int|string> $upload
     * @param string[] $expected the product file and the promotions file, with %s for the feed ID
     */
    #[DataProvider('deliveryEdits')]
    public function testUnchangedPromotionsFollowAChangedFileNameOrDestination(
        array $config,
        array $upload,
        array $expected
    ): void {
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_1_');
        $this->targets = [];

        $this->edit($config, $upload);
        self::assertTrue($this->generate());
        $expected = array_map(fn (string $target): string => sprintf($target, $this->feed->getId()), $expected);
        self::assertEqualsCanonicalizing($expected, $this->targets);

        $this->targets = [];
        self::assertTrue($this->generate());
        self::assertSame([$expected[0]], $this->targets, 'The new target has the promotions now.');
    }

    /** @return array<string, array{array<string, string>, array<string, int|string>, string[]}> */
    public static function deliveryEdits(): array
    {
        return [
            'promotions file renamed' => [
                ['file_promotion' => 'winter_%s.tsv'], [], ['21/offers_%s.txt', '21/winter_%s.tsv'],
            ],
            'long promotions file name' => [
                ['file_promotion' => str_repeat('a', 240) . '_%s.txt'],
                [],
                ['21/offers_%s.txt', '21/' . str_repeat('a', 240) . '_%s.txt'],
            ],
            'other port' => [[], ['port' => 2121], ['2121/offers_%s.txt', '2121/discounts_%s.txt']],
            'other folder' => [[], ['path' => '/new'], ['21/new/offers_%s.txt', '21/new/discounts_%s.txt']],
            'gzip' => [[], ['gzip' => 1], ['21/offers_%s.txt.gz', '21/discounts_%s.txt.gz']],
        ];
    }

    public function testAnOldFileUnderTheNewNameIsReplaced(): void
    {
        self::assertTrue($this->generate());
        $old = dirname($this->promotionFile()) . '/winter_' . $this->feed->getId() . '.tsv';
        file_put_contents($old, "last year\n");

        $this->edit(['file_promotion' => 'winter_%s.tsv']);
        self::assertTrue($this->generate());
        self::assertStringContainsString('PROMO_1_' . $this->ruleId, (string)file_get_contents($old));
        self::assertSame(file_get_contents($old), $this->destination[basename($old)] ?? null);
    }

    public function testOneNameForBothFilesSendsOnlyTheProducts(): void
    {
        $this->edit(['file_promotion' => 'offers_%s.txt']);
        $name = 'offers_' . $this->feed->getId() . '.txt';
        foreach ([1, 2] as $runs) {
            self::assertTrue($this->generate());
            self::assertSame(array_fill(0, $runs, $name), $this->transfers);
            self::assertStringContainsString('promoted-1', $this->destination[$name]);
        }

        $this->edit(['file_promotion' => 'discounts_%s.txt']);
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_1_');
    }

    public function testAnEarlierNameIsSentAgainAfterRenamingBack(): void
    {
        self::assertTrue($this->generate());
        $this->edit(['file_promotion' => 'winter_%s.tsv']);
        self::assertTrue($this->generate());

        $this->destination = [];
        $this->edit(['file_promotion' => 'discounts_%s.txt']);
        self::assertTrue($this->generate());
        $this->assertDestination('PROMO_1_');
    }

    public function testAPromotionsFileThatWasDeletedIsBuiltAndSentAgain(): void
    {
        self::assertTrue($this->generate());
        unlink($this->promotionFile());
        $this->destination = [];

        self::assertTrue($this->generate());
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

    /** @return string[] SKUs with a promotion ID in the product file at the destination */
    private function promotedProducts(): array
    {
        $offers = explode("\n", $this->destination['offers_' . $this->feed->getId() . '.txt'] ?? '');
        preg_match_all('/promoted-[a-z0-9-]+/', implode("\n", preg_grep('/PROMO_/', $offers) ?: []), $skus);
        return $skus[0];
    }

    /**
     * Save the rule as its form does: with a coupon, and only for products with this text in their SKU.
     */
    private function limitRule(string $coupon, string $sku): void
    {
        $rule = Bootstrap::getObjectManager()->create(Rule::class)->load($this->ruleId);
        $rule->loadPost([
            'coupon_type' => Rule::COUPON_TYPE_SPECIFIC,
            'coupon_code' => $coupon,
            'actions' => [
                '1' => ['type' => Rule\Condition\Product\Combine::class, 'aggregator' => 'all', 'value' => '1'],
                '1--1' => [
                    'type' => Rule\Condition\Product::class, 'attribute' => 'sku', 'operator' => '{}', 'value' => $sku,
                ],
            ],
        ]);
        $rule->save();
    }

    private function renameProduct(string $sku, string $newSku): void
    {
        $products = Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class);
        $products->save($products->get($sku, true, 0, true)->setSku($newSku));
    }

    private function publishedPromotions(): string
    {
        return is_file($this->promotionFile()) ? (string)file_get_contents($this->promotionFile()) : '';
    }

    private function promotionFile(): string
    {
        return Bootstrap::getObjectManager()->get(OutputPath::class)->getPromotionFile($this->feed);
    }

    /**
     * Save the file name and the upload destination as the feed form does.
     *
     * @param array<string, string> $config
     * @param array<string, int|string> $upload
     */
    private function edit(array $config, array $upload = []): void
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class)->load($this->feed->getId());
        $feed->getConfig()->addData($config);
        $feed->setUploads(array_map(
            static fn (array $saved): array => $upload + ['password' => Upload::OBSCURED_VALUE] + $saved,
            $feed->getUploads()
        ));
        $feed->save();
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
            Provider::class,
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
