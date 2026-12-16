<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model;

use MageOS\ShoppingFeed\Model\Feed;
use Magento\Framework\DataObject;
use PHPUnit\Framework\TestCase;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class XmlConfigurationTest extends TestCase
{
    /**
     * @param array<string,mixed> $settings
     * @dataProvider settings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('settings')]
    public function testSaveValidation(string $type, array $settings, bool $valid): void
    {
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        Output\WriterFactories::inject($feed);
        $feed->setData(['type' => $type, 'config' => new DataObject($settings + [
            'output_params_format' => 'xml', 'columns_product_columns' => [['column' => 'größe']]
        ])]);
        (new \ReflectionProperty($feed, 'outputPath'))->setValue(
            $feed,
            $this->createMock(\MageOS\ShoppingFeed\Model\Feed\OutputPath::class)
        );
        if (!$valid) {
            $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        }
        self::assertSame($feed, (new \ReflectionMethod($feed, 'validate'))->invoke($feed));
    }

    /** @return array<array{string,array<string,mixed>,bool}> */
    public static function settings(): array
    {
        return [
            ['generic', [], true],
            ['generic', ['output_params_xml_header' => "<catalog\n version=\"1\">",
                'output_params_xml_footer' => '</catalog>', 'output_params_xml_item' => 'élément'], true],
            ['generic', ['columns_product_columns' => [['column' => 'Product Name']]], false],
            ['generic', ['columns_product_columns' => [['column' => 'g:id']],
                'output_params_xml_optional_columns' => '*'], false],
            ['generic', ['output_params_xml_header' => ' <?xml version="1.0"?><products>'], false],
            ['generic', ['output_params_xml_footer' => '</wrong>'], false],
            ['generic', ['output_params_xml_footer' => '</products><?inventory preview?>'], false],
            ['generic', ['output_params_xml_header' => '<products xmlns:m="https://example.org/unregistered">',
                'columns_product_columns' => [['column' => 'm:id']]], false],
            ['generic', ['output_params_xml_header' =>
                '<!DOCTYPE products SYSTEM "file:///etc/passwd"><products>'], false],
            ['openai_google_compatible', [], false],
            ['generic', ['output_params_format' => 'delimited',
                'columns_product_columns' => [['column' => 'Product Name']]], true],
        ];
    }

    /**
     * The writers come from their factories, so a preference or plugin on a writer applies.
     */
    public function testGenericWriterIsBuiltByTheInjectedFactory(): void
    {
        $writer = new \MageOS\ShoppingFeed\Model\Output\Xml('<catalog>', 'entry', '</catalog>');
        $factory = $this->createMock(\MageOS\ShoppingFeed\Model\Output\XmlFactory::class);
        $factory->expects(self::once())->method('create')->with([
            'header' => '<catalog>',
            'item' => 'entry',
            'footer' => '</catalog>',
            'optional' => ['mpn', 'gtin'],
            'cdata' => ['description'],
        ])->willReturn($writer);
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()->onlyMethods([])->getMock();
        $feed->setData(['type' => 'generic', 'config' => new DataObject([
            'output_params_xml_header' => '<catalog>',
            'output_params_xml_item' => 'entry',
            'output_params_xml_footer' => '</catalog>',
            'output_params_xml_optional_columns' => 'mpn, gtin',
            'output_params_xml_cdata_columns' => 'description',
        ])]);
        (new \ReflectionProperty(Feed::class, 'xmlFactory'))->setValue($feed, $factory);

        self::assertSame($writer, $feed->createXmlWriter());
    }

    public function testPresetWriterIsBuiltByTheInjectedFactory(): void
    {
        $preset = RssPresetTest::presets()['google_shopping']['default_feed_config']['output_params'];
        $writer = new \MageOS\ShoppingFeed\Model\Output\Rss($preset, 'Store', 'https://example.com/');
        $factory = $this->createMock(\MageOS\ShoppingFeed\Model\Output\RssFactory::class);
        $factory->expects(self::once())->method('create')
            ->with(['preset' => $preset, 'title' => 'Main feed', 'link' => 'https://example.com/'])
            ->willReturn($writer);
        $store = $this->createMock(\Magento\Store\Model\Store::class);
        $store->method('getBaseUrl')->willReturn('https://example.com/');
        $feed = $this->getMockBuilder(Feed::class)->disableOriginalConstructor()
            ->onlyMethods(['getXmlPreset', 'getStore'])->getMock();
        $feed->method('getXmlPreset')->willReturn($preset);
        $feed->method('getStore')->willReturn($store);
        $feed->setData(['type' => 'google_shopping', 'name' => 'Main feed']);
        (new \ReflectionProperty(Feed::class, 'rssFactory'))->setValue($feed, $factory);

        self::assertSame($writer, $feed->createXmlWriter());
    }
}
