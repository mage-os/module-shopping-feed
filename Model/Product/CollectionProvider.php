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
     * Row field that is 1 for a bundle whose price cannot be confirmed; absent when there is none.
     */
    public const PRICE_UNCONFIRMED = 'price_unconfirmed';

    /** @var \Magento\Store\Model\StoreManagerInterface|null */
    private $storeManager;

    /**
     * Product collection provider constructor.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory
     * @param \Magento\CatalogInventory\Helper\Stock $stock
     * @param \Magento\Store\Model\StoreManagerInterface|null $storeManager Optional for 1.3 subclasses
     */
    public function __construct(
        \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory,
        \Magento\CatalogInventory\Helper\Stock $stock,
        ?\Magento\Store\Model\StoreManagerInterface $storeManager = null
    ) {

        $this->collectionFactory = $collectionFactory;
        $this->stock = $stock;
        $this->storeManager = $storeManager;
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

        $this->markBundlesWithUnpricedComponents($collection, $feed);
        if (!$feed->getConfig('filters_add_out_of_stock')) {
            $this->addPriceIndex($collection);
            $this->addStockFilter($collection, (int)$feed->getStoreId());
        }

        if ($this->testSku !== null) {
            $collection->addAttributeToFilter('sku', $this->testSku);
        }

        return $collection;
    }

    /**
     * Join the price index without dropping the products that have no row in it.
     *
     * The feed calculates prices from the products themselves, so a missing row is no reason to leave one out.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @return void
     */
    private function addPriceIndex($collection): void
    {
        $collection->addPriceData(null);
        $select = $collection->getSelect();
        $from = $select->getPart(\Magento\Framework\DB\Select::FROM);
        if (isset($from['price_index'])) {
            $from['price_index']['joinType'] = \Magento\Framework\DB\Select::LEFT_JOIN;
            $select->setPart(\Magento\Framework\DB\Select::FROM, $from);
        }
    }

    /**
     * Mark bundles whose price would silently leave out a component.
     *
     * Magento adds up a bundle's price from the price index rows of its components. It ignores a component
     * without a row, which is right for one that is disabled or out of stock, but gives a wrong price when the
     * component can be bought.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @param \MageOS\ShoppingFeed\Model\Feed $feed
     * @return void
     */
    private function markBundlesWithUnpricedComponents($collection, $feed): void
    {
        if (!in_array(
            \Magento\Catalog\Model\Product\Type::TYPE_BUNDLE,
            (array)$feed->getConfig('filters_product_types', []),
            true
        )) {
            return;
        }
        $components = $this->collectionFactory->create();
        $components->setFlag('has_stock_status_filter', true);
        $components->setStoreId($feed->getStoreId())->addStoreFilter($feed->getStoreId());
        $components->addAttributeToFilter(
            'status',
            ['eq' => \Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_ENABLED]
        );
        $this->addPriceIndex($components);
        $this->addStockFilter($components, (int)$feed->getStoreId());
        $connection = $collection->getConnection();
        $selections = $collection->getTable('catalog_product_bundle_selection');
        $unpriced = $components->getSelect()
            ->reset(\Magento\Framework\DB\Select::COLUMNS)
            ->columns('e.entity_id')
            ->where('price_index.entity_id IS NULL')
            ->where('e.entity_id IN (?)', $connection->select()->from($selections, 'product_id'));
        $ids = $connection->fetchCol($unpriced);
        if ($ids === []) {
            return;
        }
        $bundles = $connection->select()->from($selections, 'parent_product_id')
            ->where('product_id IN (?)', $ids, \Zend_Db::INT_TYPE);
        $collection->getSelect()->columns([
            self::PRICE_UNCONFIRMED => $connection->getCheckSql(
                $connection->quoteInto('e.type_id = ?', \Magento\Catalog\Model\Product\Type::TYPE_BUNDLE)
                    . sprintf(' AND e.%s IN (%s)', $collection->getEntity()->getLinkField(), $bundles),
                '1',
                '0'
            ),
        ]);
    }

    /**
     * Keep products that are in stock on the feed's website.
     *
     * Magento picks the stock of the current website, which is the default one in cron and on the command line.
     * Magento removes out of stock products from the price index too, so joining it used to hide the difference.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @param int $storeId
     * @return void
     */
    private function addStockFilter($collection, int $storeId): void
    {
        $storeManager = $this->storeManager;
        if ($storeManager === null) {
            /** @var \Magento\Store\Model\StoreManagerInterface $storeManager */
            $storeManager = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Store\Model\StoreManagerInterface::class);
        }
        $currentStoreId = (int)$storeManager->getStore()->getId();
        $storeManager->setCurrentStore($storeId);
        try {
            $this->stock->addInStockFilterToCollection($collection);
        } finally {
            $storeManager->setCurrentStore($currentStoreId);
        }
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
