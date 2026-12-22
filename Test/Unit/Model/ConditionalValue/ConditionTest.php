<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\ConditionalValue;

use MageOS\ShoppingFeed\Model\ConditionalValue\Condition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Boolean attributes that have no source model, such as the bundle Dynamic Price flag. */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ConditionTest extends TestCase
{
    /**
     * Bundle "Dynamic Price/SKU/Weight" are boolean attributes without a source model. They store 0 for
     * dynamic and 1 for fixed, so "Yes" must select 0.
     *
     * @param string $code
     * @param list<string> $expected option values for Yes then No
     * @dataProvider booleanAttributesWithoutSource
     */
    #[DataProvider('booleanAttributesWithoutSource')]
    public function testBooleanAttributeWithoutSourceOffersYesNo(string $code, array $expected): void
    {
        $condition = $this->booleanCondition($code);

        $options = $condition->getValueSelectOptions();

        self::assertSame($expected, array_column($options, 'value'));
        self::assertSame(['Yes', 'No'], array_map('strval', array_column($options, 'label')));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function booleanAttributesWithoutSource(): array
    {
        return [
            'dynamic price' => ['price_type', ['0', '1']],
            'dynamic sku' => ['sku_type', ['0', '1']],
            'dynamic weight' => ['weight_type', ['0', '1']],
            'ordinary boolean' => ['is_featured', ['1', '0']],
        ];
    }

    /**
     * "Dynamic Price is Yes" matches a dynamic bundle (stored 0), not a fixed-price one (stored 1).
     */
    public function testDynamicPriceYesMatchesADynamicBundle(): void
    {
        $condition = $this->booleanCondition('price_type');
        $condition->loadOperatorOptions();
        $condition->setOperator('==');
        $condition->setValue(array_column($condition->getValueSelectOptions(), 'value')[0]);
        $product = $this->getMockBuilder(\Magento\Catalog\Model\Product::class)
            ->disableOriginalConstructor()->onlyMethods([])->getMock();

        $product->setData('price_type', \Magento\Bundle\Model\Product\Price::PRICE_TYPE_DYNAMIC);
        self::assertTrue((clone $condition)->validate($product));
        $product->setData('price_type', \Magento\Bundle\Model\Product\Price::PRICE_TYPE_FIXED);
        self::assertFalse((clone $condition)->validate($product));
    }

    /**
     * Condition on a boolean attribute that has no source model.
     *
     * @param string $code
     * @return Condition
     */
    private function booleanCondition(string $code): Condition
    {
        $attribute = $this->getMockBuilder(\Magento\Catalog\Model\ResourceModel\Eav\Attribute::class)
            ->disableOriginalConstructor()->onlyMethods(['usesSource'])->getMock();
        $attribute->method('usesSource')->willReturn(false);
        $attribute->setData(['attribute_code' => $code, 'frontend_input' => 'boolean']);
        $condition = $this->getMockBuilder(Condition::class)->disableOriginalConstructor()
            ->onlyMethods(['getAttributeObject'])->getMock();
        $condition->method('getAttributeObject')->willReturn($attribute);
        $condition->setAttribute($code);
        return $condition;
    }
}
