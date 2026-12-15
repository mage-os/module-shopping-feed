<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\FeedTypes\Config;

use MageOS\ShoppingFeed\Model\FeedTypes\Config\Converter;
use Magento\Framework\Json\DecoderInterface;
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
}
