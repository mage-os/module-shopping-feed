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


namespace MageOS\ShoppingFeed\Test\Unit\Model\Generator;

use Magento\Framework\TestFramework\Unit\Helper\ObjectManager as ObjectManagerHelper;
use MageOS\ShoppingFeed\Test\Unit\Model\ModelFramework;

/**
 * Class QueueTest
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class QueueTest extends ModelFramework
{
    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\Queue
     */
    protected $model;

    /**
     * @var ObjectManagerHelper
     */
    protected $objectManagerHelper;

    /**
     * @var \MageOS\ShoppingFeed\Model\Generator|\PHPUnit\Framework\MockObject\MockObject
     */
    protected $generatorMock;

    public function setUp(): void
    {
        $this->objectManagerHelper = new ObjectManagerHelper($this);

        $this->generatorMock = $this->getModelMock('MageOS\ShoppingFeed\Model\Generator');

        $generatorFactoryMock = $this->getModelMock('MageOS\ShoppingFeed\Model\Generator\Factory', ['create']);
        $generatorFactoryMock->expects($this->any())
            ->method('create')
            ->will($this->returnValue($this->generatorMock));

        $feedFactoryMock = $this->getModelMock('MageOS\ShoppingFeed\Model\FeedFactory', ['create', 'load']);
        $feedFactoryMock->expects($this->any())
            ->method('create')
            ->will($this->returnSelf());

        $batchFactory = $this->getModelMock('MageOS\ShoppingFeed\Model\Generator\BatchFactory', ['create']);
        $batchFactory->expects($this->any())
            ->method('create')
            ->will($this->returnSelf());

        $this->model = $this->objectManagerHelper->getObject(
            'MageOS\ShoppingFeed\Model\Generator\Queue',
            [
                'generatorFactory'  => $generatorFactoryMock,
                'feedFactory'       => $feedFactoryMock,
                'batchFactory'      => $batchFactory
            ]
        );
    }

    public function testFailureWithoutAGeneratorMarksTheFeedAndDeletesTheItem(): void
    {
        $failure = new \RuntimeException('feed could not be loaded');
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('critical')->with($failure);
        $resource = $this->createMock(\MageOS\ShoppingFeed\Model\ResourceModel\Feed::class);
        $resource->expects($this->once())->method('updateStatus')
            ->with(17, \MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_ERROR)
            ->willThrowException(new \RuntimeException('status not saved'));
        $resource->expects($this->once())->method('deleteQueueItem')->with(3);
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getResource')->willReturn($resource);
        $feedFactory = $this->createMock(\MageOS\ShoppingFeed\Model\FeedFactory::class);
        $feedFactory->method('create')->willReturn($feed);
        $queue = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator\Queue::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();
        (new \ReflectionProperty($queue, '_logger'))->setValue($queue, $logger);
        (new \ReflectionProperty($queue, 'feedFactory'))->setValue($queue, $feedFactory);

        try {
            $queue->fail($failure, 17, 3);
            $this->fail('The caller reports a status that could not be saved.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('status not saved', $exception->getMessage());
        }
    }

    public function testGetGenerator()
    {
        $this->assertEquals($this->generatorMock, $this->model->getGenerator());
    }

    public function testSetGetBatch()
    {
        $batch = $this->getModelMock('MageOS\ShoppingFeed\Model\Generator\Batch');

        $this->model->setBatch($batch);
        $this->assertEquals($batch, $this->model->getBatch());
    }
    public function testInterruptedRunRestartsFromZeroWhileCompletedBatchKeepsItsOffset(): void
    {
        foreach ([1 => 0, 0 => 500] as $isRead => $expectedOffset) {
            $queue = $this->getMockBuilder(\MageOS\ShoppingFeed\Model\Generator\Queue::class)
                ->disableOriginalConstructor()->onlyMethods(['save'])->getMock();
            $queue->setId(1)->setData('is_read', $isRead);
            $batch = new \MageOS\ShoppingFeed\Model\Generator\Batch([
                'enabled' => true, 'limit' => 100, 'offset' => 500,
            ]);
            $queue->setBatch($batch);
            $queue->expects($this->once())->method('save')->willReturnSelf();
            $queue->setRunning();
            $this->assertSame($expectedOffset, $batch->getOffset());
            $this->assertTrue($batch->isEnabled());
            $this->assertSame(100, $batch->getLimit());
            $this->assertTrue($queue->getIsRead());
        }
    }
}
