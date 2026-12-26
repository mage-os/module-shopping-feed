<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Cron;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Phrase;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Model\Exception as FeedException;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\PausedException;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\Logger;
use MageOS\ShoppingFeed\Model\Product\Markup;
use MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue\Collection;
use MageOS\ShoppingFeed\Test\Unit\CompatibilityTestCase;
use PHPUnit\Framework\MockObject\MockObject;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ProcessTest extends CompatibilityTestCase
{
    public function testUnexpectedThrowableMarksFeedAsErrorAndAlwaysReleasesLock(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run', 'fail'])
            ->getMock();
        $generator->method('run')->willThrowException(new \Error('generation failed'));
        $generator->expects($this->once())->method('fail');

        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('error')->with('generation failed');

        $subject = $this->createProcess($generator, $logger);
        $result = $subject->execute();

        $this->assertTrue($subject->released);
        $this->assertFalse($result);
    }

    public function testMarkupFailureMarksFeedAsErrorInsteadOfPausing(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run', 'fail'])
            ->getMock();
        $generator->method('run')->willReturnCallback(static function (): void {
            $jit = ini_get('pcre.jit');
            $limit = ini_get('pcre.backtrack_limit');
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '100');
            try {
                (new Markup())->remove('<style>' . str_repeat('a', 10000) . '</style>');
            } finally {
                ini_set('pcre.jit', (string)$jit);
                ini_set('pcre.backtrack_limit', (string)$limit);
            }
        });
        $generator->expects($this->once())->method('fail');

        $subject = $this->createProcess($generator, $this->createMock(Logger::class));

        $this->assertFalse($subject->execute());
        $this->assertTrue($subject->released);
    }

    public function testFeedExceptionFailsTheGenerationInsteadOfPausing(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run', 'fail'])
            ->getMock();
        $generator->method('run')->willThrowException(
            new FeedException(new Phrase('Couldn\'t find attribute \'%1\'.', ['removed_attribute']))
        );
        $generator->expects($this->once())->method('fail');
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())->method('error')->with('Couldn\'t find attribute \'removed_attribute\'.');

        $subject = $this->createProcess($generator, $logger);

        $this->assertFalse($subject->execute());
        $this->assertTrue($subject->released);
    }

    public function testPausedBatchSucceedsWithoutFailingTheFeed(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run', 'fail'])
            ->getMock();
        $generator->method('run')->willThrowException(new PausedException(new Phrase('paused')));
        $generator->expects($this->never())->method('fail');
        $logger = $this->createMock(Logger::class);
        $logger->expects($this->never())->method('error');
        $logger->expects($this->once())->method('notice')->with('paused');

        $subject = $this->createProcess($generator, $logger);

        $this->assertTrue($subject->execute());
        $this->assertTrue($subject->released);
    }

    public function testFailureBeforeTheGeneratorExistsFailsTheQueueItem(): void
    {
        $failure = new \RuntimeException('feed could not be loaded');
        $queue = $this->createCompatibleMock(Queue::class, ['getGenerator', 'setRunning', 'getFeedId', 'fail']);
        $queue->method('getFeedId')->willReturn(17);
        $queue->method('setRunning')->willReturnSelf();
        $queue->method('getGenerator')->willThrowException($failure);
        $queue->expects($this->once())->method('fail')->with($failure, 17, 0);

        $subject = $this->createProcess(null, $this->createMock(Logger::class), $queue);

        $this->assertFalse($subject->execute());
        $this->assertTrue($subject->released);
    }

    public function testFailedReloadStillFailsTheOriginalQueueItem(): void
    {
        $failure = new \RuntimeException('queue could not be reloaded');
        $queue = $this->createCompatibleMock(Queue::class, ['load', 'getGenerator', 'setRunning', 'getFeedId', 'fail']);
        $queue->setId(42);
        $queue->method('load')->willThrowException($failure);
        // The reload cleared the item, so the ID must come from before it.
        $queue->expects($this->once())->method('fail')->with($failure, 17, 42);

        $subject = $this->createProcess(null, $this->createMock(Logger::class), $queue);

        $this->assertFalse($subject->execute());
    }

    public function testUnwritableLogDoesNotPreventCleanup(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run', 'fail'])
            ->getMock();
        $generator->method('run')->willThrowException(new \RuntimeException('generation failed'));
        $generator->expects($this->once())->method('fail');
        $logger = $this->createMock(Logger::class);
        $logger->method('error')->willThrowException(new \UnexpectedValueException('log is not writable'));
        $subject = $this->createProcess($generator, $logger);

        try {
            $subject->execute();
            $this->fail('An unwritable log is reported to the caller.');
        } catch (\UnexpectedValueException $exception) {
            $this->assertSame('log is not writable', $exception->getMessage());
        }
        $this->assertTrue($subject->released);
    }

    public function testCleanupFailureKeepsTheResultAndReleasesTheLock(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run', 'fail'])
            ->getMock();
        $generator->method('run')->willThrowException(new \RuntimeException('first failure'));
        $generator->method('fail')->willThrowException(new \RuntimeException('cleanup failure'));
        $messages = [];
        $logger = $this->createMock(Logger::class);
        $logger->method('error')->willReturnCallback(static function ($message) use (&$messages): void {
            $messages[] = (string)$message;
        });

        $subject = $this->createProcess($generator, $logger);

        $this->assertFalse($subject->execute());
        $this->assertTrue($subject->released);
        $this->assertSame(['first failure', 'cleanup failure'], $messages);
    }

    public function testSuccessfulGenerationAlwaysReleasesLock(): void
    {
        $generator = $this->getMockBuilder(Generator::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['run'])
            ->getMock();
        $generator->expects($this->once())->method('run');

        $subject = $this->createProcess($generator, $this->createMock(Logger::class));
        $result = $subject->execute();

        $this->assertTrue($subject->released);
        $this->assertTrue($result);
    }

    public function testCompletedQueueIsNotRunAgainAfterAcquiringTheLock(): void
    {
        $generator = $this->getMockBuilder(Generator::class)->disableOriginalConstructor()
            ->onlyMethods(['run'])->getMock();
        $generator->expects($this->never())->method('run');
        $queue = $this->createCompatibleMock(Queue::class, ['load', 'getGenerator', 'setRunning', 'getFeedId']);
        $queue->setId(42);
        $queue->method('getFeedId')->willReturn(17);
        $queue->expects($this->once())->method('load')->with(42)->willReturnSelf();
        $queue->expects($this->never())->method('setRunning');
        $subject = $this->createProcess($generator, $this->createMock(Logger::class), $queue);
        $this->assertTrue($subject->execute());
        $this->assertTrue($subject->released);
    }

    public function testReleaseLockUnlocksAndClosesHandle(): void
    {
        $subject = new Process(
            $this->createMock(DirectoryList::class),
            new File(),
            $this->createMock(Logger::class),
            $this->createMock(Collection::class),
            $this->createMock(ScopeConfigInterface::class)
        );
        $handle = tmpfile();
        $this->assertIsResource($handle);
        flock($handle, LOCK_EX);

        $property = new \ReflectionProperty(Process::class, 'lockFile');
        $property->setValue($subject, $handle);

        $subject->releaseLock();

        $this->assertFalse(is_resource($handle));
        $this->assertNull($property->getValue($subject));
    }

    /**
     * @param (Queue&MockObject)|null $queue
     * @return Process&object{released: bool}
     */
    private function createProcess(?Generator $generator, Logger $logger, ?Queue $queue = null): Process
    {
        $queue = $queue ?? $this->createCompatibleMock(
            Queue::class,
            ['getGenerator', 'setRunning', 'getFeedId']
        );
        $queue->method('getFeedId')->willReturn(17);
        if ($generator !== null) {
            $queue->method('getGenerator')->willReturn($generator);
        }
        $queue->method('setRunning')->willReturnSelf();

        $collection = $this->getMockBuilder(Collection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getQueue'])
            ->getMock();
        $collection->method('getQueue')->willReturn($queue);

        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->with(Process::XML_PATH_ENABLED)->willReturn(true);

        return new class (
            $this->createMock(DirectoryList::class),
            $this->createMock(File::class),
            $logger,
            $collection,
            $scopeConfig
        ) extends Process {
            /**
             * Whether releaseLock() was called
             *
             * @var bool
             */
            public bool $released = false;

            public function acquireLock()
            {
                return true;
            }

            public function releaseLock()
            {
                $this->released = true;
                return $this;
            }
        };
    }
}
