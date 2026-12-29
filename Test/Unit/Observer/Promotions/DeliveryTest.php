<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Observer\Promotions;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote\ItemFactory;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\RuleFactory;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\OutputPath;
use MageOS\ShoppingFeed\Model\Feed\Upload;
use MageOS\ShoppingFeed\Model\Generator as FeedGenerator;
use MageOS\ShoppingFeed\Model\Logger;
use MageOS\ShoppingFeed\Model\Promotions\Provider;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Collection;
use MageOS\ShoppingFeed\Model\Promotions\Provider\Map;
use MageOS\ShoppingFeed\Model\Uploader\GzipCompressor;
use MageOS\ShoppingFeed\Model\Uploader\UploaderInterface;
use MageOS\ShoppingFeed\Observer\Promotions\Generator;
use MageOS\ShoppingFeed\Observer\Promotions\Publisher;
use MageOS\ShoppingFeed\Observer\Promotions\Uploader;
use PHPUnit\Framework\TestCase;

/**
 * The promotions file is published with the product file and stays pending until each destination has it.
 *
 * Every step builds new observers, because each generation or batch can run in another worker.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class DeliveryTest extends TestCase
{
    /** @var string */
    private $file = '';

    /** @var Feed */
    private $feed;

    /** @var array<int, string[]> contents each destination received */
    private $received = [];

    /** @var bool */
    private $uploadSucceeds = true;

    protected function setUp(): void
    {
        $this->file = (string)tempnam(sys_get_temp_dir(), 'shopping-feed-promotions-');
        unlink($this->file);
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()
            ->onlyMethods(['saveMessages'])->getMock();
        $feed->setData([
            'id' => 7,
            'type' => 'google_shopping',
            'messages' => [],
            'config' => new DataObject(['promotions_enabled' => 1]),
        ]);
        $feed->setIdFieldName('id');
        $feed->method('saveMessages')->willReturnCallback(static function (array $value) use ($feed) {
            return $feed->setData('messages', array_merge($feed->getData('messages'), $value));
        });
        $this->feed = $feed;
        $this->promotion(1);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->file . '*') ?: [] as $file) {
            unlink($file);
        }
    }

    public function testPromotionsOfAFailedRunAreDeliveredByTheNextSuccessfulRun(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringContainsString('PROMO_1_1', $this->published());

        $this->promotion(2);
        $this->start();
        // The generation fails here: nothing is published or uploaded.
        self::assertStringContainsString('PROMO_1_1', $this->published());
        self::assertCount(1, $this->received[1]);

        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringContainsString('PROMO_2_1', $this->published());
        self::assertCount(2, $this->received[1]);
        self::assertStringContainsString('PROMO_2_1', $this->received[1][1]);
        self::assertSame([$this->file], glob($this->file . '*'));
    }

    public function testUnchangedPromotionsAreUploadedOnceToEachDestination(): void
    {
        foreach ([[1], [1], [1, 2]] as $destinations) {
            $this->start();
            $this->publish();
            array_map([$this, 'upload'], $destinations);
        }
        self::assertCount(1, $this->received[1]);
        self::assertCount(1, $this->received[2], 'A destination added later gets the file as well.');
    }

    public function testPromotionsPreparedByAnEarlierBatchAreUploadedAfterTheLastOne(): void
    {
        $this->start();
        self::assertFileDoesNotExist($this->file);
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertCount(1, $this->received[1]);
    }

    public function testAFailedUploadStaysPending(): void
    {
        $this->start();
        $this->publish();
        $this->uploadSucceeds = false;
        $this->upload(1);
        $this->uploadSucceeds = true;
        $this->start();
        $this->publish();
        $this->upload(1, false);
        self::assertCount(1, $this->received[1], 'Promotions wait for the products they belong to.');
        $this->upload(1);
        $this->upload(1);
        self::assertCount(2, $this->received[1]);
    }

    public function testALostStagedFileIsBuiltAgain(): void
    {
        $this->start();
        $this->publish();
        $this->promotion(2);
        $this->start();
        unlink($this->file . '.7.tmp');
        $this->start();
        $this->publish();
        self::assertStringContainsString('PROMO_2_1', $this->published());
    }

    public function testRevertedPromotionsReplaceTheStagedFile(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);
        $this->promotion(2);
        $this->start();
        $this->promotion(1);
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringContainsString('PROMO_1_1', $this->published());
        self::assertCount(1, $this->received[1], 'The destination already has this version.');
    }

    public function testAFeedFromAnEarlierVersionSendsItsPublishedFileOnce(): void
    {
        $this->start();
        $this->publish();
        // Earlier versions saved the hash and the file, but not what was delivered.
        $this->feed->setData('messages', []);
        $modified = filemtime($this->file);
        foreach ([1, 2] as $run) {
            $this->start();
            $this->publish();
            $this->upload(1);
        }
        self::assertSame($modified, filemtime($this->file));
        self::assertCount(1, $this->received[1]);
    }

    public function testOtherFeedsAndDisabledPromotionsAreNotUploaded(): void
    {
        $this->start();
        $this->publish();
        $this->feed->setData('type', 'generic');
        $this->upload(1);
        $this->feed->setData('type', 'google_shopping');
        $this->feed->getConfig()->setData('promotions_enabled', 0);
        $this->upload(1);
        self::assertSame([], $this->received);
    }

    /**
     * Save promotions as the feed form does, which keeps the stored hash.
     */
    private function promotion(int $counter): void
    {
        $widget = (array)$this->feed->getConfig('promotions_provider_widget', []);
        $widget['counter'] = $counter;
        $widget['promotion'] = [1 => ['include' => 1, 'title' => 'Sale']];
        $this->feed->getConfig()->setData('promotions_provider_widget', $widget);
    }

    private function published(): string
    {
        return (string)file_get_contents($this->file);
    }

    private function start(): void
    {
        $json = $this->createMock(JsonHelper::class);
        $json->method('jsonEncode')->willReturnCallback(static fn ($data) => json_encode($data));
        $rule = $this->getMockBuilder(Rule::class)->disableOriginalConstructor()
            ->onlyMethods(['load'])->getMock();
        $rule->method('load')->willReturnSelf();
        $rules = $this->createMock(RuleFactory::class);
        $rules->method('create')->willReturn($rule);
        $map = $this->createMock(Map::class);
        $map->method('mapPromotionId')->willReturnCallback(static fn ($counter) => sprintf('PROMO_%d_1', $counter));
        $collection = $this->createMock(Collection::class);
        $collection->method('updatePromotionsData')->willReturnCallback(
            static function (Feed $feed, array $data): Feed {
                $feed->getConfig()->setData('promotions_provider_widget', $data);
                return $feed;
            }
        );
        (new Generator($json, $this->provider(), $map, $collection, $rules, new File()))->execute($this->event());
    }

    private function publish(): void
    {
        (new Publisher($this->provider()))->execute($this->event());
    }

    private function upload(int $destination, bool $productsUploaded = true): void
    {
        $upload = $this->getMockBuilder(Upload::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $upload->setIdFieldName('id');
        $upload->setData(['id' => $destination, 'gzip' => 0]);
        $uploader = $this->createMock(UploaderInterface::class);
        $uploader->method('upload')->willReturnCallback(function (string $file) use ($destination): bool {
            $this->received[$destination][] = (string)file_get_contents($file);
            return $this->uploadSucceeds;
        });
        (new Uploader($this->provider(), $this->createMock(GzipCompressor::class)))->execute(
            $this->event(['upload' => $upload, 'uploader' => $uploader, 'result' => $productsUploaded])
        );
    }

    /** @param array<string, mixed> $data */
    private function event(array $data = []): Observer
    {
        $generator = $this->createMock(FeedGenerator::class);
        $generator->method('isTestMode')->willReturn(false);
        $generator->method('getLogger')->willReturn($this->createMock(Logger::class));
        return new Observer(['event' => new Event(['generator' => $generator, 'feed' => $this->feed] + $data)]);
    }

    /** @return Provider */
    private function provider(): Provider
    {
        $paths = $this->createMock(OutputPath::class);
        $paths->method('getPromotionFile')->willReturn($this->file);
        return $this->getMockBuilder(Provider::class)->setConstructorArgs([
            $this->createMock(JsonHelper::class),
            $this->createMock(StoreManagerInterface::class),
            $this->createMock(ItemFactory::class),
            $this->createMock(DirectoryList::class),
            $this->createMock(ObjectManagerInterface::class),
            $this->createMock(Map::class),
            $this->createMock(Collection::class),
            $paths,
            new File(),
        ])->onlyMethods(['validateGooglePromotions', 'clearPromotionCache'])->getMock();
    }
}
