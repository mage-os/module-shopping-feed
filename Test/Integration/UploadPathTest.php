<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Feed\Upload;
use MageOS\ShoppingFeed\Model\Uploader\Mode\Ftp;
use MageOS\ShoppingFeed\Model\Uploader\Mode\Sftp;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class UploadPathTest extends TestCase
{
    /**
     * Magento stores an empty string in a nullable column as NULL, so only a reload shows what the uploader gets.
     *
     * @dataProvider transports
     * @param class-string<\Magento\Framework\Filesystem\Io\IoInterface> $transport
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('transports')]
    public function testDestinationSavedWithABlankPathUploadsToTheLoginDirectory(
        string $mode,
        string $uploader,
        string $transport
    ): void {
        $om = Bootstrap::getObjectManager();
        $row = ['mode' => $mode, 'host' => 'example.invalid', 'port' => 21, 'username' => 'test',
            'password' => 'Synthetic fixture password', 'path' => '', 'gzip' => 0];
        $feed = $om->create(Feed::class)->setType('generic')->setStoreId(1)->setStatus(0)->setUseMicrodata(0)
            ->setName('Blank upload path')->setSchedules([])->setUploads([$row])->save();
        self::assertCount(1, $om->create(Feed::class)->load($feed->getId())->getUploads());
        $this->assertUploadsToTheLoginDirectory($feed, $uploader, $transport);

        // The administrator sets a path and clears it again.
        foreach (['/feeds', ''] as $path) {
            $feed = $om->create(Feed::class)->load($feed->getId());
            $saved = ['password' => Upload::OBSCURED_VALUE, 'path' => $path] + $feed->getUploads()[0];
            $feed->setUploads([$saved])->save();
            $loaded = $feed->getUploadCollection()->getFirstItem();
            self::assertSame($path, (string)$loaded->getData('path'));
        }
        $this->assertUploadsToTheLoginDirectory($feed, $uploader, $transport);
    }

    /** @return array<string, array{string, class-string, class-string<\Magento\Framework\Filesystem\Io\IoInterface>}> */
    public static function transports(): array
    {
        return [
            'FTP' => ['ftp', Ftp::class, \Magento\Framework\Filesystem\Io\Ftp::class],
            'SFTP' => ['sftp', Sftp::class, \Magento\Framework\Filesystem\Io\Sftp::class],
        ];
    }

    /**
     * @param class-string<\Magento\Framework\Filesystem\Io\IoInterface> $transport
     */
    private function assertUploadsToTheLoginDirectory(Feed $feed, string $uploader, string $transport): void
    {
        $om = Bootstrap::getObjectManager();
        $upload = $om->create(Feed::class)->load($feed->getId())->getUploadCollection()->getFirstItem();
        $connection = $this->createMock($transport);
        $connection->method('open')->willReturn(true);
        $connection->expects(self::never())->method('cd');
        $connection->expects(self::once())->method('write')->with('feed.txt', '/tmp/feed.txt')->willReturn(true);
        $subject = $om->create($uploader, ['feedUpload' => $upload, 'connection' => $connection]);
        try {
            self::assertTrue($subject->upload('/tmp/feed.txt'));
        } catch (\InvalidArgumentException $exception) {
            self::fail('A blank path must not stop the upload: ' . $exception->getMessage());
        }
    }
}
