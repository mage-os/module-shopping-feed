<?php

namespace MageOS\ShoppingFeed\Test\Unit\Model\Uploader;

use MageOS\ShoppingFeed\Model\Uploader\UploaderAbstract;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class UploaderAbstractTest extends TestCase
{
    public function testReplacesFeedUploadWhenCachedUploaderIsReused(): void
    {
        $first = $this->createMock('MageOS\ShoppingFeed\Model\Feed\Upload');
        $second = $this->createMock('MageOS\ShoppingFeed\Model\Feed\Upload');
        $uploader = new class ($first) extends UploaderAbstract {
            public function getConnectionConfiguration($config)
            {
                return $config;
            }

            public function getFeedUpload()
            {
                return $this->feedUpload;
            }
        };

        $this->assertSame($uploader, $uploader->setFeedUpload($second));
        $this->assertSame($second, $uploader->getFeedUpload());
    }
    public function testFailedDirectoryChangePreventsUploadAndValidation(): void
    {
        foreach (['upload', 'checkConnection'] as $operation) {
            $config = $this->createMock(\MageOS\ShoppingFeed\Model\Feed\Upload::class);
            $config->method('getData')->willReturn([
                'host' => 'example.invalid',
                'port' => 22,
                'username' => 'test',
                'password' => 'dummy',
                'path' => '/missing',
            ]);
            $connection = $this->createMock(\Magento\Framework\Filesystem\Io\Sftp::class);
            $connection->method('open')->willReturn(true);
            $connection->method('cd')->with('/missing')->willReturn(false);
            $connection->expects($this->once())->method('close');
            $connection->expects($this->never())->method('write');
            $subject = new \MageOS\ShoppingFeed\Model\Uploader\Mode\Sftp($config, $connection);
            try {
                $operation === 'upload' ? $subject->upload('/tmp/feed.txt') : $subject->checkConnection();
                $this->fail('A failed directory change must reject ' . $operation);
            } catch (\Magento\Framework\Exception\LocalizedException $exception) {
                $this->assertStringContainsString('/missing', $exception->getMessage());
            }
        }
    }

    public function testSuccessfulDirectoryChangeAllowsUpload(): void
    {
        $config = $this->createMock(\MageOS\ShoppingFeed\Model\Feed\Upload::class);
        $config->expects(self::once())->method('getDecryptedPassword')->willReturn('decrypted at transport');
        $config->method('getData')->willReturn([
            'host' => 'example.invalid',
            'port' => 22,
            'username' => 'test',
            'password' => 'ciphertext',
            'path' => '/feeds',
        ]);
        $connection = $this->createMock(\Magento\Framework\Filesystem\Io\Sftp::class);
        $connection->expects(self::once())->method('open')->with(self::callback(
            static fn($options) => $options['password'] === 'decrypted at transport'
        ))->willReturn(true);
        $connection->method('cd')->with('/feeds')->willReturn(true);
        $connection->expects($this->once())->method('write')->with('feed.txt', '/tmp/feed.txt')->willReturn(true);
        $connection->expects(self::once())->method('close');
        $subject = new \MageOS\ShoppingFeed\Model\Uploader\Mode\Sftp($config, $connection);
        $this->assertTrue($subject->upload('/tmp/feed.txt'));
    }

    /**
     * @dataProvider blankPaths
     * @param array<string, string|null> $path
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('blankPaths')]
    public function testBlankPathUsesTheLoginDirectory(string $mode, array $path): void
    {
        $config = $this->destination($path);
        if ($mode === 'ftp') {
            $connection = $this->createMock(\Magento\Framework\Filesystem\Io\Ftp::class);
            $subject = new \MageOS\ShoppingFeed\Model\Uploader\Mode\Ftp($config, $connection);
        } else {
            $connection = $this->createMock(\Magento\Framework\Filesystem\Io\Sftp::class);
            $subject = new \MageOS\ShoppingFeed\Model\Uploader\Mode\Sftp($config, $connection);
        }
        $connection->method('open')->willReturn(true);
        $connection->expects($this->never())->method('cd');
        $connection->expects($this->once())->method('write')->with('feed.txt', '/tmp/feed.txt')->willReturn(true);
        try {
            $this->assertTrue($subject->checkConnection());
            $this->assertTrue($subject->upload('/tmp/feed.txt'));
        } catch (\InvalidArgumentException | \Magento\Framework\Exception\LocalizedException $exception) {
            $this->fail('A blank path must not stop the upload: ' . $exception->getMessage());
        }
    }

    /** @return array<string, array{string, array<string, string|null>}> */
    public static function blankPaths(): array
    {
        return [
            'FTP, NULL from the database' => ['ftp', ['path' => null]],
            'FTP, empty string' => ['ftp', ['path' => '']],
            'FTP, no path' => ['ftp', []],
            'SFTP, NULL from the database' => ['sftp', ['path' => null]],
            'SFTP, empty string' => ['sftp', ['path' => '']],
            'SFTP, no path' => ['sftp', []],
        ];
    }

    /**
     * @dataProvider pathsThatLookEmpty
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('pathsThatLookEmpty')]
    public function testPathThatOnlyLooksEmptyIsStillOpened(string $path): void
    {
        $connection = $this->createMock(\Magento\Framework\Filesystem\Io\Ftp::class);
        $connection->method('open')->willReturn(true);
        $connection->expects($this->once())->method('cd')->with(self::identicalTo($path))->willReturn(true);
        $connection->expects($this->once())->method('write')->with('feed.txt', '/tmp/feed.txt')->willReturn(true);
        $subject = new \MageOS\ShoppingFeed\Model\Uploader\Mode\Ftp($this->destination(['path' => $path]), $connection);
        $this->assertTrue($subject->upload('/tmp/feed.txt'));
    }

    /** @return array<string, array{string}> */
    public static function pathsThatLookEmpty(): array
    {
        return ['directory named 0' => ['0'], 'a space' => [' ']];
    }

    /**
     * @dataProvider requiredFields
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('requiredFields')]
    public function testMissingCredentialsAreStillRejected(string $field): void
    {
        $connection = $this->createMock(\Magento\Framework\Filesystem\Io\Ftp::class);
        $connection->expects($this->never())->method('open');
        $connection->expects($this->never())->method('write');
        $subject = new \MageOS\ShoppingFeed\Model\Uploader\Mode\Ftp(
            $this->destination([$field => null, 'path' => '/feeds']),
            $connection
        );
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^Required config elements: host, username, password$/');
        $subject->upload('/tmp/feed.txt');
    }

    /** @return array<string, array{string}> */
    public static function requiredFields(): array
    {
        return ['host' => ['host'], 'username' => ['username'], 'password' => ['password']];
    }

    /**
     * @param array<string, string|null> $data
     * @return \MageOS\ShoppingFeed\Model\Feed\Upload&\PHPUnit\Framework\MockObject\MockObject
     */
    private function destination(array $data)
    {
        $config = $this->createMock(\MageOS\ShoppingFeed\Model\Feed\Upload::class);
        $config->method('getDecryptedPassword')->willReturn('decrypted');
        $config->method('getData')->willReturn($data + [
            'host' => 'example.invalid', 'port' => 21, 'username' => 'test', 'password' => 'ciphertext',
        ]);
        return $config;
    }
}
