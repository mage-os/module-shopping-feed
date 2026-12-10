<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Product;

use MageOS\ShoppingFeed\Model\Generator\Cache;
use MageOS\ShoppingFeed\Model\Product\Filter;
use MageOS\ShoppingFeed\Model\Product\Markup;
use MageOS\ShoppingFeed\Model\Product\MarkupFactory;
use MageOS\ShoppingFeed\Model\Product\ModifierChain;
use MageOS\ShoppingFeed\Model\Product\ModifierChainFactory;

/**
 * Builds the modifier collaborators the way di.xml wires them. The unit framework generates factories
 * with an empty create(), so these factories build the real classes.
 */
class Modifiers
{
    /**
     * Factory for the markup remover.
     *
     * @return MarkupFactory
     */
    public static function markupFactory(): MarkupFactory
    {
        return new class () extends MarkupFactory {
            public function __construct()
            {
            }

            /**
             * @param array<string,mixed> $data
             * @return Markup
             */
            public function create(array $data = [])
            {
                return new Markup();
            }
        };
    }

    /**
     * Factory for the modifier engine.
     *
     * @return ModifierChainFactory
     */
    public static function chainFactory(): ModifierChainFactory
    {
        return new class () extends ModifierChainFactory {
            public function __construct()
            {
            }

            /**
             * @param array<string,mixed> $data
             * @return ModifierChain
             */
            public function create(array $data = [])
            {
                return Modifiers::chain();
            }
        };
    }

    /**
     * Modifier engine with its markup remover.
     *
     * @return ModifierChain
     */
    public static function chain(): ModifierChain
    {
        return new ModifierChain(self::markupFactory());
    }

    /**
     * Give a filter double built without its constructor the collaborators the constructor would have set.
     *
     * @param Filter $filter
     * @return Filter
     */
    public static function inject(Filter $filter): Filter
    {
        (new \ReflectionProperty(Filter::class, 'modifierChain'))->setValue($filter, self::chain());
        (new \ReflectionProperty(Filter::class, 'markup'))->setValue($filter, new Markup());
        return $filter;
    }

    /**
     * Column filter with its modifier engine and markup remover.
     *
     * @return Filter
     */
    public static function filter(): Filter
    {
        return new Filter(new Cache(), self::chainFactory(), self::markupFactory());
    }
}
