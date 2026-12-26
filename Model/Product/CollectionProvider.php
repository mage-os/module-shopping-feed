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
     * Row field that is 1 for a product without a price index row whose price or stock cannot be confirmed.
     */
    public const PRICE_UNCONFIRMED = 'price_unconfirmed';

    /** @var \MageOS\ShoppingFeed\Model\Inventory\Api */
    private $inventory;

    /** @var \Magento\Store\Model\StoreManagerInterface */
    private $storeManager;

    /**
     * Product collection provider constructor.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory
     * @param \Magento\CatalogInventory\Helper\Stock $stock
     * @param \MageOS\ShoppingFeed\Model\Inventory\Api|null $inventory Optional for 1.3 subclasses
     * @param \Magento\Store\Model\StoreManagerInterface|null $storeManager Optional for 1.3 subclasses
     */
    public function __construct(
        \Magento\Catalog\Model\ResourceModel\Product\CollectionFactory $collectionFactory,
        \Magento\CatalogInventory\Helper\Stock $stock,
        ?\MageOS\ShoppingFeed\Model\Inventory\Api $inventory = null,
        ?\Magento\Store\Model\StoreManagerInterface $storeManager = null
    ) {

        $this->collectionFactory = $collectionFactory;
        $this->stock = $stock;
        if ($inventory === null) {
            /** @var \MageOS\ShoppingFeed\Model\Inventory\Api $inventory */
            $inventory = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\MageOS\ShoppingFeed\Model\Inventory\Api::class);
        }
        $this->inventory = $inventory;
        if ($storeManager === null) {
            /** @var \Magento\Store\Model\StoreManagerInterface $storeManager */
            $storeManager = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Store\Model\StoreManagerInterface::class);
        }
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
            $collection->addPriceData(null);
            $this->keepProductsWithoutPriceIndex($collection, $feed);
            $this->stock->addInStockFilterToCollection($collection);
        }

        if ($this->testSku !== null) {
            $collection->addAttributeToFilter('sku', $this->testSku);
        }

        return $collection;
    }

    /**
     * Keep products that have no price index row, and mark the ones the generator must not price.
     *
     * An inner join drops them without a trace. Prices of simple, configurable and grouped products are
     * calculated from the products themselves, as on the product page, so the row is not needed. The price of
     * a bundle is read from the index rows of its components. Magento also removes out of stock products from
     * the index, which matters when the stock filter does not look at the stock of the feed's website.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     * @param \MageOS\ShoppingFeed\Model\Feed $feed
     * @return void
     */
    private function keepProductsWithoutPriceIndex($collection, $feed): void
    {
        $select = $collection->getSelect();
        $from = $select->getPart(\Magento\Framework\DB\Select::FROM);
        if (!isset($from['price_index'])) {
            return;
        }
        $from['price_index']['joinType'] = \Magento\Framework\DB\Select::LEFT_JOIN;
        $select->setPart(\Magento\Framework\DB\Select::FROM, $from);

        // The stock filter uses the current website, which is the default one in cron and on the command line.
        $stockConfirmed = $this->inventory->isSameStock(
            (string)$this->storeManager->getWebsite($feed->getStore()->getWebsiteId())->getCode(),
            (string)$this->storeManager->getWebsite()->getCode()
        );
        $unconfirmed = 'price_index.entity_id IS NULL';
        if ($stockConfirmed) {
            $unconfirmed .= $collection->getConnection()->quoteInto(
                ' AND e.type_id = ?',
                \Magento\Catalog\Model\Product\Type::TYPE_BUNDLE
            );
        }
        $select->columns([
            self::PRICE_UNCONFIRMED => $collection->getConnection()->getCheckSql($unconfirmed, '1', '0'),
        ]);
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

            if (isset($fromPart['cat_product'])) {
                $fromPart['cat_product']['joinCondition'] = $joinCond;
                $collection->getSelect()->setPart(\Magento\Framework\DB\Select::FROM, $fromPart);
            } else {
                $collection->getSelect()->joinInner(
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
