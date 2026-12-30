<?php
/**
 * RocketWeb
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @category  RocketWeb
 * @package   MageOS_ShoppingFeed
 * @copyright Copyright (c) 2016 RocketWeb (http://rocketweb.com)
 * @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 * @author    Rocket Web Inc.
 */


namespace MageOS\ShoppingFeed\Test\Unit\Model\Product\Mapper\Generic\Simple;

use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as ObjectManagerHelper;
use MageOS\ShoppingFeed\Test\Unit\Model\ModelFramework;

/**
 * Class ProductTypeByCategory
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ProductTypeByCategoryTest extends ModelFramework
{
    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple\ProductTypeByCategory
     */
    protected $model;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->objectManagerHelper = new ObjectManagerHelper($this);

        $this->model = $this->objectManagerHelper->getObject(
            'MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple\ProductTypeByCategory',
            [
                'categoryProvider' => $this->categoryCollectionProvider,
                'cache' => $this->cacheMock
            ]
        );
    }

    /** @dataProvider categoryIdentityModes */
    #[\PHPUnit\Framework\Attributes\DataProvider('categoryIdentityModes')]
    public function testGetSortedTaxonomyMap(bool $embeddedIds)
    {
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->adapterMock, 'getProduct', $this->productMock);
        $this->expectReturn($this->adapterMock, 'getFeed', $this->feedMock);
        $this->expectReturn($this->cacheMock, 'getCache', false);
        $this->expectAdvencedReturn(
            $this->feedMock,
            'getConfig',
            $this->returnCallback(function ($arg) use ($embeddedIds) {
                switch ($arg) {
                    case 'categories_provider_taxonomy_by_category':
                        return $embeddedIds ? [1 => ['p' => 10, 'id' => 1], 2 => ['p' => 5, 'id' => 2]]
                            : [1 => ['p' => 10], 2 => ['p' => 5]];
                    case 'categories_sort_mode':
                        return 1;
                    default:
                        return '';
                }
            })
        );
        $this->expectReturn($this->categoryCollectionProvider, 'getCategories', [
            ['id' => 1, 'level' => 1],
            ['id' => 2, 'level' => 2]
        ]);

        $this->model->addAdapter($this->adapterMock);

        $expected = [['p' => 5, 'id' => 2], ['p' => 10, 'id' => 1]];
        $cell = $this->model->getSortedTaxonomyMap();
        $this->assertEquals($expected, $cell);
    }

    public static function categoryIdentityModes(): array
    {
        return ['legacy complete rows' => [true], 'rows saved by the initial UI form' => [false]];
    }

    public function testGetSortedTaxonomyMapOrderByLevel()
    {
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->adapterMock, 'getFeed', $this->feedMock);
        $this->expectReturn($this->cacheMock, 'getCache', false);
        $this->expectAdvencedReturn(
            $this->feedMock,
            'getConfig',
            $this->returnCallback(function ($arg) {
                switch ($arg) {
                    case 'categories_provider_taxonomy_by_category':
                        return [
                            1 => ['p' => 10, 'id' => 1],
                            2 => ['p' => 5, 'id' => 2]
                        ];
                    case 'categories_sort_mode':
                        return 0;
                    default:
                        return '';
                }
            })
        );
        $this->expectReturn($this->categoryCollectionProvider, 'getCategories', [
            ['id' => 1, 'level' => 1],
            ['id' => 2, 'level' => 2]
        ]);

        $this->model->addAdapter($this->adapterMock);

        $expected = [['p' => 5, 'id' => 2], ['p' => 10, 'id' => 1]];
        $cell = $this->model->getSortedTaxonomyMap();
        $this->assertEquals($expected, $cell);
    }

    public function testMap()
    {
        $this->expectReturn($this->feedMock, 'getId', 1);
        $this->expectReturn($this->adapterMock, 'getProduct', $this->productMock);
        $this->expectReturn($this->adapterMock, 'getFeed', $this->feedMock);
        $this->expectReturn(
            $this->cacheMock,
            'getCache',
            [['p' => 5, 'id' => 2, 'ty' => 'value'], ['p' => 10, 'id' => 1, 'ty' => 'value 2']]
        );
        $this->expectReturn($this->productMock, 'getCategoryIds', [1,2]);
        $this->model->addAdapter($this->adapterMock);

        $params = ['column' => 'columnName'];
        $cell = $this->model->map($params);

        $this->assertEquals('value', $cell);
    }

    /**
     * The provider returns a list sorted by path, so its positions say nothing about category IDs.
     *
     * @dataProvider prioritizedMaps
     * @param array<int, array<string, mixed>> $map
     * @param int[] $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('prioritizedMaps')]
    public function testLevelsAreReadByCategoryId(int $mode, array $map, array $expected): void
    {
        $categories = [
            ['id' => '2', 'level' => '1'],
            ['id' => '40', 'level' => '2'],
            ['id' => '7', 'level' => '3'],
            ['id' => '310', 'level' => '4'],
            ['id' => '3', 'level' => '2'],
        ];
        /** @var \MageOS\ShoppingFeed\Model\Feed&\PHPUnit\Framework\MockObject\MockObject $feed */
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getId')->willReturn(1);
        $feed->method('getConfig')->willReturnCallback(static fn (string $key, $default = '') => [
            'categories_provider_taxonomy_by_category' => $map, 'categories_sort_mode' => $mode,
        ][$key] ?? $default);
        $adapter = $this->createMock(\MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple::class);
        $adapter->method('getFeed')->willReturn($feed);
        $provider = $this->createMock(\MageOS\ShoppingFeed\Model\Product\Category\CollectionProvider::class);
        $provider->method('getCategories')->willReturn($categories);
        $mapper = new \MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple\ProductTypeByCategory(
            $this->createMock(\MageOS\ShoppingFeed\Model\Logger::class),
            $provider,
            new \MageOS\ShoppingFeed\Model\Generator\Cache()
        );
        $mapper->addAdapter($adapter);

        self::assertEquals($expected, array_column($mapper->getSortedTaxonomyMap(), 'id'));
    }

    /** @return array<string, array{int, array<int, array<string, mixed>>, int[]}> */
    public static function prioritizedMaps(): array
    {
        $byLevel = \MageOS\ShoppingFeed\Model\Feed\Source\Category\PriorityMode::PRIORITY_AFTER_LEVEL;
        $byPriority = \MageOS\ShoppingFeed\Model\Feed\Source\Category\PriorityMode::PRIORITY_ONLY;
        $row = static fn (int $id, int $priority): array => ['id' => (string)$id, 'p' => $priority];
        return [
            'deepest first' => [$byLevel, [$row(2, 0), $row(3, 0), $row(7, 0), $row(310, 0)], [310, 7, 3, 2]],
            'priority within one level' => [$byLevel, [$row(3, 5), $row(40, 1), $row(310, 9)], [310, 40, 3]],
            'priority only ignores levels' => [$byPriority, [$row(310, 9), $row(2, 1), $row(7, 5)], [2, 7, 310]],
            'rows keyed by category without an embedded id' => [
                $byLevel, [2 => ['p' => 0], 310 => ['p' => 0], 7 => ['p' => 0]], [310, 7, 2],
            ],
            'embedded id wins over the row position' => [$byLevel, [7 => $row(3, 0), 3 => $row(310, 0)], [310, 3]],
            'row without a priority counts as zero' => [
                $byLevel, [$row(3, 1), ['id' => '40'], $row(310, 0)], [310, 40, 3],
            ],
            'blank priority still sorts before zero' => [
                $byPriority, [['id' => '40', 'p' => '0'], ['id' => '310', 'p' => '']], [310, 40],
            ],
            'category outside the feed tree comes last' => [$byLevel, [$row(999, 0), $row(2, 0)], [2, 999]],
        ];
    }
}
