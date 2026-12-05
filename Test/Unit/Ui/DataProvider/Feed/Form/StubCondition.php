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
     * @return array<string>
     */
    public function getOperatorSelectOptions()
    {
        return [(string)$this->getAttribute()];
    }

    /**
     * @return array<string>
     */
    public function getValueSelectOptions()
    {
        return [(string)$this->getAttribute()];
    }
}
