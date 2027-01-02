<?php

namespace MageOS\ShoppingFeed\Model\Product;

class CollectionProvider
{
    /** Product types whose price the feed calculates itself, so they can do without a price index row */
    private const TYPES_WITH_OWN_PRICE = ['simple', 'virtual', 'downloadable', 'configurable', 'grouped', 'bundle'];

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

        if (!$feed->getConfig('filters_add_out_of_stock')) {
            $this->addPriceIndex($collection, true);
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
     * The feed calculates prices from the products themselves, so a missing row is no reason to leave one out. That
     * holds for the product types of Magento Open Source. The price of another type can come out empty, because such
     * a type has no adapter of its own.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @param bool $requireRowOfOtherTypes
     * @return void
     */
    private function addPriceIndex($collection, bool $requireRowOfOtherTypes = false): void
    {
        $collection->addPriceData(null);
        $select = $collection->getSelect();
        $from = $select->getPart(\Magento\Framework\DB\Select::FROM);
        if (isset($from['price_index'])) {
            $from['price_index']['joinType'] = \Magento\Framework\DB\Select::LEFT_JOIN;
            $select->setPart(\Magento\Framework\DB\Select::FROM, $from);
            if ($requireRowOfOtherTypes) {
                $select->where(
                    'price_index.entity_id IS NOT NULL OR e.type_id IN (?)',
                    self::TYPES_WITH_OWN_PRICE
                );
            }
        }
    }

    /**
     * Which of these products can be bought in the store, and whether each has a price index row there.
     *
     * Magento adds up the price of a dynamic bundle from the index rows of its components. It ignores a component
     * without a row, which is right for one that is disabled or out of stock, but not for one that can be bought.
     *
     * @param int[] $productIds
     * @param int $storeId
     * @return array<int, bool> Product IDs that can be bought; true when the product has a row
     */
    public function getSaleablePriceIndexState(array $productIds, int $storeId): array
    {
        if ($productIds === []) {
            return [];
        }
        $collection = $this->collectionFactory->create();
        $collection->setFlag('has_stock_status_filter', true);
        $collection->setStoreId($storeId)->addStoreFilter($storeId);
        $collection->addAttributeToFilter(
            'status',
            ['eq' => \Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_ENABLED]
        );
        $collection->addIdFilter($productIds);
        $this->addPriceIndex($collection);
        $this->addStockFilter($collection, $storeId);
        $select = $collection->getSelect()
            ->reset(\Magento\Framework\DB\Select::COLUMNS)
            ->columns(['e.entity_id', 'indexed_id' => 'price_index.entity_id']);

        $state = [];
        foreach ($collection->getConnection()->fetchPairs($select) as $productId => $indexedId) {
            $state[(int)$productId] = $indexedId !== null;
        }
        return $state;
    }

    /**
     * The bundle selections of which the store has enough stock for the bundle, as Magento checks it for the price.
     *
     * @param \Magento\Bundle\Model\ResourceModel\Selection\Collection $selections
     * @param int $storeId
     * @return int[] Selection IDs
     */
    public function getSelectionIdsWithEnoughStock($selections, int $storeId): array
    {
        $this->inStore($storeId, static function () use ($selections): void {
            $selections->addQuantityFilter();
        });
        return array_map('intval', $selections->getColumnValues('selection_id'));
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
        $this->inStore($storeId, function () use ($collection): void {
            $this->stock->addInStockFilterToCollection($collection);
        });

        // For the default stock, that filter joins the in-stock flag of the product itself. The flag stays on when
        // open orders use up the stock, and for a composite product in which nothing can be bought. Another stock
        // is filtered by its index already. A product without an index row keeps the answer of the flag.
        $select = $collection->getSelect();
        if (!isset($select->getPart(\Magento\Framework\DB\Select::FROM)['at_inventory_in_stock'])) {
            return;
        }
        $select->joinLeft(
            ['feed_stock_status' => $collection->getTable('cataloginventory_stock_status')],
            sprintf(
                'feed_stock_status.product_id = e.entity_id AND feed_stock_status.website_id = 0'
                . ' AND feed_stock_status.stock_id = %d',
                \Magento\CatalogInventory\Model\Stock::DEFAULT_STOCK_ID
            ),
            []
        )->where(sprintf(
            'feed_stock_status.stock_status IS NULL OR feed_stock_status.stock_status = %d',
            \Magento\CatalogInventory\Model\Stock\Status::STATUS_IN_STOCK
        ));
    }

    /**
     * Run a callback with the given store as the current one.
     *
     * @param int $storeId
     * @param callable $callback
     * @return void
     */
    private function inStore(int $storeId, callable $callback): void
    {
        $storeManager = $this->getStoreManager();
        $currentStoreId = (int)$storeManager->getStore()->getId();
        $storeManager->setCurrentStore($storeId);
        try {
            $callback();
        } finally {
            $storeManager->setCurrentStore($currentStoreId);
        }
    }

    /**
     * Code of a website, or of the current one, whose stock Magento uses for the price of a bundle.
     *
     * @param int|null $websiteId
     * @return string
     */
    public function getWebsiteCode(?int $websiteId = null): string
    {
        return (string)$this->getStoreManager()->getWebsite($websiteId)->getCode();
    }

    /**
     * The store manager, also for a 1.3 subclass that does not pass one.
     *
     * @return \Magento\Store\Model\StoreManagerInterface
     */
    private function getStoreManager(): \Magento\Store\Model\StoreManagerInterface
    {
        $storeManager = $this->storeManager;
        if ($storeManager === null) {
            /** @var \Magento\Store\Model\StoreManagerInterface $storeManager */
            $storeManager = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Store\Model\StoreManagerInterface::class);
        }
        return $storeManager;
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
