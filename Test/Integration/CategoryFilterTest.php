<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Product\CollectionProvider;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CategoryFilterTest extends TestCase
{
    private const ENABLED = 2;

    /**
     * @dataProvider selections
     * @param string[] $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('selections')]
    public function testCategorySettingsSelectProducts(bool $includeAll, bool $disableOne, array $expected): void
    {
        $disabled = $this->category('Disabled in the feed');
        $this->product('unassigned', []);
        $this->product('only-disabled', [$disabled]);
        $this->product('only-enabled', [self::ENABLED]);
        $this->product('mixed', [self::ENABLED, $disabled]);

        $map = $disableOne ? [['id' => (string)$disabled, 'd' => false]] : [];
        self::assertSame($expected, $this->skus($includeAll, $map));

        // Batches read the same selection page by page, with every product once.
        $paged = [];
        foreach (array_keys($expected) as $offset) {
            $paged[] = $this->skus($includeAll, $map, $offset);
        }
        self::assertSame(array_map(static fn (string $sku): array => [$sku], $expected), $paged);
        self::assertSame([], $this->skus($includeAll, $map, count($expected)));
        $collection = $this->collection($includeAll, $map);
        $collection->getSelect()->reset(\Magento\Framework\DB\Select::GROUP);
        self::assertSame(count($expected), (int)$collection->getSize());
    }

    /** @return array<string, array{bool, bool, string[]}> */
    public static function selections(): array
    {
        return [
            'include all, one category disabled' => [true, true, ['unassigned', 'only-enabled', 'mixed']],
            'include all, none disabled' => [true, false, ['unassigned', 'only-disabled', 'only-enabled', 'mixed']],
            'categories only, one disabled' => [false, true, ['only-enabled', 'mixed']],
            'categories only, none disabled' => [false, false, ['only-disabled', 'only-enabled', 'mixed']],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $map
     * @return string[]
     */
    private function skus(bool $includeAll, array $map, ?int $offset = null): array
    {
        $collection = $this->collection($includeAll, $map);
        if ($offset !== null) {
            $collection->getSelect()->limit(1, $offset);
        }
        return array_column($collection->getConnection()->fetchAll($collection->getSelect()), 'sku');
    }

    /**
     * @param array<int, array<string, mixed>> $map
     */
    private function collection(bool $includeAll, array $map): Collection
    {
        $feed = Bootstrap::getObjectManager()->create(Feed::class);
        $feed->setType('generic')->setStoreId(1);
        $feed->getConfig()->addData([
            'categories_include_all_products' => $includeAll ? 1 : 0,
            'categories_provider_taxonomy_by_category' => $map,
            'filters_attribute_sets' => [],
            'filters_add_out_of_stock' => 1,
        ]);
        return Bootstrap::getObjectManager()->create(CollectionProvider::class)->getCollection($feed);
    }

    private function category(string $name): int
    {
        $category = Bootstrap::getObjectManager()->create(Category::class);
        $category->setName($name)->setParentId(self::ENABLED)->setPath('1/2')->setIsActive(true)->save();
        return (int)$category->getId();
    }

    /**
     * @param int[] $categories
     */
    private function product(string $sku, array $categories): void
    {
        $product = Bootstrap::getObjectManager()->create(Product::class);
        $product->setTypeId('simple')->setAttributeSetId(4)->setWebsiteIds([1])->setSku($sku)->setName($sku)
            ->setPrice(10)->setVisibility(4)->setStatus(1)->setStockData(['qty' => 5, 'is_in_stock' => 1]);
        Bootstrap::getObjectManager()->get(ProductRepositoryInterface::class)->save($product);
        if ($categories !== []) {
            Bootstrap::getObjectManager()->get(CategoryLinkManagementInterface::class)
                ->assignProductToCategories($sku, $categories);
        }
    }
}
