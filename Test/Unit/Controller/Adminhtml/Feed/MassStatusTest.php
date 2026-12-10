<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Controller\Adminhtml\Feed;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Mass Enable and Disable change the status column and nothing else. */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class MassStatusTest extends TestCase
{
    /**
     * Mass status changes must not revalidate stored rules; one drifted feed would stop the batch.
     *
     * @param class-string<\Magento\Backend\App\Action> $class
     * @param int $status
     * @dataProvider massStatusActions
     */
    #[DataProvider('massStatusActions')]
    public function testMassStatusActionsWriteStatusOnly(string $class, int $status): void
    {
        $feed = $this->createMock(\MageOS\ShoppingFeed\Model\Feed::class);
        $feed->method('getId')->willReturn(7);
        $feed->expects(self::never())->method('save');
        $feed->expects(self::never())->method('saveStatus');
        $resource = $this->createMock(\MageOS\ShoppingFeed\Model\ResourceModel\Feed::class);
        $resource->expects(self::once())->method('updateStatus')->with(7, $status)->willReturn(1);
        $events = $this->createMock(\Magento\Framework\Event\ManagerInterface::class);
        $events->expects(self::once())->method('dispatch')
            ->with('mageos_shopping_feed_feed_status_change', self::callback(
                static fn (array $data): bool => $data['feed'] === $feed && $data['status'] === $status
            ));
        $collection = $this->createMock(\MageOS\ShoppingFeed\Model\ResourceModel\Feed\Collection::class);
        $collection->method('getItems')->willReturn([$feed]);
        $filter = $this->createMock(\Magento\Ui\Component\MassAction\Filter::class);
        $filter->method('getCollection')->willReturn($collection);
        $queue = $this->createMock(\MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue\Collection::class);
        $queue->method('addFieldToFilter')->willReturnSelf();
        $queue->method('getItems')->willReturn([]);
        $queueFactory = $this->createMock(
            \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue\CollectionFactory::class
        );
        $queueFactory->method('create')->willReturn($queue);
        $redirect = $this->createMock(\Magento\Framework\Controller\Result\Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $results = $this->createMock(\Magento\Framework\Controller\ResultFactory::class);
        $results->method('create')->willReturn($redirect);
        $context = $this->createMock(\Magento\Backend\App\Action\Context::class);
        $context->method('getResultFactory')->willReturn($results);
        $context->method('getEventManager')->willReturn($events);
        $context->method('getMessageManager')
            ->willReturn($this->createMock(\Magento\Framework\Message\ManagerInterface::class));
        $feeds = $this->createMock(\MageOS\ShoppingFeed\Model\ResourceModel\Feed\CollectionFactory::class);
        $feeds->method('create')->willReturn($collection);
        $arguments = [$context, $filter, $feeds];
        if ((new \ReflectionMethod($class, '__construct'))->getNumberOfParameters() === 5) {
            $arguments[] = $queueFactory;
        }
        $arguments[] = $resource;

        (new $class(...$arguments))->execute();
    }

    /** @return array<string, array{class-string, int}> */
    public static function massStatusActions(): array
    {
        return [
            'disable' => [
                \MageOS\ShoppingFeed\Controller\Adminhtml\Feed\MassDisable::class,
                \MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_DISABLED,
            ],
            'enable' => [
                \MageOS\ShoppingFeed\Controller\Adminhtml\Feed\MassEnable::class,
                \MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_SCHEDULED,
            ],
        ];
    }
}
