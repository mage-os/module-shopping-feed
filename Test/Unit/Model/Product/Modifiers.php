<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use MageOS\ShoppingFeed\Model\Generator\Cache;
use MageOS\ShoppingFeed\Model\Product\Filter;
use MageOS\ShoppingFeed\Model\Product\Markup;
use MageOS\ShoppingFeed\Model\Product\ModifierChain;

/** Builds the modifier collaborators the way di.xml wires them. */
class Modifiers
{
    /**
     * Modifier engine with its markup remover.
     *
     * @return ModifierChain
     */
    public static function chain(): ModifierChain
    {
        return new ModifierChain(new Markup());
    }

    /**
     * Column filter with its modifier engine and markup remover.
     *
     * @return Filter
     */
    public static function filter(): Filter
    {
        return new Filter(new Cache(), self::chain(), new Markup());
    }
}
