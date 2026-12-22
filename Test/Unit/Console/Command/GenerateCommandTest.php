<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Console\Cli;
use MageOS\ShoppingFeed\Console\Command\GenerateCommand;
use MageOS\ShoppingFeed\Cron\Process;
use MageOS\ShoppingFeed\Cron\ProcessFactory;
use MageOS\ShoppingFeed\Model\Generator;
use MageOS\ShoppingFeed\Model\Generator\Queue;
use MageOS\ShoppingFeed\Model\Generator\QueueFactory;
use MageOS\ShoppingFeed\Model\Logger;
use MageOS\ShoppingFeed\Model\Logger\Handler\Console;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class GenerateCommandTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function generationModes(): array
    {
        return [
            'queue' => [[]],
            'single feed' => [['feed_id' => '2']],
            'SKU preview' => [['feed_id' => '2', 'test_sku' => 'configurable']],
        ];
    }

    /**
     * @dataProvider generationModes
     * @param array<string, string> $arguments
     */
    #[DataProvider('generationModes')]
    public function testCliUsesCronAreaForConfigurableStock(array $arguments): void
    {
        $state = $this->createMock(State::class);
        $state->expects(self::once())->method('setAreaCode')->with(Area::AREA_CRONTAB);
        $process = $this->createMock(Process::class);
        $process->method('setDetached')->willReturnSelf();
        $processFactory = $this->createStub(ProcessFactory::class);
        $processFactory->method('create')->willReturn($process);
        $queueFactory = $this->createStub(QueueFactory::class);

        if (isset($arguments['test_sku'])) {
            $generator = $this->createMock(Generator::class);
            $generator->expects(self::once())->method('run');
            $generator->method('getTestOutput')->willReturn([]);
            $queue = $this->createStub(Queue::class);
            $queue->method('getGenerator')->willReturn($generator);
            $queueFactory->method('create')->willReturn($queue);
        } else {
            $process->expects(self::once())->method('execute')->willReturn(true);
        }

        $tester = new CommandTester(new GenerateCommand(
            $state,
            $processFactory,
            $queueFactory,
            $this->createStub(Logger::class),
            $this->createStub(Console::class)
        ));
        self::assertSame(Cli::RETURN_SUCCESS, $tester->execute($arguments));
    }

    public function testQueueGenerationReturnsFailureWhenProcessingFails(): void
    {
        $process = $this->getMockBuilder(Process::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setDetached', 'execute'])
            ->getMock();
        $process->method('setDetached')->willReturnSelf();
        $process->method('execute')->willReturn(false);

        $processFactory = $this->createMock(ProcessFactory::class);
        $processFactory->method('create')->willReturn($process);

        $command = new GenerateCommand(
            $this->createMock(State::class),
            $processFactory,
            $this->createMock(QueueFactory::class),
            $this->createMock(Logger::class),
            $this->createMock(Console::class)
        );

        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Cli::RETURN_FAILURE, $exitCode);
        $this->assertStringContainsString('Generation failed.', $tester->getDisplay());
        $this->assertStringNotContainsString('Done!', $tester->getDisplay());
    }
}
