<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Model\ProductSelection;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\Relation;

/** Load direct parents in the feed store, including disabled parents. */
class Parents
{
    /** Parents loaded per collection query. */
    private const BATCH = 128;
    /** Cached parents per store; a full batch always fits after a reset. */
    private const CACHE = 256;
    /** @var list<string> */
    private array $attributes = ['*'];
    /** @var bool Whether a parent rule reads category_ids, which product collections load separately. */
    private bool $categories = false;
    /** @var array<int, list<int>> Relations for a bounded range of 500 child IDs. */
    private array $relations = [];
    /** @var int|null */
    private ?int $window = null;
    /** @var int|null */
    private ?int $storeId = null;
    /** @var array<int, Product|null> Bounded cache including unavailable parents. */
    private array $products = [];

    /**
     * Start a generation with only the attributes its parent predicates need.
     *
     * @param list<string> $attributes
     * @param bool $categories whether a parent predicate reads category IDs
     * @return void
     */
    public function reset(array $attributes, bool $categories = false): void
    {
        $this->attributes = $attributes;
        $this->categories = $categories;
        $this->relations = [];
        $this->products = [];
        $this->window = null;
        $this->storeId = null;
    }

    /**
     * Constructor.
     *
     * @param Relation $relation
     * @param CollectionFactory $collectionFactory
     */
    public function __construct(
        private \Magento\Catalog\Model\ResourceModel\Product\Relation $relation,
        private \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory
    ) {
    }

    /**
     * Resolve direct parents assigned to the feed website, with store-view attribute values.
     *
     * @param Product $product
     * @param int $storeId
     * @return iterable<Product>
     */
    public function get(Product $product, int $storeId): iterable
    {
        $connection = $this->relation->getConnection();
        if (!$connection) {
            throw new \Magento\Framework\Exception\LocalizedException(__(
                'Product selection cannot read parent relationships.'
            ));
        }
        $childId = (int)$product->getId();
        $window = intdiv($childId, 500) * 500;
        if ($this->window !== $window) {
            $this->relations = [];
            $rows = $connection->fetchAll($connection->select()
                ->from($this->relation->getMainTable(), ['child_id', 'parent_id'])
                ->where('child_id >= ?', $window)->where('child_id < ?', $window + 500));
            foreach ($rows as $row) {
                $this->relations[(int)$row['child_id']][] = (int)$row['parent_id'];
            }
            ksort($this->relations);
            $this->window = $window;
        }
        $ids = $this->relations[$childId] ?? [];
        if (!$ids) {
            return [];
        }
        if ($this->storeId !== $storeId) {
            $this->products = [];
            $this->storeId = $storeId;
        }
        if (array_diff_key(array_flip($ids), $this->products)) {
            if (count($this->products) > self::CACHE - self::BATCH) {
                $this->products = [];
            }
            $this->load($this->batch($childId, $ids), $storeId);
        }
        // Return only this child's direct parents; never combine relationships between children.
        return array_values(array_filter(array_intersect_key($this->products, array_flip($ids))));
    }

    /**
     * The child's uncached parents, then uncached parents of later children in the window, up to one batch.
     *
     * @param int $childId
     * @param list<int> $ids
     * @return list<int>
     */
    private function batch(int $childId, array $ids): array
    {
        $batch = [];
        foreach ($ids as $id) {
            if (!array_key_exists($id, $this->products)) {
                $batch[$id] = $id;
            }
        }
        foreach ($this->relations as $child => $parentIds) {
            if ($child <= $childId) {
                continue;
            }
            foreach ($parentIds as $id) {
                if (count($batch) >= self::BATCH) {
                    break 2;
                }
                if (!array_key_exists($id, $this->products)) {
                    $batch[$id] = $id;
                }
            }
        }
        return array_values($batch);
    }

    /**
     * Load parents in one collection query, caching unavailable parents as null.
     *
     * @param list<int> $ids
     * @param int $storeId
     * @return void
     */
    private function load(array $ids, int $storeId): void
    {
        $collection = $this->collectionFactory->create();
        $collection->setFlag('has_stock_status_filter', true);
        $collection->setStoreId($storeId)->addStoreFilter($storeId)
            ->addAttributeToSelect($this->attributes)->addIdFilter($ids);
        foreach ($ids as $id) {
            $this->products[$id] = null;
        }
        $collection->load();
        if ($this->categories) {
            // One query for the batch; otherwise getCategoryIds() reads each parent's categories separately.
            $collection->addCategoryIds();
        }
        foreach ($collection as $parent) {
            $this->products[(int)$parent->getId()] = $parent;
        }
    }
}
