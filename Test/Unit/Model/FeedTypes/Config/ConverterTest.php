<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\FeedTypes\Config;

use MageOS\ShoppingFeed\Model\FeedTypes\Config\Converter;
use Magento\Framework\Json\DecoderInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ConverterTest extends TestCase
{
    public function testDefaultFeedConfigWithoutProductColumns(): void
    {
        $document = new \DOMDocument();
        $document->loadXML(<<<XML
            <config>
                <feed name="custom">
                    <directives><directive name="directive_id"/></directives>
                    <default_feed_config>
                        <options><mode>1</mode><vary_categories>0</vary_categories></options>
                    </default_feed_config>
                </feed>
            </config>
            XML);
        self::assertTrue($document->schemaValidate(dirname(__DIR__, 5) . '/etc/mageos_shopping_feed.xsd'));
        $converter = new Converter($this->createStub(DecoderInterface::class));

        self::assertSame(
            ['options' => ['mode' => '1', 'vary_categories' => '0']],
            $converter->convert($document)['feed']['custom']['default_feed_config']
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
}
