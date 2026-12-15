<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use Magento\Framework\Exception\LocalizedException;
use MageOS\ShoppingFeed\Model\Exception as FeedException;
use MageOS\ShoppingFeed\Model\Product\Markup;
use PHPUnit\Framework\TestCase;

class MarkupTest extends TestCase
{
    public function testLongTagKeepsSurroundingText(): void
    {
        $html = '<p>Before</p><img src="data:image/png;base64,' . str_repeat('A', 2000000) . '"><p>After</p>';

        self::assertSame('Before After', trim((string)preg_replace('/\s+/', ' ', (new Markup())->remove($html))));
    }

    public function testPcreFailureStopsInsteadOfEmptyingTheValue(): void
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '100');
        try {
            (new Markup())->remove('<p>Text</p><style>' . str_repeat('a', 10000) . '</style>');
            self::fail('Expected the PCRE failure to be reported.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('Could not remove markup', $exception->getMessage());
            // Cron\Process treats the module's own exception class as a planned batch pause.
            self::assertNotInstanceOf(FeedException::class, $exception);
        } finally {
            ini_set('pcre.jit', (string)$jit);
            ini_set('pcre.backtrack_limit', (string)$limit);
        }
    }
}
