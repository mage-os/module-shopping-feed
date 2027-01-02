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
use PHPUnit\Framework\Attributes\DataProvider;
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
    private $directory = '';

    /** @var string */
    private $file = '';

    /** @var Feed */
    private $feed;

    /** @var array<int, string[]> contents each destination received */
    private $received = [];

    /** @var string coupon code of the cart price rule */
    private $coupon = 'SALE10';

    /** @var string[] warnings in the feed log */
    private $warnings = [];

    /** @var bool */
    private $uploadSucceeds = true;

    /** @var string */
    private $productFile = '/other/products.txt';

    protected function setUp(): void
    {
        $this->directory = (string)tempnam(sys_get_temp_dir(), 'shopping-feed-promotions-');
        unlink($this->directory);
        mkdir($this->directory);
        $this->file = $this->directory . '/discounts.txt';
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
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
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
        self::assertSame([$this->file], glob($this->directory . '/*'));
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
        unlink($this->directory . '/promotions.7.tmp');
        $this->start();
        $this->publish();
        self::assertStringContainsString('PROMO_2_1', $this->published());
        self::assertSame(1, $this->feed->getData('messages')['promotion_added']);
    }

    /**
     * A worker that is killed right after writing the staged file has not recorded it in the feed.
     */
    public function testAStagedFileThatWasNotRecordedIsBuiltAgain(): void
    {
        $this->start();
        file_put_contents($this->directory . '/promotions.7.tmp', "promotion_id\nPROMO_9_1\n");
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringContainsString('PROMO_1_1', $this->published());
        self::assertSame([$this->published()], $this->received[1]);
    }

    /**
     * A worker that is killed right after recording the staged file has not saved the hash of the promotions.
     */
    public function testAStagedFileOfOtherPromotionsIsNotPublishedForTheSavedHash(): void
    {
        $this->start();
        $this->publish();
        $saved = $this->feed->getConfig('promotions_provider_widget');
        $this->promotion(2);
        $this->start();
        $this->feed->getConfig()->setData('promotions_provider_widget', $saved);
        $this->start();
        $this->publish();
        self::assertStringContainsString('PROMO_1_1', $this->published());
    }

    public function testPreviewsAndDisabledPromotionsWriteNothing(): void
    {
        $this->start(true);
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([], $this->feed->getData('messages'));

        $this->start();
        $this->feed->getConfig()->setData('promotions_enabled', 0);
        $this->publish();
        self::assertFileDoesNotExist($this->file);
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
        self::assertCount(2, $this->received[1], 'Every newly published file is sent.');
    }

    public function testAFeedFromAnEarlierVersionSendsItsFileOnce(): void
    {
        $this->start();
        $this->publish();
        // Earlier versions saved the hash and the file, but not what was delivered.
        $this->feed->setData('messages', []);
        foreach ([1, 2] as $run) {
            $this->start();
            $this->publish();
            $this->upload(1);
        }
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

    public function testOnlyTheDestinationThatChangedGetsTheFileAgain(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);
        $this->upload(2);
        $target = [];
        $changes = [
            'mode' => 'sftp', 'host' => 'b', 'port' => '2121', 'username' => 'b', 'path' => '/b', 'gzip' => 1,
        ];
        foreach ($changes as $field => $value) {
            $sent = count($this->received[2]);
            // Earlier changes stay, so only this one is new.
            $target[$field] = $value;
            $this->start();
            $this->publish();
            $this->upload(1);
            $this->upload(2, true, $target);
            $this->upload(2, true, $target);
            self::assertCount(1, $this->received[1]);
            self::assertCount($sent + 1, $this->received[2], $field);
        }
    }

    public function testNewCredentialsDoNotSendTheFileAgainAndAreNotStored(): void
    {
        $this->start();
        $this->publish();
        $target = ['host' => 'ftp.example.test', 'username' => 'merchant-name', 'path' => 'secret-folder'];
        $this->upload(1, true, $target + ['password' => 'first-password']);
        $this->upload(1, true, $target + ['password' => 'other-password', 'host_key_fingerprint' => 'SHA256-key']);
        self::assertCount(1, $this->received[1]);
        $stored = (string)json_encode($this->feed->getData('messages'));
        self::assertStringContainsString('promotion_uploaded', $stored);
        foreach (['ftp.example.test', 'merchant-name', 'secret-folder', '-password', 'SHA256-key'] as $value) {
            self::assertStringNotContainsString($value, $stored);
        }
    }

    /**
     * 1.3.0 left a file without promotions, or the file of another feed with the same name, next to a matching hash.
     *
     * @dataProvider earlierFiles
     */
    #[DataProvider('earlierFiles')]
    public function testAFileFromAnEarlierVersionIsNeverSentAsItIs(string $contents): void
    {
        $this->start();
        $this->publish();
        $this->feed->setData('messages', ['promotion_file' => $this->file, 'promotion_added' => 0]);
        file_put_contents($this->file, $contents);
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringContainsString('PROMO_1_1', $this->published());
        self::assertSame([$this->published()], $this->received[1]);
    }

    /** @return array<string, array{string}> */
    public static function earlierFiles(): array
    {
        return ['only the header' => ["promotion_id\n"], 'another feed' => ["promotion_id\nPROMO_7_2\n"]];
    }

    public function testTheFileOfAnotherFeedWithTheSameNameIsNeverSent(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);
        file_put_contents($this->file, "promotion_id\nPROMO_7_2\n");

        $this->start();
        $this->publish();
        $this->upload(1, true, ['port' => '2121']);
        self::assertCount(2, $this->received[1]);
        self::assertStringContainsString('PROMO_1_1', $this->received[1][1]);
        self::assertStringNotContainsString('PROMO_7_2', $this->received[1][1]);
    }

    public function testThePromotionsNeverReplaceAProductFileOfTheSameName(): void
    {
        $this->productFile = $this->file;
        file_put_contents($this->file, 'products');
        foreach ([1, 2] as $run) {
            $this->start();
            // The second run has nothing to stage.
            self::assertCount($run === 1 ? 2 : 1, glob($this->directory . '/*') ?: []);
            $this->publish();
            $this->upload(1);
            self::assertSame('products', $this->published());
            self::assertSame([$this->file], glob($this->directory . '/*'));
        }
        self::assertSame([], $this->received);
        self::assertNull($this->feed->getData('messages')['promotion_file']);
    }

    /**
     * The products went to the destination under the name of the promotions, so its copy of the promotions is gone.
     */
    public function testPromotionsAreSentAgainAfterTheProductsHadTheirName(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);
        $promotions = $this->published();

        $this->productFile = $this->file;
        $this->start();
        $this->publish();
        $this->upload(1);

        $this->productFile = '/other/products.txt';
        // Another feed with the same promotions and file name wrote the same contents in the meantime.
        file_put_contents($this->file, $promotions);
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertSame([$promotions, $promotions], $this->received[1]);
    }

    public function testAFileWithoutPromotionsIsPublishedButNotSent(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);

        $this->promotion(1, []);
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringNotContainsString('PROMO_', $this->published());
        self::assertCount(1, $this->received[1]);

        $this->promotion(1);
        $this->start();
        $this->publish();
        $this->upload(1);
        self::assertStringContainsString('PROMO_1_1', $this->published());
        self::assertCount(2, $this->received[1]);
        self::assertStringContainsString('PROMO_1_1', $this->received[1][1]);
    }

    public function testAChangedCartPriceRuleIsPublishedAndSent(): void
    {
        $this->generate();
        self::assertStringContainsString("\tSALE10\t", $this->published());

        $this->coupon = 'SALE20';
        $this->generate();
        self::assertStringContainsString("\tSALE20\t", $this->published());
        self::assertSame($this->published(), $this->received[1][1] ?? null);

        $this->generate();
        self::assertCount(2, $this->received[1], 'An unchanged rule is not sent again.');
    }

    /**
     * Google ignores changes to a promotion it has approved, unless the promotion has a new ID.
     */
    public function testAPromotionThatDiffersFromItsFirstVersionIsReportedUntilItHasANewId(): void
    {
        $this->generate();
        self::assertSame([], $this->changed());

        $this->coupon = 'SALE20';
        $this->generate();
        self::assertSame(['PROMO_1_1'], $this->changed());
        self::assertStringContainsString('with the same ID: PROMO_1_1.', implode("\n", $this->warnings));

        $this->coupon = 'SALE10';
        $this->generate();
        self::assertSame([], $this->changed(), 'The rule has its first values again.');

        // The same rule is left out for a while and comes back with another code.
        $this->promotion(1, []);
        $this->generate();
        $this->coupon = 'SALE30';
        $this->promotion(1);
        $this->generate();
        self::assertSame(['PROMO_1_1'], $this->changed());

        $this->warnings = [];
        $this->promotion(2);
        $this->generate();
        self::assertSame([], $this->changed());
        self::assertSame([], $this->warnings);

        $this->coupon = 'SALE40';
        $this->generate();
        self::assertSame(['PROMO_2_1'], $this->changed());
    }

    public function testARuleThatChangedBeforeTheUpgradeIsReportedByTheFirstRun(): void
    {
        $this->generate();
        // 1.3.0 kept the old code in its file and recorded nothing about it.
        $this->feed->setData('messages', ['promotion_file' => $this->file, 'promotion_added' => 1]);
        $this->coupon = 'SALE20';
        $this->generate();
        self::assertSame(['PROMO_1_1'], $this->changed());
    }

    /**
     * Save promotions as the feed form does, which keeps the stored hash.
     *
     * @param array<int, mixed>|null $promotions
     */
    private function promotion(int $counter, ?array $promotions = null): void
    {
        $widget = (array)$this->feed->getConfig('promotions_provider_widget', []);
        $widget['counter'] = $counter;
        $widget['promotion'] = $promotions ?? [1 => ['include' => 1, 'title' => 'Sale']];
        $this->feed->getConfig()->setData('promotions_provider_widget', $widget);
    }

    private function published(): string
    {
        return (string)file_get_contents($this->file);
    }

    /** @return string[] */
    private function changed(): array
    {
        return $this->provider()->setFeed($this->feed)->getChangedPromotions();
    }

    private function generate(): void
    {
        $this->start();
        $this->publish();
        $this->upload(1);
    }

    private function start(bool $preview = false): void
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
        $map->method('mapGenericRedemptionCode')->willReturn($this->coupon);
        $collection = $this->createMock(Collection::class);
        $collection->method('updatePromotionsData')->willReturnCallback(
            static function (Feed $feed, array $data): Feed {
                $feed->getConfig()->setData('promotions_provider_widget', $data);
                return $feed;
            }
        );
        (new Generator($json, $this->provider(), $map, $collection, $rules, new File()))
            ->execute($this->event([], $preview));
    }

    private function publish(): void
    {
        (new Publisher($this->provider()))->execute($this->event());
    }

    /** @param array<string, int|string> $data */
    private function upload(int $destination, bool $productsUploaded = true, array $data = []): void
    {
        $upload = $this->getMockBuilder(Upload::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $upload->setIdFieldName('id');
        $upload->setData($data + ['id' => $destination, 'gzip' => 0]);
        $uploader = $this->createMock(UploaderInterface::class);
        $uploader->method('upload')->willReturnCallback(function (string $file) use ($destination): bool {
            $this->received[$destination][] = (string)file_get_contents($file);
            return $this->uploadSucceeds;
        });
        $gzip = $this->createMock(GzipCompressor::class);
        $gzip->method('compress')->willReturnArgument(0);
        (new Uploader($this->provider(), $gzip))->execute(
            $this->event(['upload' => $upload, 'uploader' => $uploader, 'result' => $productsUploaded])
        );
    }

    /** @param array<string, mixed> $data */
    private function event(array $data = [], bool $preview = false): Observer
    {
        $generator = $this->createMock(FeedGenerator::class);
        $generator->method('isTestMode')->willReturn($preview);
        $logger = $this->createMock(Logger::class);
        $logger->method('warning')->willReturnCallback(function ($message): void {
            $this->warnings[] = (string)$message;
        });
        $generator->method('getLogger')->willReturn($logger);
        return new Observer(['event' => new Event(['generator' => $generator, 'feed' => $this->feed] + $data)]);
    }

    /** @return Provider */
    private function provider(): Provider
    {
        $paths = $this->createMock(OutputPath::class);
        $paths->method('getPromotionFile')->willReturn($this->file);
        $paths->method('getFeedFile')->willReturn($this->productFile);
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
        ])->onlyMethods(['validateGooglePromotions'])->getMock();
    }
}
