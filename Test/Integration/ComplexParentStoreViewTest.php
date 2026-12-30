<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status as ProductStatus;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Feed\Source\Product\AssociatedMode;
use MageOS\ShoppingFeed\Model\Feed\Source\Status;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\ResourceModel\Feed as FeedResource;
use PHPUnit\Framework\TestCase;

/**
 * Publishes feeds of two websites with Complex Product Context Prioritization on real catalog tables.
 *
 * @magentoAppArea global
 * @magentoDbIsolation disabled
 * @magentoAppIsolation enabled
 */
class ComplexParentStoreViewTest extends TestCase
{
    /** @var array<int, array{Feed, string}> Saved feeds with their files */
    private $feeds = [];

    protected function tearDown(): void
    {
        foreach ($this->feeds as [$feed, $file]) {
            Bootstrap::getObjectManager()->get(FeedResource::class)->delete($feed);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Magento saves a product status for all store views of a website, so the parent is disabled on one of two.
     *
     * @magentoDataFixture Magento/Store/_files/second_website_with_two_stores.php
     * @magentoDataFixture Magento/GroupedProduct/_files/product_grouped_in_multiple_websites.php
     */
    public function testChildReplacesItsGroupedParentOnlyWhereTheParentIsDisabled(): void
    {
        $om = Bootstrap::getObjectManager();
        $stores = $om->get(StoreManagerInterface::class);
        $default = $stores->getStore('default');
        $second = $stores->getStore('fixture_second_store');
        $products = $om->get(ProductRepositoryInterface::class);
        $parent = $products->get('grouped-product', true, 0);
        $parent->setWebsiteIds([$default->getWebsiteId(), $second->getWebsiteId()]);
        $products->save($parent);

        $sold = ['grouped-product'];
        self::assertSame($sold, $this->publishedSkus((int)$default->getId()), 'The parent stands for its child.');
        self::assertSame($sold, $this->publishedSkus((int)$second->getId()), 'On both websites.');

        $om->get(Action::class)->updateAttributes(
            [$parent->getId()],
            ['status' => ProductStatus::STATUS_DISABLED],
            (int)$second->getId()
        );

        self::assertSame($sold, $this->publishedSkus((int)$default->getId()), 'The parent is still enabled here.');
        self::assertSame(['simple'], $this->publishedSkus((int)$second->getId()), 'The child has no enabled parent.');
    }

    /**
     * Generate a feed as the console and cron do, and read the published file.
     *
     * @return string[]
     */
    private function publishedSkus(int $storeId): array
    {
        $om = Bootstrap::getObjectManager();
        $feed = $om->create(Feed::class);
        $feed->setType('generic')->setStoreId($storeId)->setName('Complex parents')
            ->setStatus(Status::STATUS_SCHEDULED)->setUseMicrodata(0)->setSchedules([])->setUploads([]);
        $feed->getConfig()->setData('file_feed', 'complex_parent_%s.txt')
            ->setData('general_complex_duplicates_check', 1)
            ->setData('filters_product_types', ['simple', 'grouped'])
            ->setData('grouped_associated_products_mode', AssociatedMode::ONLY_PARENT)
            ->setData('filters_skip_column_empty', [])
            ->setData('filters_add_out_of_stock', 1)
            ->setData('output_params_enclose_cell', '')
            ->setData('columns_product_columns', [
                ['column' => 'id', 'attribute' => 'sku', 'param' => '', 'order' => '10'],
            ]);
        $feed->save();
        $file = $om->get(OutputPath::class)->getFeedFile($feed);
        $this->feeds[] = [$feed, $file];

        $om->create(Queue::class)->add($feed);
        self::assertTrue($om->create(Process::class)->setDetached()->setFeedId($feed->getId())->execute());

        $rows = explode("\n", trim(str_replace([Generator::UTF8_BOM, "\r"], '', (string)file_get_contents($file))));
        self::assertSame('id', array_shift($rows));
        sort($rows);
        return $rows;
    }
}
