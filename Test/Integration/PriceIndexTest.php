<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Feed\Source\Status as FeedStatus;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Factory;
use MageOS\ShoppingFeed\Model\Generator\PausedException;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\Uploader\UploaderFactory;
use MageOS\ShoppingFeed\Model\Uploader\UploaderInterface;
use PHPUnit\Framework\TestCase;

/**
 * Products without a price index row, with out of stock products left out of the feed.
 *
 * Not in the crontab area: on Magento 2.4.9 the test framework deletes its test modules before open sessions close,
 * and closing one that was opened in that area then fails the whole run while it reads their configuration.
 *
 * @magentoAppArea global
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PriceIndexTest extends TestCase
{
    /** @var int Store of the feeds a test generates */
    private $storeId = 1;

    /** @var int[] Websites of the products a test creates */
    private $websiteIds = [1];

    /** @var int[] Feeds saved by a test that runs without database isolation */
    private $feedIds = [];

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testProductEnabledOnlyInTheStoreViewIsExportedWithItsLivePrice(): void
    {
        $id = $this->id('simple');
        $action = Bootstrap::getObjectManager()->get(Action::class);
        $action->updateAttributes([$id], ['status' => Status::STATUS_DISABLED], 0);
        $action->updateAttributes([$id], ['status' => Status::STATUS_ENABLED], 1);
        $this->removeIndexRow($id);

        [$rows, $skipped] = $this->preview('simple');

        self::assertSame([['id' => (string)$id, 'price' => '10.00 USD']], $rows);
        self::assertSame(0, $skipped);
    }

    /**
     * The feed has no adapter for the type of another module, so its price can be empty. It stays out, as before.
     */
    public function testAProductOfAnotherTypeStillNeedsItsIndexRow(): void
    {
        $this->simple('feed-other', 9);
        $this->simple('feed-9', 9);
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('catalog_product_entity'),
            ['type_id' => 'feed_other'],
            ['entity_id = ?' => $this->id('feed-other')]
        );
        $config = ['filters_product_types' => ['simple', 'feed_other']];
        self::assertSame([['feed-other' => '9.00 USD'], 0], $this->previewPrices('feed-other', $config));

        $this->removeIndexRow($this->id('feed-other'));
        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame([[], 0], $this->previewPrices('feed-other', $config));
        self::assertSame([['feed-9' => '9.00 USD'], 0], $this->previewPrices('feed-9', $config));
    }

    /**
     * @dataProvider stockSettings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stockSettings')]
    public function testDynamicBundleIsSkippedOnlyForASaleableComponentThatCouldLowerItsPrice(int $addOutOfStock): void
    {
        $this->simple('feed-9', 9);
        $this->simple('feed-25', 25);
        $this->bundle('feed-kit', 0, [[1, ['feed-9', 'feed-25']]]);
        $config = ['filters_add_out_of_stock' => $addOutOfStock];
        $complete = [[['sku' => 'feed-kit', 'price' => '9.00 USD']], 0];
        self::assertSame($complete, $this->previewSku('feed-kit', $config));

        $this->removeIndexRow($this->id('feed-kit'));
        self::assertSame($complete, $this->previewSku('feed-kit', $config), 'Its own row is not used.');

        $this->removeIndexRow($this->id('feed-25'));
        self::assertSame($complete, $this->previewSku('feed-kit', $config), 'A dearer component changes nothing.');

        $this->index('feed-25');
        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame([[], 1], $this->previewSku('feed-kit', $config), 'Magento would say 25.00.');

        $this->outOfStock('feed-9');
        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame(
            [[['sku' => 'feed-kit', 'price' => '25.00 USD']], 0],
            $this->previewSku('feed-kit', $config),
            'An out of stock component is left out of the price on purpose.'
        );
    }

    /**
     * @dataProvider associatedModes
     * @param array<string, string> $complete
     * @param array<string, string> $incomplete
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('associatedModes')]
    public function testChildrenOfABundleWithAnUnconfirmedPriceKeepTheirRows(
        int $mode,
        array $complete,
        array $incomplete,
        int $skipped
    ): void {
        $this->simple('feed-9', 9);
        $this->simple('feed-25', 25);
        $this->bundle('feed-kit', 0, [[1, ['feed-9', 'feed-25']]]);
        $config = ['bundle_associated_products_mode' => $mode];
        self::assertSame([$complete, 0], $this->previewPrices('feed-kit', $config));

        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame([$incomplete, $skipped], $this->previewPrices('feed-kit', $config));
    }

    /** @return array<string, array{int, array<string, string>, array<string, string>, int}> */
    public static function associatedModes(): array
    {
        $children = ['feed-9' => '9.00 USD', 'feed-25' => '25.00 USD'];
        return [
            'only parent' => [0, ['feed-kit' => '9.00 USD'], [], 1],
            'only associated' => [1, $children, $children, 0],
            'both' => [2, ['feed-kit' => '9.00 USD'] + $children, $children, 1],
        ];
    }

    public function testBundlesWhosePriceDoesNotUseTheMissingRowStay(): void
    {
        $this->simple('feed-3', 3);
        $this->simple('feed-8', 8);
        $this->simple('feed-25', 25);
        $this->bundle('feed-fixed', 1, [[1, ['feed-3', 'feed-8']]], 40);
        $this->bundle('feed-addon', 0, [[1, ['feed-25']], [0, ['feed-3']]]);
        $this->bundle('feed-optional', 0, [[0, ['feed-25']], [0, ['feed-3']]]);
        $fixed = $this->previewPrices('feed-fixed');
        self::assertSame(['feed-fixed'], array_keys($fixed[0]));
        self::assertSame([['feed-addon' => '25.00 USD'], 0], $this->previewPrices('feed-addon'));
        self::assertSame([['feed-optional' => '3.00 USD'], 0], $this->previewPrices('feed-optional'));

        $this->removeIndexRow($this->id('feed-3'));

        self::assertSame($fixed, $this->previewPrices('feed-fixed'), 'A fixed price does not read the index.');
        self::assertSame([['feed-addon' => '25.00 USD'], 0], $this->previewPrices('feed-addon'), 'Optional add-on.');
        self::assertSame([[], 1], $this->previewPrices('feed-optional'), 'Without a required option, any can be it.');
        $columns = ['columns_product_columns' => [
            ['column' => 'sku', 'attribute' => 'sku', 'param' => '', 'order' => 0],
        ]];
        self::assertSame(
            [[['sku' => 'feed-optional']], 0],
            $this->previewSku('feed-optional', $columns),
            'A feed without its price has nothing to get wrong.'
        );
    }

    /**
     * Open orders use up the stock before shipment: only the index knows, and it drops the price row as well.
     */
    public function testProductsSoldOutByOpenOrdersAreNeitherExportedNorMissedInABundle(): void
    {
        $this->simple('feed-9', 9);
        $this->simple('feed-25', 25);
        $this->bundle('feed-kit', 0, [[1, ['feed-9', 'feed-25']]]);
        $this->setIndexedStatus('feed-9', 0);
        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame(['1', '0'], $this->stockValues('feed-9'));

        self::assertSame([[], 0], $this->previewPrices('feed-9'));
        self::assertSame([['feed-kit' => '25.00 USD'], 0], $this->previewPrices('feed-kit'));
        self::assertSame(
            [['feed-kit' => '25.00 USD'], 0],
            $this->previewPrices('feed-kit', ['filters_add_out_of_stock' => 1])
        );
    }

    public function testAMissingStockStatusRowLeavesNoProductOut(): void
    {
        $this->simple('feed-9', 9);
        $this->bundle('feed-kit', 0, [[1, ['feed-9']]]);
        $this->setIndexedStatus('feed-9', null);
        $this->setIndexedStatus('feed-kit', null);

        self::assertSame([['feed-9' => '9.00 USD'], 0], $this->previewPrices('feed-9'));
        self::assertSame([['feed-kit' => '9.00 USD'], 0], $this->previewPrices('feed-kit'));
    }

    /**
     * Magento leaves out a component with less stock than the bundle needs.
     */
    public function testAComponentWithTooLittleStockForTheBundleDoesNotCount(): void
    {
        $this->simple('feed-9', 9, 3);
        $this->simple('feed-15', 15);
        $this->simple('feed-25', 25);
        $this->bundle('feed-two', 0, [[1, ['feed-9', 'feed-25']]], null, 5);
        $this->bundle('feed-three', 0, [[1, ['feed-9', 'feed-15', 'feed-25']]], null, 5);
        self::assertSame([['feed-two' => '125.00 USD'], 0], $this->previewPrices('feed-two'));
        self::assertSame([['feed-three' => '75.00 USD'], 0], $this->previewPrices('feed-three'));

        $this->removeIndexRow($this->id('feed-15'));
        self::assertSame([[], 1], $this->previewPrices('feed-three'), 'The indexed 9.00 cannot be used instead.');

        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame([['feed-two' => '125.00 USD'], 0], $this->previewPrices('feed-two'));
    }

    /**
     * The stock status of the default stock is the same for every website and store view.
     */
    public function testACompositeWithNothingToBuyInTheStoreIsSkippedAndNamed(): void
    {
        $this->simple('feed-9', 9);
        $this->simple('feed-25', 25);
        $this->bundle('feed-kit', 0, [[1, ['feed-9']]]);
        $this->grouped('feed-group', ['feed-9', 'feed-25']);
        self::assertSame([['feed-kit' => '9.00 USD'], 0], $this->previewPrices('feed-kit'));
        self::assertSame([['feed-group' => '34.00 USD'], 0], $this->previewPrices('feed-group'));

        $action = Bootstrap::getObjectManager()->get(Action::class);
        $action->updateAttributes([$this->id('feed-9')], ['status' => Status::STATUS_DISABLED], 0);
        $this->index('feed-9', 'feed-kit', 'feed-group');
        $this->setIndexedStatus('feed-kit', 1);
        self::assertSame([[], 1], $this->previewPrices('feed-kit'));
        self::assertSame([['feed-group' => '25.00 USD'], 0], $this->previewPrices('feed-group'));

        $action->updateAttributes([$this->id('feed-25')], ['status' => Status::STATUS_DISABLED], 0);
        $this->index('feed-25', 'feed-group');
        $this->setIndexedStatus('feed-group', 1);
        self::assertSame([[], 1], $this->previewPrices('feed-group'));
        $rows = $this->previewSku('feed-group', ['filters_add_out_of_stock' => 1])[0];
        self::assertSame(['feed-group'], array_column($rows, 'sku'), 'The feed asks for these products.');
    }

    /**
     * Magento compares catalog prices as entered, so a taxed component must not look cheaper without its tax.
     *
     * @magentoConfigFixture current_store tax/calculation/price_includes_tax 1
     */
    public function testComponentsAreComparedByTheirCatalogPrices(): void
    {
        $om = Bootstrap::getObjectManager();
        $rate = $om->create(\Magento\Tax\Model\Calculation\Rate::class);
        $rate->setData([
            'tax_country_id' => 'US', 'tax_region_id' => 0, 'tax_postcode' => '*', 'code' => 'feed-25', 'rate' => 25,
        ])->save();
        $om->create(\Magento\Tax\Model\Calculation\Rule::class)->setData([
            'code' => 'feed-25', 'priority' => 0, 'position' => 0, 'customer_tax_class_ids' => [3],
            'product_tax_class_ids' => [2], 'tax_rate_ids' => [$rate->getId()],
        ])->save();
        $this->simple('feed-9', 9);
        $this->simple('feed-10', 10, 100, 2);
        $this->bundle('feed-kit', 0, [[1, ['feed-9', 'feed-10']]]);
        $complete = [['feed-kit' => '9.00 USD'], 0];
        self::assertSame($complete, $this->previewPrices('feed-kit'));

        $this->removeIndexRow($this->id('feed-10'));
        self::assertSame($complete, $this->previewPrices('feed-kit'), 'Dearer, although 8.00 without tax.');

        $this->index('feed-10');
        $this->removeIndexRow($this->id('feed-9'));
        self::assertSame([[], 1], $this->previewPrices('feed-kit'));
    }

    public function testASkippedBundleStillStopsAtThePhpLimits(): void
    {
        $this->bundleWithAMissingIndexRow();

        try {
            $this->previewSku('feed-kit', [], $this->reachedLimits());
            self::fail('The run stops after the skipped bundle.');
        } catch (\MageOS\ShoppingFeed\Model\Exception $exception) {
            // Without a queue item nothing can continue the run.
            self::assertStringContainsString('PHP limits were reached', $exception->getMessage());
        }
    }

    /**
     * With a queue item the next worker starts after the skipped bundles, so only this one can count and name them.
     *
     * The first one is named with the progress of the run, the second only because the run pauses.
     */
    public function testSkippedBundlesAreCountedAndNamedBeforeAQueuedRunPauses(): void
    {
        $this->bundleWithAMissingIndexRow();
        $this->bundle('feed-second', 0, [[1, ['feed-9']]]);
        $this->bundle('feed-third', 0, [[1, ['feed-9']]]);
        $this->removeIndexRow($this->id('feed-9'));
        $feed = $this->bundleFeed();
        /** @var Queue $queue */
        $queue = Bootstrap::getObjectManager()->create(Queue::class);
        $queue->add($feed);
        // As the worker does before it generates.
        $queue->setRunning();
        $generator = $this->generator($feed, $queue, null, $this->reachedLimits(2));

        try {
            try {
                $generator->run();
                self::fail('The run pauses after the second bundle.');
            } catch (PausedException $exception) {
                self::assertStringContainsString('PHP Limits reached', $exception->getMessage());
            }
            $saved = Bootstrap::getObjectManager()->create(Queue::class)->load($queue->getId())->getBatch();
            // Not cast: a checkpoint without the exported count starts again from the first product.
            self::assertSame(
                [2, 0, 2],
                [$saved->getData('offset'), $saved->getData('exported'), $saved->getData('skipped')]
            );
            $log = (string)file_get_contents($this->paths()->getLogFile($feed));
            self::assertStringContainsString('Skipped product(s) [SKU feed-kit]', $log);
            self::assertStringContainsString('Skipped product(s) [SKU feed-second]', $log);
            self::assertStringNotContainsString('feed-third', $log);
        } finally {
            $this->deleteFiles($feed);
        }
    }

    /**
     * A run whose only bundle is left out must not replace the published file or send it again.
     *
     * @dataProvider reasonsToLeaveABundleOut
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reasonsToLeaveABundleOut')]
    public function testPublishedFileStaysWhenItsOnlyBundleIsLeftOut(bool $soldOut): void
    {
        $this->simple('feed-9', 9);
        $this->simple('feed-25', 25);
        $this->bundle('feed-kit', 0, [[1, ['feed-9', 'feed-25']]]);
        $transfers = [];
        $factory = $this->createStub(UploaderFactory::class);
        $factory->method('create')->willReturnCallback(function () use (&$transfers): UploaderInterface {
            $uploader = $this->createStub(UploaderInterface::class);
            $uploader->method('upload')->willReturnCallback(static function (string $file) use (&$transfers): bool {
                $transfers[] = (string)file_get_contents($file);
                return true;
            });
            return $uploader;
        });
        /** @var \Magento\TestFramework\ObjectManager $om */
        $om = Bootstrap::getObjectManager();
        $om->addSharedInstance($factory, UploaderFactory::class);
        $feed = $this->bundleFeed([[
            'mode' => 'ftp', 'host' => 'ftp.example.test', 'port' => 21, 'username' => 'feed',
            'password' => 'test', 'path' => '', 'gzip' => 0,
        ]]);
        $file = $this->paths()->getFeedFile($feed);

        try {
            self::assertTrue($this->process($feed));
            $published = (string)file_get_contents($file);
            self::assertStringContainsString('feed-kit', $published);
            self::assertStringContainsString('9.00 USD', $published);
            self::assertSame([$published], $transfers);

            if ($soldOut) {
                $this->outOfStock('feed-9');
                $this->outOfStock('feed-25');
                $this->index('feed-kit');
            } else {
                $this->removeIndexRow($this->id('feed-9'));
            }
            self::assertFalse($this->process($feed));
            self::assertSame($published, file_get_contents($file));
            self::assertSame([$published], $transfers, 'Nothing is sent a second time.');
            $saved = Bootstrap::getObjectManager()->create(Feed::class)->load($feed->getId());
            self::assertSame(FeedStatus::STATUS_ERROR, (int)$saved->getStatus());
        } finally {
            $om->removeSharedInstance(UploaderFactory::class);
            $this->deleteFiles($feed);
        }
    }

    /** @return array<string, array{bool}> */
    public static function reasonsToLeaveABundleOut(): array
    {
        return ['nothing in it can be bought' => [true], 'its cheapest component has no index row' => [false]];
    }

    private function bundleWithAMissingIndexRow(): void
    {
        $this->simple('feed-9', 9);
        $this->bundle('feed-kit', 0, [[1, ['feed-9']]]);
        $this->removeIndexRow($this->id('feed-9'));
    }

    private function reachedLimits(int $afterProducts = 1): object
    {
        $memory = $this->createStub(\MageOS\ShoppingFeed\Model\Generator\Memory::class);
        $memory->method('isCloseToPhpLimit')->willReturnCallback(
            static function () use (&$afterProducts): bool {
                return --$afterProducts <= 0;
            }
        );
        return $memory;
    }

    /**
     * A feed that publishes a file with the bundles only, not their simple components.
     *
     * @param array<int, array<string, mixed>> $uploads
     */
    private function bundleFeed(array $uploads = []): Feed
    {
        return $this->feed([
            'file_feed' => 'price_index_%s.txt',
            'columns_product_columns' => [
                ['column' => 'sku', 'attribute' => 'sku', 'param' => '', 'order' => 0],
                ['column' => 'price', 'attribute' => 'directive_price', 'param' => '1', 'order' => 1],
            ],
            'filters_product_types' => ['bundle'],
        ], $uploads);
    }

    /**
     * Queue the feed and process it as the console and cron do.
     */
    private function process(Feed $feed): bool
    {
        /** @var Queue $queue */
        $queue = Bootstrap::getObjectManager()->create(Queue::class);
        $queue->add($feed);
        /** @var \Magento\TestFramework\ObjectManager $om */
        $om = Bootstrap::getObjectManager();
        $om->removeSharedInstance(\Magento\Bundle\Pricing\Adjustment\Calculator::class);
        /** @var Process $process */
        $process = $om->create(Process::class);
        return $process->setDetached()->setFeedId($feed->getId())->execute();
    }

    private function paths(): OutputPath
    {
        return Bootstrap::getObjectManager()->get(OutputPath::class);
    }

    private function deleteFiles(Feed $feed): void
    {
        $files = glob($this->paths()->getFeedFile($feed) . '*') ?: [];
        foreach (array_merge($files, [$this->paths()->getLogFile($feed)]) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * The parent keeps its own in-stock flag when nothing in it can be bought.
     */
    public function testBundleThatCannotBeBoughtIsLeftOutWithoutAnAvailabilityColumn(): void
    {
        $this->simple('feed-9', 9);
        $this->simple('feed-25', 25);
        $this->bundle('feed-single', 0, [[1, ['feed-9']]]);
        $this->bundle('feed-kit', 0, [[1, ['feed-9', 'feed-25']]]);
        self::assertSame([['feed-single' => '9.00 USD'], 0], $this->previewPrices('feed-single'));

        $this->outOfStock('feed-9');
        $this->index('feed-9', 'feed-single', 'feed-kit');
        self::assertSame(['1', '0'], $this->stockValues('feed-single'), 'In stock by its flag, but not saleable.');
        self::assertSame(['1', '1'], $this->stockValues('feed-kit'));

        self::assertSame([[], 0], $this->previewPrices('feed-single'));
        self::assertSame([['feed-kit' => '25.00 USD'], 0], $this->previewPrices('feed-kit'), 'Still saleable.');
        self::assertSame(
            ['feed-single'],
            array_column($this->previewSku('feed-single', ['filters_add_out_of_stock' => 1])[0], 'sku')
        );
    }

    /**
     * The stock is the right one here, so only the empty price decides.
     */
    public function testBundleWithAnEmptyPriceIsLeftOutOnlyWithoutItsIndexRow(): void
    {
        $this->simple('feed-0', 0);
        $this->bundle('feed-free', 0, [[1, ['feed-0']]]);
        self::assertSame([['feed-free' => ''], 0], $this->previewPrices('feed-free'), 'Exported as before.');

        $this->removeIndexRow($this->id('feed-free'));
        self::assertSame([[], 1], $this->previewPrices('feed-free'));
    }

    /**
     * Magento prices a bundle with the stock of the current website, which is the default one in cron and on the
     * command line. On a website with another stock the price can then be empty, too high or too low. The price index
     * row used to decide whether such a bundle was exported; without one it stays out, as before the left join.
     *
     * @magentoDbIsolation disabled
     * @magentoDataFixture Magento_InventoryApi::Test/_files/sources.php
     * @magentoDataFixture Magento_InventoryApi::Test/_files/stocks.php
     * @magentoDataFixture Magento_InventoryApi::Test/_files/stock_source_links.php
     * @magentoDataFixture Magento_InventorySalesApi::Test/_files/websites_with_stores.php
     * @magentoDataFixture Magento_InventorySalesApi::Test/_files/stock_website_sales_channels.php
     */
    public function testBundleWithoutAnIndexRowIsLeftOutOnAWebsiteWithItsOwnStock(): void
    {
        $store = Bootstrap::getObjectManager()->get(\Magento\Store\Api\StoreRepositoryInterface::class)
            ->get('store_for_us_website');
        $this->storeId = (int)$store->getId();
        $this->websiteIds = [1, (int)$store->getWebsiteId()];
        $components = ['feed-west-3' => 3, 'feed-west-8' => 8, 'feed-west-10' => 10];
        $bundles = ['feed-west-kit', 'feed-west-choice', 'feed-west-fixed'];
        $skus = array_merge($bundles, array_keys($components));
        try {
            foreach ($components as $sku => $price) {
                $this->simple($sku, $price);
            }
            // Shipped separately: only then can a component have a source of its own.
            $this->bundle('feed-west-kit', 0, [[1, ['feed-west-8']]], null, 0, 1);
            $this->bundle('feed-west-choice', 0, [[1, ['feed-west-8', 'feed-west-10']]], null, 0, 1);
            $this->bundle('feed-west-fixed', 1, [[1, ['feed-west-3']]], 10, 0, 1);
            foreach ($skus as $sku) {
                $this->sourceItem('us-1', $sku, 100);
            }
            $this->index(...$skus);
            self::assertSame(
                ['feed-west-kit' => '8.00 USD', 'feed-west-choice' => '8.00 USD', 'feed-west-fixed' => '13.00 USD'],
                $this->bundlePrices($bundles)
            );

            // Sold out on the default stock only: they can still be bought on the feed's website.
            $this->sourceItem('default', 'feed-west-3', 0);
            $this->sourceItem('default', 'feed-west-8', 0);
            $this->index(...$skus);
            self::assertSame(
                ['feed-west-kit' => '', 'feed-west-choice' => '10.00 USD', 'feed-west-fixed' => '10.00 USD'],
                $this->bundlePrices($bundles),
                'With their index rows the bundles are exported as before, with a wrong price.'
            );

            foreach ($bundles as $sku) {
                $this->removeIndexRow($this->id($sku));
                self::assertSame([[], 1], $this->previewPrices($sku), $sku);
            }
            self::assertSame(
                [['feed-west-8' => '8.00 USD'], 1],
                $this->previewPrices('feed-west-kit', ['bundle_associated_products_mode' => 2]),
                'Its component keeps its row.'
            );
            self::assertSame(
                [['feed-west-choice' => '10.00 USD'], 0],
                $this->previewPrices('feed-west-choice', ['filters_add_out_of_stock' => 1]),
                'With out of stock products the index was never joined, so nothing changes.'
            );
            self::assertSame(
                ['feed-west-choice'],
                array_column($this->previewSku('feed-west-choice', ['columns_product_columns' => [
                    ['column' => 'sku', 'attribute' => 'sku', 'param' => '', 'order' => 0],
                ]])[0], 'sku'),
                'A feed that does not read its price has nothing to get wrong.'
            );
        } finally {
            $this->deleteProductsAndFeeds(...$skus);
        }
    }

    /**
     * @param string[] $skus
     * @return array<int|string, string>
     */
    private function bundlePrices(array $skus): array
    {
        $prices = [];
        foreach ($skus as $sku) {
            $prices += $this->previewPrices($sku)[0];
        }
        return $prices;
    }

    /** @return array<string, array{int}> */
    public static function stockSettings(): array
    {
        return ['in stock only' => [0], 'with out of stock products' => [1]];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{array<int, array<string, string>>, int}
     */
    private function preview(
        string $sku,
        int $addOutOfStock = 0,
        array $config = [],
        ?object $memory = null
    ): array {
        $feed = $this->feed($config + ['filters_add_out_of_stock' => $addOutOfStock]);
        $generator = $this->generator($feed, null, $sku, $memory);
        $generator->run();
        return [
            array_map(
                static fn (array $row): array => array_column($row, 'value', 'label'),
                $generator->getTestOutput()
            ),
            $generator->getCountProductsSkipped(),
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<int, array<string, mixed>> $uploads
     */
    private function feed(array $config, array $uploads = []): Feed
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class);
        $feed->setType('generic')->setStoreId($this->storeId)->setName('Price index')->setStatus(0)->setUseMicrodata(0)
            ->setSchedules([])->setUploads($uploads);
        $feed->getConfig()->addData($config + [
            'filters_add_out_of_stock' => 0,
            'filters_skip_column_empty' => [],
            'bundle_associated_products_mode' => 0,
            'columns_product_columns' => [
                ['column' => 'id', 'attribute' => 'directive_id', 'param' => '0', 'order' => 0],
                ['column' => 'price', 'attribute' => 'directive_price', 'param' => '1', 'order' => 1],
            ],
        ]);
        $feed->save();
        $this->feedIds[] = (int)$feed->getId();
        return $feed;
    }

    private function generator(Feed $feed, ?Queue $queue, ?string $sku, ?object $memory): Generator
    {
        // Magento keeps the amounts of a bundle for the rest of the process; every generation starts without them.
        /** @var \Magento\TestFramework\ObjectManager $om */
        $om = Bootstrap::getObjectManager();
        $om->removeSharedInstance(\Magento\Bundle\Pricing\Adjustment\Calculator::class);
        /** @var Factory $factory */
        $factory = $om->get(Factory::class);
        $generator = $factory->create($feed, $queue, $sku);
        if ($memory !== null) {
            (new \ReflectionProperty(Generator::class, 'memory'))->setValue($generator, $memory);
        }
        return $generator;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{array<int|string, string>, int} Prices by SKU, and the number of skipped products
     */
    private function previewPrices(string $sku, array $config = []): array
    {
        [$rows, $skipped] = $this->previewSku($sku, $config);
        return [array_column($rows, 'price', 'sku'), $skipped];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{array<int, array<string, string>>, int}
     */
    private function previewSku(string $sku, array $config = [], ?object $memory = null): array
    {
        return $this->preview($sku, (int)($config['filters_add_out_of_stock'] ?? 0), $config + [
            'columns_product_columns' => [
                ['column' => 'sku', 'attribute' => 'sku', 'param' => '', 'order' => 0],
                ['column' => 'price', 'attribute' => 'directive_price', 'param' => '1', 'order' => 1],
            ],
        ], $memory);
    }

    private function simple(string $sku, float $price, int $qty = 100, int $taxClass = 0): void
    {
        $product = Bootstrap::getObjectManager()->create(\Magento\Catalog\Model\Product::class);
        $product->setTypeId('simple')->setAttributeSetId(4)->setWebsiteIds($this->websiteIds)
            ->setName($sku)->setSku($sku)
            ->setPrice($price)->setTaxClassId($taxClass)->setWeight(1)->setVisibility(4)
            ->setStatus(Status::STATUS_ENABLED)
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => $qty, 'is_qty_decimal' => 0, 'is_in_stock' => 1]);
        Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class)->save($product);
        $this->index($sku);
    }

    /**
     * @param array<int, array{int, string[]}> $options Whether an option is required, and the SKUs in it
     * @param int $fixedQty Quantity of each component that the customer cannot change; 0 for one that can
     * @param int $shipmentType 0 to ship the components together, 1 separately
     */
    private function bundle(
        string $sku,
        int $priceType,
        array $options,
        ?float $price = null,
        int $fixedQty = 0,
        int $shipmentType = 0
    ): void {
        $om = Bootstrap::getObjectManager();
        $product = $om->create(\Magento\Catalog\Model\Product::class);
        $product->setTypeId('bundle')->setAttributeSetId(4)->setWebsiteIds($this->websiteIds)
            ->setName($sku)->setSku($sku)
            ->setVisibility(4)->setStatus(Status::STATUS_ENABLED)->setSkuType(1)->setWeightType(1)->setWeight(1)
            ->setPriceView(0)->setPriceType($priceType)->setPrice($price)->setShipmentType($shipmentType)
            ->setStockData(['use_config_manage_stock' => 1, 'qty' => 100, 'is_qty_decimal' => 0, 'is_in_stock' => 1]);
        $optionData = $selectionData = [];
        foreach ($options as $position => [$required, $skus]) {
            $title = 'Option ' . $position;
            $optionData[] = [
                'title' => $title, 'default_title' => $title, 'type' => 'select', 'required' => $required,
            ];
            $selectionData[] = array_map(static fn (string $child): array => [
                'sku' => $child, 'selection_qty' => $fixedQty ?: 1, 'selection_price_type' => 0,
                'selection_price_value' => 3, 'can_change_quantity' => $fixedQty ? 0 : 1,
                'selection_can_change_qty' => $fixedQty ? 0 : 1,
            ], $skus);
        }
        $product = $om->get(\Magento\TestFramework\Bundle\Model\PrepareBundleLinks::class)
            ->execute($product, $optionData, $selectionData);
        $om->get(ProductRepositoryInterface::class)->save($product);
        $this->index($sku);
    }

    /**
     * @param string[] $children
     */
    private function grouped(string $sku, array $children): void
    {
        $om = Bootstrap::getObjectManager();
        $links = [];
        foreach ($children as $position => $child) {
            $link = $om->create(\Magento\Catalog\Api\Data\ProductLinkInterface::class);
            $link->setSku($sku)->setLinkType('associated')->setLinkedProductSku($child)
                ->setLinkedProductType('simple')->setPosition($position)->getExtensionAttributes()->setQty(1);
            $links[] = $link;
        }
        $product = $om->create(\Magento\Catalog\Model\Product::class);
        $product->setTypeId('grouped')->setAttributeSetId(4)->setWebsiteIds([1])->setName($sku)->setSku($sku)
            ->setVisibility(4)->setStatus(Status::STATUS_ENABLED)->setProductLinks($links)
            ->setStockData(['use_config_manage_stock' => 1, 'is_in_stock' => 1]);
        $om->get(ProductRepositoryInterface::class)->save($product);
        $this->index($sku);
    }

    /**
     * Products are not indexed on their own inside the test transaction.
     */
    private function index(string ...$skus): void
    {
        $om = Bootstrap::getObjectManager();
        $ids = array_map(fn (string $sku): int => $this->id($sku), $skus);
        $om->get(\Magento\CatalogInventory\Model\Indexer\Stock\Processor::class)->reindexList($ids, true);
        $om->get(\Magento\Catalog\Model\Indexer\Product\Price\Processor::class)->reindexList($ids, true);
    }

    /**
     * Written directly, like an import or a source update; saving the stock item can also change its parents.
     */
    private function outOfStock(string $sku): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('cataloginventory_stock_item'),
            ['is_in_stock' => 0, 'qty' => 0],
            ['product_id = ?' => $this->id($sku)]
        );
        $this->index($sku);
    }

    private function setIndexedStatus(string $sku, ?int $status): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $table = $resource->getTableName('cataloginventory_stock_status');
        $where = ['product_id = ?' => $this->id($sku)];
        if ($status === null) {
            $resource->getConnection()->delete($table, $where);
        } else {
            $resource->getConnection()->update($table, ['stock_status' => $status], $where);
        }
    }

    /**
     * @return string[] The stored in-stock flag and the indexed status
     */
    private function stockValues(string $sku): array
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $values = [];
        $columns = ['cataloginventory_stock_item' => 'is_in_stock', 'cataloginventory_stock_status' => 'stock_status'];
        foreach ($columns as $table => $column) {
            $values[] = (string)$connection->fetchOne(
                $connection->select()->from($resource->getTableName($table), $column)
                    ->where('product_id = ?', $this->id($sku))
            );
        }
        return $values;
    }

    private function sourceItem(string $source, string $sku, float $qty): void
    {
        $om = Bootstrap::getObjectManager();
        $item = $om->get(\Magento\InventoryApi\Api\Data\SourceItemInterfaceFactory::class)->create();
        $item->setSourceCode($source);
        $item->setSku($sku);
        $item->setQuantity($qty);
        $item->setStatus((int)($qty > 0));
        $om->get(\Magento\InventoryApi\Api\SourceItemsSaveInterface::class)->execute([$item]);
    }

    /**
     * For a test without database isolation: the fixtures only take back what they created themselves.
     */
    private function deleteProductsAndFeeds(string ...$skus): void
    {
        $om = Bootstrap::getObjectManager();
        $registry = $om->get(\Magento\Framework\Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        $ids = [];
        foreach ($skus as $sku) {
            try {
                $ids[] = $this->id($sku);
                $om->get(ProductRepositoryInterface::class)->deleteById($sku);
            } catch (\Magento\Framework\Exception\NoSuchEntityException $exception) {
                continue;
            }
        }
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', false);
        // Magento removes the source items of a deleted product in a queue consumer, which does not run here. Its
        // index rows stay as well, and a later fixture can use the same product ID.
        $resource = $om->get(ResourceConnection::class);
        $connection = $resource->getConnection();
        $connection->delete($resource->getTableName('inventory_source_item'), ['sku IN (?)' => $skus]);
        if ($ids !== []) {
            foreach ([
                'cataloginventory_stock_status' => 'product_id',
                'catalog_product_index_eav' => 'entity_id',
                'catalog_product_index_price' => 'entity_id',
            ] as $table => $column) {
                $connection->delete($resource->getTableName($table), [$column . ' IN (?)' => $ids]);
            }
        }
        foreach ($this->feedIds as $feedId) {
            $om->create(Feed::class)->load($feedId)->delete();
        }
        $this->feedIds = [];
    }

    private function id(string $sku): int
    {
        return (int)Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class)->get($sku)->getId();
    }

    private function removeIndexRow(int $id): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $resource->getConnection()->delete(
            $resource->getTableName('catalog_product_index_price'),
            ['entity_id = ?' => $id]
        );
    }
}
