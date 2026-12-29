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

    /**
     * Category data is the same for every product, so one generation reads each list and path once.
     *
     * On a store with 457 products in the feed, reading them for each product took 6,768 statements.
     *
     * @magentoDataFixture Magento/Store/_files/second_store.php
     */
    public function testCategoriesAreReadOnceForEachGeneration(): void
    {
        $stores = Bootstrap::getObjectManager()->get(\Magento\Store\Model\StoreManagerInterface::class);
        $second = (int)$stores->getStore('fixture_second_store')->getId();
        $shop = $this->category('Shop', 2);
        $lights = $this->category('Lights', $shop);
        $notSecond = $this->category('Not in second', $shop);
        $this->setActive($notSecond, $second, 0);
        $cache = new Cache();
        $lists = 0;
        $collections = 0;
        $loads = 0;
        $mapper = $this->mapper(1000, $cache, $lists, $collections, $loads);
        $product = function (array $categoryIds, int $storeId) use ($mapper, $cache): string {
            $value = $this->map($mapper, $categoryIds, $storeId);
            // As AdapterAbstract::afterMap() does after every product.
            $cache->setCache('row', []);
            return $value;
        };

        self::assertSame('Shop > Lights', $product([$lights], 1));
        self::assertSame('Shop > Not in second', $product([$notSecond], 1));
        self::assertSame('Shop > Lights', $product([$lights, 999999], 1));
        self::assertSame(1, $lists, 'Three products of one generation need one list of store categories.');
        self::assertSame(3, $collections, 'One list and one path for each of the two categories.');
        self::assertSame(2, $loads, 'Each of the two categories is loaded once; 999999 is not in the store.');

        // A feed of another store view has its own list and paths, and must not get the first one's answers.
        self::assertSame('', $product([$notSecond], $second));
        self::assertSame('Shop > Lights', $product([$lights], $second));
        self::assertSame(2, $lists);
        self::assertSame(5, $collections);
        self::assertSame(3, $loads, 'Only the category that is active in the second store view is loaded.');

        // The generator empties its cache when a run starts, so the next run sees a category that changed.
        $this->setActive($lights, 1, 0);
        self::assertSame('Shop > Lights', $product([$lights], 1), 'Same generation, same answer.');
        $cache->reset();
        self::assertSame('', $product([$lights], 1));
        self::assertSame(3, $lists);
        self::assertSame(6, $collections);
        self::assertSame(3, $loads, 'An inactive category is not in the list, so it is not loaded.');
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
        $lists = 0;
        $collections = 0;
        $loads = 0;
        $mapper = $this->mapper($rowOffset, new Cache(), $lists, $collections, $loads);
        return $this->map($mapper, $categoryIds, $storeId, 10);
    }

    /**
     * @param int $lists Counts the collections that were asked for their entity IDs, which only the list of
     *                   active store categories is
     * @param int $collections Counts every category collection: the lists, and one for each path that is built
     * @param int $loads Counts the category models that are created to load one category
     */
    private function mapper(
        int $rowOffset,
        Cache $cache,
        int &$lists,
        int &$collections,
        int &$loads
    ): ProductTypeMagentoCategory {
        $om = Bootstrap::getObjectManager();
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturnCallback(
            function () use ($om, $rowOffset, &$lists, &$collections): Collection {
                /** @var RowKeyedCategoryCollection $collection */
                $collection = $om->create(RowKeyedCategoryCollection::class);
                $collection->rowOffset = $rowOffset;
                $collection->entityIdReads = &$lists;
                $collections++;
                return $collection;
            }
        );
        $categoryFactory = $this->createMock(\Magento\Catalog\Model\CategoryFactory::class);
        $categoryFactory->method('create')->willReturnCallback(
            static function () use ($om, &$loads): \Magento\Catalog\Model\Category {
                $loads++;
                return $om->create(\Magento\Catalog\Model\Category::class);
            }
        );
        return new ProductTypeMagentoCategory(
            $this->createMock(Logger::class),
            $cache,
            $categoryFactory,
            $factory
        );
    }

    /**
     * @param int[] $categoryIds
     */
    private function map(ProductTypeMagentoCategory $mapper, array $categoryIds, int $storeId, int $max = 1): string
    {
        $om = Bootstrap::getObjectManager();
        $store = $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore($storeId);
        $product = $om->create(\Magento\Catalog\Model\Product::class);
        $product->setData('category_ids', $categoryIds);
        $feed = $this->createMock(Feed::class);
        // A feed belongs to one store view.
        $feed->method('getId')->willReturn(100 + $storeId);
        $feed->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $default);
        $filter = $this->createMock(Filter::class);
        $filter->method('cleanField')->willReturnArgument(0);
        $adapter = $this->createMock(Simple::class);
        $adapter->method('getProduct')->willReturn($product);
        $adapter->method('getFeed')->willReturn($feed);
        $adapter->method('getStore')->willReturn($store);
        $adapter->method('getFilter')->willReturn($filter);
        $mapper->addAdapter($adapter);
        return (string)$mapper->map(['param' => $max]);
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
