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
 * Class ProductTypeMagentoCategory
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ProductTypeMagentoCategoryTest extends ModelFramework
{
    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple\ProductTypeMagentoCategory
     */
    protected $model;

    /**
     * @inheritdoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->expectSelf($this->cacheMock, 'setCache');

        $this->objectManagerHelper = new ObjectManagerHelper($this);

        $categoryMock = $this->getModelMock(
            'Magento\Catalog\Model\Category',
            ['getName', 'getId', 'getPath', 'getParentId', 'getLevel', 'getIsActive', ]
        );
        $this->expectAdvencedReturn($categoryMock, 'getId', $this->onConsecutiveCalls(1, 1, 2, 2));
        $this->expectAdvencedReturn($categoryMock, 'getParentId', $this->onConsecutiveCalls(0, 0, 1, 1, 1));
        $this->expectAdvencedReturn($categoryMock, 'getLevel', $this->onConsecutiveCalls(1, 2));
        $this->expectAdvencedReturn($categoryMock, 'getName', $this->onConsecutiveCalls('A', 'B'));
        $this->expectAdvencedReturn($categoryMock, 'getPath', $this->onConsecutiveCalls('1/1', '1/1/2'));

        $collection = $this->objectManagerHelper->getCollectionMock(
            'Magento\Catalog\Model\ResourceModel\Category\Collection',
            [$categoryMock, $categoryMock]
        );
        $this->expectSelf(
            $collection,
            ['addAttributeToSelect', 'setStoreId', 'addPathFilter', 'addLevelFilter',
                'addAttributeToSort', 'addIsActiveFilter', 'addFieldToFilter']
        );
        $collection->method('getColumnValues')->with('entity_id')->willReturn(['4', '5', '6', '7']);
        $this->expectReturn($this->categoryCollectionFactoryMock, 'create', $collection);

        $this->model = $this->objectManagerHelper->getObject(
            'MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple\ProductTypeMagentoCategory',
            [
                'logger' => $this->loggerMock,
                'categoryFactory' => $this->categoryFactoryMock,
                'cache' => $this->cacheMock,
                'categoryCollectionFactory' => $this->categoryCollectionFactoryMock
            ]
        );
    }

    public function testMapEmpty()
    {
        $this->expectReturn($this->adapterMock, 'getFeed', $this->feedMock);
        $this->expectReturn($this->adapterMock, 'getProduct', $this->productMock);
        $this->expectReturn($this->feedMock, 'getConfig', []);

        $this->model->addAdapter($this->adapterMock);

        $expected = '';
        $cell = $this->model->map();
        $this->assertEquals($expected, $cell);
    }

    public function testMap()
    {
        // 9 is not one of the store's categories (4 to 7), so its path must never be asked for.
        $this->expectReturn($this->productMock, 'getCategoryIds', [1,5,6,9]);
        $this->expectReturn($this->adapterMock, 'getProduct', $this->productMock);
        $this->expectReturn($this->adapterMock, 'getStore', $this->storeMock);
        $this->expectReturn($this->adapterMock, 'getFeed', $this->feedMock);
        $this->expectReturn($this->productMock, 'getCategoryCollection', $this->categoryCollectionProvider);
        $this->expectReturn(
            $this->feedMock,
            'getConfig',
            [['p' => 5, 'id' => 2, 'ty' => 'value'], ['p' => 10, 'id' => 1, 'ty' => 'value 2']]
        );

        $this->expectAdvencedReturn(
            $this->cacheMock,
            'getCache',
            $this->returnCallback(function ($key, $default = []) {
                if ($key[2] === 'store_categories') {
                    // Not cached yet: the mapper reads the store's categories from the collection.
                    return $default;
                }
                // Paths are kept in the feed cache; the feed mock has no ID.
                if (in_array($key, [['feed', null, 'category_path', 1], ['feed', null, 'category_path', 9]])) {
                    $this->fail('The path of a category was read that is not in the store.');
                }
                switch ($key) {
                    case ['feed', null, 'category_path', 5]:
                        return ['root', 'category_tst'];
                    default:
                        return ['cached', 'path', 'of', $key[3]];
                }
            })
        );

        $this->model->addAdapter($this->adapterMock);

        $expected = 'cached > path > of > 6, root > category_tst';
        $cell = $this->model->map();
        $this->assertEquals($expected, $cell);
    }
}
