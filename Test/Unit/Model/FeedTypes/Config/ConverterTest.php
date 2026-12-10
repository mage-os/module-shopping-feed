<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\FeedTypes\Config;

use Magento\Framework\Json\DecoderInterface;
use MageOS\ShoppingFeed\Model\FeedTypes\Config\Converter;
use PHPUnit\Framework\TestCase;

class ConverterTest extends TestCase
{
    /**
     * A feed type from another module may declare default_feed_config without default_product_columns.
     */
    public function testDefaultFeedConfigWithoutDefaultProductColumns(): void
    {
        $output = $this->convert(
            '<config><feed name="custom"><default_feed_config><general><format>csv</format></general>'
            . '</default_feed_config></feed></config>'
        );

        self::assertSame(['general' => ['format' => 'csv']], $output['feed']['custom']['default_feed_config']);
    }

    public function testDefaultProductColumnsTakePrecedenceOverDefaultFeedConfig(): void
    {
        $output = $this->convert(
            '<config><feed name="custom">'
            . '<default_product_columns><column attribute="sku"><column>id</column></column>'
            . '</default_product_columns>'
            . '<default_feed_config><columns><product_columns>[]</product_columns></columns>'
            . '<general><format>csv</format></general></default_feed_config>'
            . '</feed></config>'
        );

        $config = $output['feed']['custom']['default_feed_config'];
        self::assertSame(['format' => 'csv'], $config['general']);
        self::assertSame('sku', $config['columns']['product_columns']['id']['attribute']);
    }

    /**
     * @return array<string, mixed>
     */
    private function convert(string $xml): array
    {
        $decoder = $this->createStub(DecoderInterface::class);
        $decoder->method('decode')->willReturnCallback(
            static fn (string $value): mixed => json_decode($value, true)
        );
        $document = new \DOMDocument();
        $document->loadXML($xml);

        return (new Converter($decoder))->convert($document);
    }
}
