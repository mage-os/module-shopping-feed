<?php

namespace MageOS\ShoppingFeed\Model\Product;

class CollectionProvider
{
    /**
     * @var \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory
     */
    protected $collectionFactory;

    /**
     * @var \Magento\CatalogInventory\Helper\Stock
     */
    protected $stock;

    /**
     * @var null|string
     */
    protected $testSku = null;

    /**
     * Product collection provider constructor.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory
     * @param \Magento\CatalogInventory\Helper\Stock $stock
     */
    public function __construct(
        \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory,
        \Magento\CatalogInventory\Helper\Stock $stock
    ) {

        $this->collectionFactory = $collectionFactory;
        $this->stock = $stock;
    }

    /**
     * Enabled, visible products of the feed's store, filtered by the feed's product, category and stock settings.
     *
     * @param \MageOS\ShoppingFeed\Model\Feed $feed
     * @return \Magento\Catalog\Model\ResourceModel\Product\Collection
     */
    public function getCollection($feed)
    {
        $collection = $this->collectionFactory->create();
        // Feed stock settings must apply independently of storefront catalog visibility.
        $collection->setFlag('has_stock_status_filter', true);
        $collection->setStoreId($feed->getStoreId())
            ->addStoreFilter($feed->getStoreId());

        $collection = $this->addProductTypeToFilter($collection, $feed);

        // Filter visible / enabled products
        $collection->addAttributeToFilter(
            'status',
            [
            'neq' => \Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_DISABLED
            ]
        );
        $collection->addAttributeToFilter(
            'visibility',
            [
            'neq' => \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE
            ]
        );

        $includeAllProducts = $feed->getConfig('categories_include_all_products');
        $categoryMap = $feed->getConfig('categories_provider_taxonomy_by_category', [], '');

        // include the root categoryId (a.k.a. default category) by default so that products assigned
        // to it exclusively aren't excluded
        $excludeCategories = [];

        foreach ($categoryMap as $category) {
            if (isset($category['id']) && isset($category['d']) && (bool)$category['d'] === false) {
                $excludeCategories[] = (int)$category['id'];
            }
        }

        $collection = $this->addCategoriesToFilter($collection, $excludeCategories, (bool)$includeAllProducts);

        $filterAttributeSets = $feed->getConfig('filters_attribute_sets', []);
        if (count($filterAttributeSets) && empty($filterAttributeSets[0])) {
            array_shift($filterAttributeSets);
        }
        $attributeSets = !empty($filterAttributeSets) ? $filterAttributeSets : false;
        if ($attributeSets) {
            $collection->addAttributeToFilter('attribute_set_id', $attributeSets);
        }

        if (!$feed->getConfig('filters_add_out_of_stock')) {
            $collection->addPriceData(null);
            $this->stock->addInStockFilterToCollection($collection);
        }

        if ($this->testSku !== null) {
            $collection->addAttributeToFilter('sku', $this->testSku);
        }

        return $collection;
    }

    /**
     * Restrict the collection to one SKU (feed test mode).
     *
     * @param string|null $testSku
     * @return $this
     */
    public function setTestSku($testSku)
    {
        $this->testSku = $testSku;
        return $this;
    }

    /**
     * Include or exclude product types according to the feed's product type filter.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @param \MageOS\ShoppingFeed\Model\Feed $feed
     *
     * @return \Magento\Catalog\Model\ResourceModel\Product\Collection
     */
    protected function addProductTypeToFilter($collection, $feed)
    {
        /**
 * @var \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
*/
        $defaultProductTypes = [
            \Magento\Catalog\Model\Product\Type::TYPE_SIMPLE,
            \Magento\ConfigurableProduct\Model\Product\Type\Configurable::TYPE_CODE,
            \Magento\Catalog\Model\Product\Type::TYPE_BUNDLE,
            \Magento\Catalog\Model\Product\Type::TYPE_VIRTUAL,
            \Magento\Downloadable\Model\Product\Type::TYPE_DOWNLOADABLE,
            \Magento\GroupedProduct\Model\Product\Type\Grouped::TYPE_CODE
        ];

        $productTypes = (array) $feed->getConfig('filters_product_types', []);
        $notInProductTypes = array_diff($defaultProductTypes, $productTypes);
        $inProductTypes = array_diff($productTypes, $defaultProductTypes);

        if (count($inProductTypes)) {
            $collection->addAttributeToFilter('type_id', ['in' => $productTypes]);
        }

        if (count($notInProductTypes) > 0) {
            $collection->addAttributeToFilter('type_id', ['nin' => $notInProductTypes]);
        }

        return $collection;
    }

    /**
     * Adds category ids to collection filter, adding join to category-product table if needed
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @param int[] $categoryIds
     * @param bool $includeAllProducts
     *
     * @return \Magento\Catalog\Model\ResourceModel\Product\Collection
     */
    protected function addCategoriesToFilter($collection, $categoryIds, $includeAllProducts)
    {
        $where = [];
        if (count($categoryIds) > 0 || !$includeAllProducts) {
            $joinCond = 'cat_product.product_id=e.entity_id';
            $fromPart = $collection->getSelect()->getPart(\Magento\Framework\DB\Select::FROM);
            // An inner join drops products without a category before the IS NULL condition below can keep them.
            $joinType = $includeAllProducts
                ? \Magento\Framework\DB\Select::LEFT_JOIN
                : \Magento\Framework\DB\Select::INNER_JOIN;

            if (isset($fromPart['cat_product'])) {
                $fromPart['cat_product']['joinCondition'] = $joinCond;
                $fromPart['cat_product']['joinType'] = $joinType;
                $collection->getSelect()->setPart(\Magento\Framework\DB\Select::FROM, $fromPart);
            } else {
                $join = $includeAllProducts ? 'joinLeft' : 'joinInner';
                $collection->getSelect()->$join(
                    ['cat_product' => $collection->getTable('catalog_category_product')],
                    $joinCond,
                    ['category_id' => 'cat_product.category_id',
                        'product_id' => 'cat_product.product_id',
                        'position' => 'cat_product.position']
                );
            }
        }

        if (!$includeAllProducts) {
            $where[] = 'cat_product.category_id IS NOT NULL';
        }

        if (count($categoryIds) > 0) {
            $cond = $collection->getConnection()->quoteInto(
                'cat_product.category_id NOT IN (' . implode(',', $categoryIds) . ')',
                ""
            );
            if ($includeAllProducts) {
                $cond .= ' OR cat_product.category_id IS NULL';
            }
            $where[] = $cond;
        }

        if (count($where) > 0) {
            $where = '(' . implode(' AND ', $where) . ')';
            $collection->getSelect()->where($where);
        }

        // A stable order keeps batch LIMIT/OFFSET pages from skipping or repeating products on MySQL,
        // and lets product selection preload parents for the products that follow.
        $collection->getSelect()->group('e.entity_id')->order('e.entity_id ASC');
        return $collection;
    }
}
