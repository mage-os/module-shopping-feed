<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\ResourceModel;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

/** Direct status writes on the feed table. */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class FeedTest extends TestCase
{
    /**
     * A status change must not rewrite generator progress or any other column of a loaded feed.
     */
    public function testStatusUpdateWritesOnlyTheStatusColumn(): void
    {
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->expects(self::once())->method('update')
            ->with('mageos_shopping_feed_feed', ['status' => 0], ['id = ?' => 7])
            ->willReturn(1);
        $resource = $this->statusResource($connection);

        self::assertSame(1, $resource->updateStatus(7, 0));
    }

    public function testStatusUpdateRejectsAnUnknownStatus(): void
    {
        $connection = $this->createMock(\Magento\Framework\DB\Adapter\AdapterInterface::class);
        $connection->expects(self::never())->method('update');
        $this->expectException(LocalizedException::class);

        $this->statusResource($connection)->updateStatus(7, 99);
    }

    private function statusResource(
        \Magento\Framework\DB\Adapter\AdapterInterface $connection
    ): \MageOS\ShoppingFeed\Model\ResourceModel\Feed {
        $resources = $this->createMock(\Magento\Framework\App\ResourceConnection::class);
        $resources->method('getConnection')->willReturn($connection);
        $resources->method('getTableName')->willReturnArgument(0);
        $context = $this->createMock(\Magento\Framework\Model\ResourceModel\Db\Context::class);
        $context->method('getResources')->willReturn($resources);
        return new \MageOS\ShoppingFeed\Model\ResourceModel\Feed(
            $context,
            $this->createMock(\Magento\Framework\Stdlib\DateTime\DateTime::class)
        );
    }
}
