<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Ui\DataProvider\Feed\Form;

use MageOS\ShoppingFeed\Model\ConditionalValue\Condition;
use MageOS\ShoppingFeed\Model\ConditionalValue\ConditionFactory;
use MageOS\ShoppingFeed\Ui\DataProvider\Feed\Form\ConditionalValue;
use PHPUnit\Framework\TestCase;

/** The Conditional Value editor's attribute definitions. */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class ConditionalValueTest extends TestCase
{
    /**
     * Every new condition scans and sorts all product attributes in its constructor, so the provider
     * creates one and clones it for each attribute.
     */
    public function testOneConditionIsCreatedAndEachAttributeGetsItsOwnClone(): void
    {
        $prototype = (new \ReflectionClass(StubCondition::class))->newInstanceWithoutConstructor();
        $prototype->setData('attribute_option', ['color' => 'Color', 'sku' => 'SKU']);
        $factory = $this->createMock(ConditionFactory::class);
        $factory->expects(self::once())->method('create')->willReturn($prototype);

        $result = (new ConditionalValue($factory))->get();

        self::assertSame([
            'color' => [
                'label' => 'Color',
                'input' => 'select',
                'operators' => [['value' => '==', 'label' => 'color']],
                'options' => [['value' => 'color', 'label' => 'color']],
            ],
            'sku' => [
                'label' => 'SKU',
                'input' => 'string',
                'operators' => [['value' => '==', 'label' => 'sku']],
                'options' => [['value' => 'sku', 'label' => 'sku']],
            ],
        ], $result);
        self::assertNull($prototype->getAttribute(), 'the prototype itself is never changed');
    }
}
