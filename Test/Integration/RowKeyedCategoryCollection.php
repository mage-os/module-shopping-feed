<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Integration;

use Magento\Catalog\Model\ResourceModel\Category\Collection;

/**
 * Category collection that exports its rows under another ID than their entity_id, as on Adobe Commerce.
 */
class RowKeyedCategoryCollection extends Collection
{
    /** @var int added to the entity ID to get the key */
    public int $rowOffset = 0;

    /** @var int|null incremented when the entity IDs of the loaded categories are read */
    public ?int $entityIdReads = null;

    /**
     * @param string $colName
     * @return array<int, mixed>
     */
    public function getColumnValues($colName)
    {
        if ($colName === 'entity_id' && $this->entityIdReads !== null) {
            $this->entityIdReads++;
        }
        return parent::getColumnValues($colName);
    }

    /**
     * Magento keys the exported array by the link field of the entity, which is row_id on Adobe Commerce.
     *
     * @return array<int, mixed>
     */
    public function exportToArray()
    {
        $result = [];
        foreach (parent::exportToArray() as $id => $row) {
            $result[(int)$id + $this->rowOffset] = $row;
        }
        return $result;
    }
}
