<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\ProductSelection;

use MageOS\ShoppingFeed\Model\ProductSelection\Parents;
use MageOS\ShoppingFeed\Test\Unit\CompatibilityTestCase;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ParentsTest extends CompatibilityTestCase
{
    public function testSharedParentLoadsOnceButStoreAndGenerationChangesReloadIt(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $connection->method('fetchCol')->willReturn([10]);
        $connection->method('fetchAll')->willReturn([
            ['child_id' => 7, 'parent_id' => 10], ['child_id' => 8, 'parent_id' => 10]
        ]);
        $relation = $this->createMock(Relation::class);
        $relation->method('getConnection')->willReturn($connection);
        $relation->method('getMainTable')->willReturn('catalog_product_relation');
        $parent = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $parent->setData(['entity_id' => 10, 'sku' => 'parent']);
        $collection = $this->createMock(Collection::class);
        foreach (['setStoreId', 'addStoreFilter', 'addAttributeToSelect', 'addIdFilter'] as $method) {
            $collection->method($method)->willReturnSelf();
        }
        $collection->method('getIterator')->willReturnCallback(static fn () => new \ArrayIterator([$parent]));
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::exactly(3))->method('create')->willReturn($collection);
        $parents = new Parents($relation, $factory);
        $child = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $child->setData('entity_id', 7);
        self::assertSame([$parent], [...$parents->get($child, 1)]);
        $child->setData('entity_id', 8);
        self::assertSame([$parent], [...$parents->get($child, 1)]);
        self::assertSame([$parent], [...$parents->get($child, 2)]);
        $parents->reset(['sku']);
        self::assertSame([$parent], [...$parents->get($child, 2)]);
    }

    public function testDistinctParentsLoadInBatchesAndStayPerChild(): void
    {
        $rows = [];
        for ($child = 1; $child <= 300; $child++) {
            $rows[] = ['child_id' => $child, 'parent_id' => 1000 + $child];
        }
        $rows[] = ['child_id' => 5, 'parent_id' => 2000];
        $connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $connection->expects(self::once())->method('fetchAll')->willReturn(array_reverse($rows));
        $relation = $this->createMock(Relation::class);
        $relation->method('getConnection')->willReturn($connection);
        $relation->method('getMainTable')->willReturn('catalog_product_relation');
        $loads = [];
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturnCallback(function () use (&$loads) {
            $ids = [];
            $collection = $this->createMock(Collection::class);
            foreach (['setStoreId', 'addStoreFilter', 'addAttributeToSelect'] as $method) {
                $collection->method($method)->willReturnSelf();
            }
            $collection->method('addIdFilter')->willReturnCallback(
                function (array $filter) use (&$ids, &$loads, $collection) {
                    $ids = $filter;
                    $loads[] = count($filter);
                    return $collection;
                }
            );
            $collection->method('getIterator')->willReturnCallback(function () use (&$ids) {
                // Parent 2000 is outside the feed website, so the collection leaves it out.
                return new \ArrayIterator(array_map(
                    fn (int $id): Product => $this->product($id),
                    array_values(array_diff($ids, [2000]))
                ));
            });
            return $collection;
        });
        $parents = new Parents($relation, $factory);
        $child = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();

        for ($id = 1; $id <= 300; $id++) {
            $child->setData('entity_id', $id);
            $result = [...$parents->get($child, 1)];
            self::assertSame([1000 + $id], array_map(static fn (Product $p): int => (int)$p->getId(), $result));
        }
        self::assertSame([128, 128, 45], $loads);
    }

    /** @dataProvider categoryRules */
    #[\PHPUnit\Framework\Attributes\DataProvider('categoryRules')]
    public function testCategoryIdsLoadOncePerBatchOnlyForCategoryRules(bool $categories): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $connection->method('select')->willReturn($select);
        $rows = [];
        for ($child = 1; $child <= 200; $child++) {
            $rows[] = ['child_id' => $child, 'parent_id' => 1000 + $child];
        }
        $connection->method('fetchAll')->willReturn($rows);
        $relation = $this->createMock(Relation::class);
        $relation->method('getConnection')->willReturn($connection);
        $relation->method('getMainTable')->willReturn('catalog_product_relation');
        $categoryLoads = 0;
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturnCallback(function () use (&$categoryLoads) {
            $ids = [];
            $collection = $this->createMock(Collection::class);
            foreach (['setStoreId', 'addStoreFilter', 'addAttributeToSelect'] as $method) {
                $collection->method($method)->willReturnSelf();
            }
            $collection->method('addIdFilter')->willReturnCallback(
                function (array $filter) use (&$ids, $collection) {
                    $ids = $filter;
                    return $collection;
                }
            );
            $collection->method('addCategoryIds')->willReturnCallback(
                function () use (&$categoryLoads, $collection) {
                    $categoryLoads++;
                    return $collection;
                }
            );
            $collection->method('getIterator')->willReturnCallback(function () use (&$ids) {
                return new \ArrayIterator(array_map(fn (int $id): Product => $this->product($id), $ids));
            });
            return $collection;
        });
        $parents = new Parents($relation, $factory);
        $parents->reset(['status'], $categories);
        $child = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        for ($id = 1; $id <= 200; $id++) {
            $child->setData('entity_id', $id);
            self::assertCount(1, [...$parents->get($child, 1)]);
        }

        // 200 distinct parents load in two batches of up to 128.
        self::assertSame($categories ? 2 : 0, $categoryLoads);
    }

    /** @return array<string, array{bool}> */
    public static function categoryRules(): array
    {
        return ['parent category rule' => [true], 'no parent category rule' => [false]];
    }

    private function product(int $id): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $product->setData('entity_id', $id);
        return $product;
    }
}
