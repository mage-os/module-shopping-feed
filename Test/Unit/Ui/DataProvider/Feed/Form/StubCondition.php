<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Ui\DataProvider\Feed\Form;

use MageOS\ShoppingFeed\Model\ConditionalValue\Condition;

/** A condition whose answers depend only on its own attribute, as Magento's do. */
class StubCondition extends Condition
{
    /**
     * @return string
     */
    public function getInputType()
    {
        return $this->getAttribute() === 'color' ? 'select' : 'string';
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function getOperatorSelectOptions()
    {
        return [['value' => '==', 'label' => (string)$this->getAttribute()]];
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function getValueSelectOptions()
    {
        return [['value' => (string)$this->getAttribute(), 'label' => (string)$this->getAttribute()]];
    }
}
