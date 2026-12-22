<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\FeedTypes\Config;

use Magento\Framework\Json\DecoderInterface;
use MageOS\ShoppingFeed\Model\FeedTypes\Config\Converter;
use PHPUnit\Framework\Attributes\DataProvider;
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
     * The XSD allows a feed type with default_feed_config and no default_product_columns.
     */
    public function testSchemaValidFeedTypeWithoutProductColumns(): void
    {
        $xml = <<<XML
            <config>
                <feed name="custom">
                    <directives><directive name="directive_id"/></directives>
                    <default_feed_config>
                        <options><mode>1</mode><vary_categories>0</vary_categories></options>
                    </default_feed_config>
                </feed>
            </config>
            XML;
        $document = new \DOMDocument();
        $document->loadXML($xml);
        self::assertTrue($document->schemaValidate(dirname(__DIR__, 5) . '/etc/mageos_shopping_feed.xsd'));

        self::assertSame(
            ['options' => ['mode' => '1', 'vary_categories' => '0']],
            $this->convert($xml)['feed']['custom']['default_feed_config']
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function booleanAttributes(): array
    {
        return [
            'true' => [' allow_output_limit="true"', true],
            'one' => [' allow_output_limit="1"', true],
            'padded true' => [' allow_output_limit=" true "', true],
            'false' => [' allow_output_limit="false"', false],
            'zero' => [' allow_output_limit="0"', false],
            'missing' => ['', false],
        ];
    }

    /** @dataProvider booleanAttributes */
    #[DataProvider('booleanAttributes')]
    public function testBooleanAttributesAreBooleans(string $attribute, bool $expected): void
    {
        $filter = str_replace('allow_output_limit', 'filter', $attribute);
        $document = new \DOMDocument();
        $document->loadXML(<<<XML
            <config>
                <feed name="custom">
                    <directives>
                        <directive name="directive_repro"{$attribute}>
                            <mappers{$filter}><mapper type="Mapper"/></mappers>
                        </directive>
                    </directives>
                </feed>
            </config>
            XML);
        $directive = (new Converter($this->createStub(DecoderInterface::class)))
            ->convert($document)['feed']['custom']['directives']['directive_repro'];

        self::assertSame($expected, $directive['allow_output_limit']);
        self::assertSame($expected, $directive['mappers']['default']['filter']);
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
