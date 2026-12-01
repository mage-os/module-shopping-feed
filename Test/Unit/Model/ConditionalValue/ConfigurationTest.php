<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\ConditionalValue;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

/** Attribute codes in saved Conditional Value rules. */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ConfigurationTest extends TestCase
{
    /**
     * A rule saved with "SKU" must read the product's "sku" data, not an empty "SKU" key.
     *
     * Magento's EAV config must only ever be asked for the stored spelling: loading "SKU" makes the shared
     * config report "SKU" as the code of that attribute for every later column and feed in the process.
     */
    public function testAttributeCodeIsResolvedToItsStoredSpellingBeforeLoading(): void
    {
        $attribute = $this->getMockBuilder(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class)
            ->disableOriginalConstructor()->onlyMethods(['getId'])->getMock();
        $attribute->method('getId')->willReturn(74);
        $requested = [];
        $eavConfig = $this->createMock(\Magento\Eav\Model\Config::class);
        $eavConfig->method('getAttribute')->willReturnCallback(
            static function ($entity, $code) use (&$requested, $attribute) {
                $requested[] = $code;
                return $attribute;
            }
        );
        $eavConfig->method('getEntityAttributeCodes')->willReturn(['name', 'sku', 'colorCode']);
        $configuration = new \MageOS\ShoppingFeed\Model\ConditionalValue\Configuration(
            $eavConfig,
            $this->createMock(\MageOS\ShoppingFeed\Model\ConditionalValue\ConditionFactory::class)
        );
        $validate = new \ReflectionMethod($configuration, 'validateOutput');

        $output = $validate->invoke($configuration, ['type' => 'attribute', 'attribute' => 'SKU']);

        self::assertSame('sku', $output['attribute']);
        $mixedCase = $validate->invoke($configuration, ['type' => 'attribute', 'attribute' => 'colorCode']);
        self::assertSame('colorCode', $mixedCase['attribute'], 'a mixed-case custom code keeps its spelling');
        $wrongCase = $validate->invoke($configuration, ['type' => 'attribute', 'attribute' => 'COLORCODE']);
        self::assertSame('colorCode', $wrongCase['attribute']);
        self::assertSame(['sku', 'colorCode', 'colorCode'], $requested, 'only stored spellings are loaded');

        try {
            $validate->invoke($configuration, ['type' => 'attribute', 'attribute' => 'Missing']);
            self::fail('An unknown attribute was accepted.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('Unknown product attribute: Missing', $exception->getMessage());
        }
        self::assertCount(3, $requested, 'an unknown code is rejected without loading it');
    }
}
