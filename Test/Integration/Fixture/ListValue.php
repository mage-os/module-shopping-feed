<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration\Fixture;

use MageOS\ShoppingFeed\Model\Product\Mapper\MapperAbstract;

/**
 * A custom directive that returns the list in its column param, as a third-party mapper can.
 */
class ListValue extends MapperAbstract
{
    /**
     * @param array<string, mixed> $params
     * @return array<int, mixed>
     */
    public function map(array $params = [])
    {
        return array_values((array)($params['param'] ?? []));
    }
}
