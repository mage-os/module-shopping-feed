<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Generator\Factory;
use PHPUnit\Framework\TestCase;

/**
 * Products without a price index row, with out of stock products left out of the feed.
 *
 * @magentoAppArea crontab
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class PriceIndexTest extends TestCase
{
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
     * @magentoDataFixture Magento/Bundle/_files/product.php
     */
    public function testBundleIsSkippedBecauseItsPriceComesFromTheIndex(): void
    {
        // The fixture is not indexed inside the test transaction.
        Bootstrap::getObjectManager()->get(\Magento\Catalog\Model\Indexer\Product\Price\Processor::class)
            ->reindexRow($this->id('bundle-product'), true);
        [$rows, $skipped] = $this->preview('bundle-product');
        self::assertCount(1, $rows);
        self::assertSame(0, $skipped);

        $this->removeIndexRow($this->id('bundle-product'));
        [$rows, $skipped] = $this->preview('bundle-product');
        self::assertSame([], $rows);
        self::assertSame(1, $skipped);
    }

    /**
     * @return array{array<int, array<string, string>>, int}
     */
    private function preview(string $sku): array
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class);
        $feed->setType('generic')->setStoreId(1)->setName('Price index')->setStatus(0)->setUseMicrodata(0)
            ->setSchedules([])->setUploads([]);
        $feed->getConfig()->addData([
            'filters_add_out_of_stock' => 0,
            'filters_skip_column_empty' => [],
            'bundle_associated_products_mode' => 0,
            'columns_product_columns' => [
                ['column' => 'id', 'attribute' => 'directive_id', 'param' => '0', 'order' => 0],
                ['column' => 'price', 'attribute' => 'directive_price', 'param' => '1', 'order' => 1],
            ],
        ]);
        $feed->save();
        $generator = Bootstrap::getObjectManager()->get(Factory::class)->create($feed, null, $sku);
        $generator->run();
        return [
            array_map(
                static fn (array $row): array => array_column($row, 'value', 'label'),
                $generator->getTestOutput()
            ),
            $generator->getCountProductsSkipped(),
        ];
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
