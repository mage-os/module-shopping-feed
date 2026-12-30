<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product\Adapter;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Product\Adapter\AdapterAbstract;
use MageOS\ShoppingFeed\Model\Product\Adapter\Type\Simple;
use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\AbstractAttribute;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ComplexContextTest extends TestCase
{
    /** @var ObjectManagerInterface|null */
    private ?ObjectManagerInterface $previousObjectManager = null;

    protected function setUp(): void
    {
        try {
            $this->previousObjectManager = ObjectManager::getInstance();
        } catch (\RuntimeException $missing) {
            $this->previousObjectManager = null;
        }
    }

    protected function tearDown(): void
    {
        // Also when there was none before: a mock that stays would answer for the tests that follow.
        (new \ReflectionProperty(ObjectManager::class, '_instance'))->setValue(null, $this->previousObjectManager);
    }

    /** @dataProvider visibilityCases */
    #[DataProvider('visibilityCases')]
    public function testEveryIndividuallyVisibleChildUsesItsEnabledParent(int $visibility, array $expected): void
    {
        $product = (new \ReflectionClass(Product::class))->newInstanceWithoutConstructor();
        $product->setData(['entity_id' => 1, 'type_id' => 'simple', 'visibility' => $visibility]);
        $website = $this->createMock(\Magento\Store\Model\Website::class);
        $website->method('getId')->willReturn(1);
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getWebsite')->willReturn($website);
        $feed = $this->createMock(Feed::class);
        $feed->method('getStore')->willReturn($store);
        $feed->method('isProductTypeEnabled')->willReturnCallback(static fn($type) => $type === 'configurable');
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\Pdo\Mysql::class);
        $connection->method('quoteInto')->willReturnArgument(0);
        $connection->method('select')->willReturnCallback(fn () => new \Magento\Framework\DB\Select(
            $connection,
            $this->createMock(\Magento\Framework\DB\Select\SelectRenderer::class)
        ));
        $connection->expects($expected ? $this->once() : $this->never())->method('fetchOne')->willReturn(99);
        $resource = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resource->method('getTableName')->willReturnArgument(0);
        $status = $this->createMock(AbstractAttribute::class);
        $status->method('getId')->willReturn(97);
        $eavConfig = $this->createMock(EavConfig::class);
        $eavConfig->method('getAttribute')->with(Product::ENTITY, 'status')->willReturn($status);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnMap([[EavConfig::class, $eavConfig]]);
        ObjectManager::setInstance($objectManager);
        $adapter = $this->getMockBuilder(Simple::class)->disableOriginalConstructor()
            ->onlyMethods(['getProduct', 'getFeed', 'getDbConnection'])->getMock();
        $adapter->method('getProduct')->willReturn($product);
        $adapter->method('getFeed')->willReturn($feed);
        $adapter->method('getDbConnection')->willReturn($connection);
        (new \ReflectionProperty(Simple::class, 'eavLinkField'))->setValue($adapter, 'entity_id');
        (new \ReflectionProperty(AdapterAbstract::class, 'dbResource'))->setValue($adapter, $resource);
        $result = (new \ReflectionMethod(Simple::class, 'getProductInComplexProduct'))->invoke($adapter);
        $this->assertSame($expected, $result);
    }

    public static function visibilityCases(): array
    {
        return [
            'not individually visible' => [1, []],
            'catalog' => [2, [99 => 'configurable']],
            'search' => [3, [99 => 'configurable']],
            'catalog and search' => [4, [99 => 'configurable']],
        ];
    }
}
