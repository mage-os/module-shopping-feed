<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Generator\Cache;
use MageOS\ShoppingFeed\Model\Logger;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple;
use MageOS\ShoppingFeed\Model\Product\Filter;
use MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple\ProductTypeMagentoCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Category paths from real categories, also with a collection keyed by other IDs, as on Adobe Commerce.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class CategoryPathTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Store/_files/second_store.php
     * @dataProvider editions
     */
    #[DataProvider('editions')]
    public function testPathsUseActiveCategoriesOfTheFeedStore(int $rowOffset): void
    {
        $stores = Bootstrap::getObjectManager()->get(\Magento\Store\Model\StoreManagerInterface::class);
        $second = (int)$stores->getStore('fixture_second_store')->getId();
        $shop = $this->category('Shop', 2);
        $lights = $this->category('Lights', $shop);
        $inactive = $this->category('Hidden', $shop, false);
        $onlySecond = $this->category('Second only', $shop, false);
        $this->setActive($onlySecond, $second, 1);
        $notSecond = $this->category('Not in second', $shop);
        $this->setActive($notSecond, $second, 0);
        $all = [1, 2, $lights, $inactive, $onlySecond, $notSecond, 999999];

        self::assertSame('Shop > Lights', $this->path([$lights], 1, $rowOffset));
        self::assertSame('', $this->path([$inactive], 1, $rowOffset));
        self::assertSame('', $this->path([1, 2], 1, $rowOffset), 'Root categories have no path.');
        self::assertSame('', $this->path([], 1, $rowOffset));
        self::assertEqualsCanonicalizing(
            ['Shop > Lights', 'Shop > Not in second'],
            explode(', ', $this->path($all, 1, $rowOffset))
        );
        self::assertEqualsCanonicalizing(
            ['Shop > Lights', 'Shop > Second only'],
            explode(', ', $this->path($all, $second, $rowOffset))
        );
    }

    /** @return array<string, array{int}> */
    public static function editions(): array
    {
        // With an offset of 1 a key is often the entity ID of a neighboring category, as in a real catalog.
        return ['Open Source' => [0], 'simulated Commerce' => [1000], 'simulated Commerce, IDs collide' => [1]];
    }

    /**
     * @param int[] $categoryIds
     */
    private function path(array $categoryIds, int $storeId, int $rowOffset): string
    {
        $om = Bootstrap::getObjectManager();
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturnCallback(function () use ($om, $rowOffset): Collection {
            /** @var RowKeyedCategoryCollection $collection */
            $collection = $om->create(RowKeyedCategoryCollection::class);
            $collection->rowOffset = $rowOffset;
            return $collection;
        });
        $store = $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore($storeId);
        $product = $om->create(\Magento\Catalog\Model\Product::class);
        $product->setData('category_ids', $categoryIds);
        $feed = $this->createMock(Feed::class);
        $feed->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $default);
        $filter = $this->createMock(Filter::class);
        $filter->method('cleanField')->willReturnArgument(0);
        $adapter = $this->createMock(Simple::class);
        $adapter->method('getProduct')->willReturn($product);
        $adapter->method('getFeed')->willReturn($feed);
        $adapter->method('getStore')->willReturn($store);
        $adapter->method('getFilter')->willReturn($filter);
        $mapper = new ProductTypeMagentoCategory(
            $this->createMock(Logger::class),
            new Cache(),
            $om->get(\Magento\Catalog\Model\CategoryFactory::class),
            $factory
        );
        $mapper->addAdapter($adapter);
        return (string)$mapper->map(['param' => 10]);
    }

    private function category(string $name, int $parentId, bool $active = true): int
    {
        $parent = Bootstrap::getObjectManager()->create(Category::class)->load($parentId);
        $category = Bootstrap::getObjectManager()->create(Category::class);
        $category->setName($name)->setParentId($parentId)->setPath($parent->getPath())->setIsActive($active)->save();
        return (int)$category->getId();
    }

    private function setActive(int $categoryId, int $storeId, int $active): void
    {
        $category = Bootstrap::getObjectManager()->create(Category::class);
        $category->setStoreId($storeId)->load($categoryId);
        $category->setIsActive($active)->save();
    }
}
