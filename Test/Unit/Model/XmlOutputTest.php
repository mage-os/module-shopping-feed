<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model;

use MageOS\ShoppingFeed\Model\Output\Xml;
use PHPUnit\Framework\TestCase;

class XmlOutputTest extends TestCase
{
    public function testRoundTripEscapingRepeatedTagsAndOptionalValues(): void
    {
        $writer = new Xml('<products>', 'product', '</products>', ['empty'], ['description']);
        $value = 'café 東京 & < > " ]]> tail';
        $xml = $writer->header() . $writer->row([
            'id' => '0', 'description' => $value, 'url' => ['a&b', 'c<d'], 'empty' => '', 'required' => ''
        ]) . $writer->footer();
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml));
        self::assertSame($value, $document->getElementsByTagName('description')->item(0)?->textContent);
        self::assertSame('0', $document->getElementsByTagName('id')->item(0)?->textContent);
        self::assertSame(2, $document->getElementsByTagName('url')->length);
        self::assertSame(0, $document->getElementsByTagName('empty')->length);
        self::assertSame(1, $document->getElementsByTagName('required')->length);
        self::assertStringContainsString('<![CDATA[', $xml);
    }

    public function testNamespacesAndEmptyDocument(): void
    {
        $writer = new Xml('<rss xmlns:g="urn:google"><channel>', 'item', '</channel></rss>');
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($writer->header() . $writer->footer()));
        self::assertTrue($document->loadXML($writer->header() . $writer->row(['g:id' => '1']) . $writer->footer()));
        self::assertSame('1', $document->getElementsByTagNameNS('urn:google', 'id')->item(0)?->textContent);
    }

    /**
     * @dataProvider unsupportedWrappers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsupportedWrappers')]
    public function testRejectsUnsupportedWrappersBeforeWritingRows(string $header, string $footer): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        new Xml($header, 'item', $footer);
    }

    /** @return array<string,array{string,string}> */
    public static function unsupportedWrappers(): array
    {
        return [
            'prolog instruction' => ['<?inventory preview?><catalog>', '</catalog>'],
            'nested instruction' => ['<catalog><?inventory preview?>', '</catalog>'],
            'trailing instruction' => ['<catalog>', '</catalog><?inventory preview?>'],
            'default namespace' => ['<catalog xmlns="http://www.w3.org/1999/xhtml">', '</catalog>'],
            'unused prefix' => ['<catalog xmlns:m="http://www.w3.org/2000/svg">', '</catalog>'],
            'rebound prefix' => [
                '<catalog xmlns:m="urn:merchant"><group xmlns:m="https://example.org/custom">',
                '</group></catalog>'
            ],
            'nested declaration in footer' => ['<catalog>', '<meta xmlns="https://example.org/custom"/></catalog>'],
            'null byte' => ['<catalog>', "</catalog>\0"],
        ];
    }

    public function testRegisteredNamespaceAndLiteralInstructionTextArePreserved(): void
    {
        $writer = new Xml(
            '<?xml version="1.0"?><catalog xmlns:m="https://example.org/catalog" version="1">',
            'm:item',
            '</catalog>',
            [],
            ['notes'],
            ['merchant' => 'https://example.org/catalog']
        );
        $writer->validateColumns(['m:id', 'notes']);
        $row = $writer->row(['m:id' => '1', 'notes' => '<?inventory preview?>']);
        self::assertStringContainsString('<m:id>1</m:id>', $row);
        self::assertStringContainsString('<![CDATA[<?inventory preview?>]]>', $row);
    }

    public function testUnicodeElementNames(): void
    {
        $writer = new Xml('<éléments>', 'élément', '</éléments>');
        self::assertStringContainsString('<größe>0</größe>', $writer->row(['größe' => 0]));
    }

    public function testInvalidTextIsDistinguishedFromInvalidConfiguration(): void
    {
        $writer = new Xml('<products>', 'product', '</products>');
        $this->expectException(\MageOS\ShoppingFeed\Model\Output\InvalidValueException::class);
        $writer->row(['description' => "bad\xC3\x28text"]);
    }

    /** @dataProvider illegalCharacters */
    #[\PHPUnit\Framework\Attributes\DataProvider('illegalCharacters')]
    public function testCharactersXmlCannotCarryAreRemovedAndTheRowIsKept(string $value, string $expected): void
    {
        $writer = new Xml('<products>', 'product', '</products>', [], ['notes']);
        $row = $writer->row(['description' => $value, 'notes' => $value]);

        self::assertStringContainsString('<description>' . $expected . '</description>', $row);
        self::assertStringContainsString('<notes><![CDATA[' . $expected . ']]></notes>', $row);
        self::assertTrue((new \DOMDocument())->loadXML($writer->header() . $row . $writer->footer()));
    }

    /** @return array<string,array{string,string}> */
    public static function illegalCharacters(): array
    {
        return [
            'vertical tab' => ["bad\x0Btext", 'badtext'],
            'null and escape' => ["a\x00b\x1Bc", 'abc'],
            'noncharacters' => ["a\u{FFFE}b\u{FFFF}c", 'abc'],
            'tab, newline and return stay' => ["a\tb\nc\rd", "a\tb\nc\rd"],
            'other scripts and emoji stay' => ["gr\u{F6}\u{DF}e \u{1F600}", "gr\u{F6}\u{DF}e \u{1F600}"],
        ];
    }

    public function testAnOptionalColumnLeftEmptyByTheCleanupIsOmitted(): void
    {
        $writer = new Xml('<products>', 'product', '</products>', ['mpn']);

        self::assertSame("<product><id>1</id></product>\n", $writer->row(['id' => '1', 'mpn' => "\x0B"]));
    }

    /** @dataProvider invalidColumns */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidColumns')]
    public function testValidateColumnsRejectsInvalidOrUndeclaredNames(string $name): void
    {
        $writer = new Xml('<products>', 'product', '</products>', ['*']);
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $writer->validateColumns([$name]);
    }

    /** @return list<array{string}> */
    public static function invalidColumns(): array
    {
        return [['Product Name'], ['price (USD)'], ['g:custom'], ['a:b:c'], ['<injection>']];
    }

    public function testRejectsDtdBeforeParsing(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        new Xml('<!DOCTYPE root SYSTEM "file:///etc/passwd"><root>', 'item', '</root>');
    }

    public function testRejectsMismatchedWrappers(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        new Xml('<products>', 'product', '</wrong>');
    }

    public function testRejectsWrappersThatHideItemsInComments(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        new Xml('<products><!--', 'product', '--></products>');
    }

    public function testRejectsUndeclaredNamespace(): void
    {
        $writer = new Xml('<products>', 'product', '</products>');
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $writer->row(['g:id' => '1']);
    }

    public function testRejectsTextThatIsNotUtf8(): void
    {
        $writer = new Xml('<products>', 'product', '</products>');
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $writer->row(['id' => "bad\xFFvalue"]);
    }
}
