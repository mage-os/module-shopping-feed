<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Model\ResourceModel\Category\Collection;

/**
 * Category collection whose items are keyed by another ID than their entity_id, as Adobe Commerce keys by row_id.
 */
class RowKeyedCategoryCollection extends Collection
{
    /** @var int added to the entity ID to get the item key */
    public int $rowOffset = 0;

    /**
     * @inheritdoc
     */
    protected function _getItemId(\Magento\Framework\DataObject $item)
    {
        return (int)$item->getData('entity_id') + $this->rowOffset;
    }
}
