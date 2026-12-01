<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\View;

use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\ReadFactory;
use Magento\Framework\Filesystem\Directory\ReadInterface;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\View\Template\Html\Minifier;
use PHPUnit\Framework\TestCase;

class TemplateMinificationTest extends TestCase
{
    /**
     * With "Minify Html" enabled, Magento renders the minified copy of a template instead of its source.
     */
    public function testEveryTemplateIsValidPhpAfterMagentoMinifiesIt(): void
    {
        $moduleRoot = dirname(__DIR__, 3);
        $templates = $this->templates($moduleRoot . '/view');
        self::assertNotSame([], $templates);

        $failures = [];
        foreach ($templates as $template) {
            try {
                token_get_all($this->minify($template), TOKEN_PARSE);
            } catch (\ParseError $error) {
                $failures[] = substr($template, strlen($moduleRoot) + 1) . ': ' . $error->getMessage();
            }
        }

        self::assertSame([], $failures);
    }

    /**
     * Find the module's templates.
     *
     * @param string $directory
     * @return list<string>
     */
    private function templates(string $directory): array
    {
        $templates = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'phtml') {
                $templates[] = $file->getPathname();
            }
        }
        sort($templates);

        return $templates;
    }

    /**
     * Run Magento's own minifier on a template and return what it would write to var/view_preprocessed.
     *
     * @param string $template
     * @return string
     */
    private function minify(string $template): string
    {
        $minified = '';
        $target = $this->createStub(WriteInterface::class);
        $target->method('isExist')->willReturn(true);
        $target->method('writeFile')->willReturnCallback(
            static function (string $path, string $content) use (&$minified): int {
                $minified = $content;

                return strlen($content);
            }
        );
        $root = $this->createStub(ReadInterface::class);
        $root->method('getRelativePath')->willReturnArgument(0);
        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($target);
        $filesystem->method('getDirectoryRead')->willReturn($root);
        $source = $this->createStub(ReadInterface::class);
        $source->method('readFile')->willReturn((string) file_get_contents($template));
        $readFactory = $this->createStub(ReadFactory::class);
        $readFactory->method('create')->willReturn($source);

        (new Minifier($filesystem, $readFactory))->minify($template);

        return $minified;
    }
}
