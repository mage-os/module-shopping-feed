<?php
/**
 * RocketWeb
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @category  RocketWeb
 * @package   MageOS_ShoppingFeed
 * @copyright Copyright (c) 2016 RocketWeb (http://rocketweb.com)
 * @license   http://opensource.org/licenses/osl-3.0.php  Open Software License (OSL 3.0)
 * @author    Rocket Web Inc.
 */

namespace MageOS\ShoppingFeed\Model\Product\Adapter;

use Magento\Framework\Filesystem;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\CatalogRule\Model\ResourceModel\Rule\Product\Price\CollectionFactory as RulePriceCollectionFactory;
use MageOS\ShoppingFeed\Model\Exception as FeedException;

class AdapterAbstract extends \Magento\Framework\DataObject
{
    public const DEFAULT_CHILDREN_COUNT = 1;

    /**
     * Store the feed is generated for
     *
     * @var null|\Magento\Store\Model\Store
     */
    protected $storeObject = null;

    /**
     * Feed object
     *
     * @var null|\MageOS\ShoppingFeed\Model\Feed
     */
    protected $feed = null;

    /**
     * Product object
     *
     * @var null|\Magento\Catalog\Model\Product
     */
    protected $product;

    /**
     * @var \MageOS\ShoppingFeed\Model\FeedTypes\Config
     */
    protected $feedTypesConfig;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Mapper\MapperFactory
     */
    protected $mapperFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Formatter\FormatterFactory
     */
    protected $formatterFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Helper
     */
    protected $helper;

    /**
     * @var \Magento\Weee\Helper\Data
     */
    protected $weeeHelper;

    /**
     * @var \Magento\Tax\Helper\Data
     */
    protected $taxHelper;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Helper\Catalog
     */
    protected $catalogHelper;

    /**
     * @var \Magento\CatalogRule\Model\ResourceModel\Rule\Product\Price\CollectionFactory
     */
    protected $catalogRuleCollectionFactory;

    /**
     * @var \Magento\Catalog\Model\Product\Type\Price
     */
    protected $productTypePrice;

    /**
     * @var \MageOS\ShoppingFeed\Model\Logger
     */
    protected $logger;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Filter
     */
    protected $filter;

    /**
     * @var \Magento\Framework\Locale\Resolver
     */
    protected $localeResolver;

    /**
     * DateTime
     *
     * @var \Magento\Framework\Stdlib\DateTime\Timezone
     */
    protected $timezone;

    /**
     * @var boolean
     */
    protected $isTestMode = false;

    /**
     * DateTime
     *
     * @var \Magento\Framework\Stdlib\DateTime
     */
    protected $date;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Processors\OptionFactory
     */
    protected $optionFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Product\Processors\Option|null
     */
    protected $option;

    /**
     * @var Filesystem
     */
    protected $filesystem;

    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\Cache
     */
    protected $cache;

    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\ProcessFactory
     */
    protected $processFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\CollectionFactory
     */
    protected $processCollectionFactory;

    /**
     * @var \Magento\CatalogInventory\Model\StockState
     */
    protected $stockState;

    /**
     * @var AdapterFactory
     */
    protected $adapterFactory;

    /**
     * @var \Magento\Catalog\Model\ResourceModel\Category\CollectionFactory
     */
    protected $categoryCollectionFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Inventory\Api
     */
    protected $sourceInventoryApi;

    /**
     * @var \Magento\Framework\Serialize\SerializerInterface
     */
    protected $jsonSerializer;

    /**
     * @var array
     */
    protected $skippedData;

    /**
     * @var string|null
     */
    protected $eavLinkField;

    /**
     * @var int|null
     */
    protected $statusAttributeId;

    /**
     * @var \Magento\Framework\DB\Adapter\AdapterInterface|null
     */
    protected $dbConnection;

    /**
     * @var \Magento\Framework\App\ResourceConnection|null
     */
    private $dbResource;

    /**
     * AdapterAbstract constructor.
     *
     * @param Filesystem $filesystem
     * @param \MageOS\ShoppingFeed\Model\Feed $feed
     * @param \Magento\Catalog\Model\Product $product
     * @param \MageOS\ShoppingFeed\Model\FeedTypes\Config $feedTypesConfig
     * @param \MageOS\ShoppingFeed\Model\Product\Mapper\MapperFactory $mapperFactory
     * @param \MageOS\ShoppingFeed\Model\Product\Helper $helper
     * @param \Magento\Weee\Helper\Data $weeeData
     * @param \Magento\Tax\Helper\Data $taxData
     * @param \MageOS\ShoppingFeed\Model\Product\Helper\Catalog $catalogHelper
     * @param RulePriceCollectionFactory $catalogRuleCollectionFactory
     * @param \Magento\Catalog\Model\Product\Type\Price $productTypePrice
     * @param \Magento\CatalogInventory\Model\StockState $stockState
     * @param \MageOS\ShoppingFeed\Model\Product\Filter $filter
     * @param \Magento\Framework\Locale\Resolver $localeResolver
     * @param \Magento\Framework\Stdlib\DateTime\Timezone $timezone
     * @param \Magento\Framework\Stdlib\DateTime $date
     * @param \MageOS\ShoppingFeed\Model\Product\Processors\OptionFactory $optionFactory
     * @param \MageOS\ShoppingFeed\Model\Generator\ProcessFactory $processFactory
     * @param \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\CollectionFactory $processCollectionFactory
     * @param \MageOS\ShoppingFeed\Model\Logger $logger
     * @param \MageOS\ShoppingFeed\Model\Generator\Cache $cache
     * @param AdapterFactory $adapterFactory
     * @param \MageOS\ShoppingFeed\Model\Product\Formatter\FormatterFactory $formatterFactory
     * @param \Magento\Catalog\Model\ResourceModel\Category\CollectionFactory $categoryCollectionFactory
     * @param \MageOS\ShoppingFeed\Model\Inventory\Api $sourceInventoryApi
     * @param \Magento\Framework\Serialize\SerializerInterface $jsonSerializer
     * @param \MageOS\ShoppingFeed\Model\ProductSelection\Selection $productSelection
     * @param array $data
     * @throws FeedException
     */
    public function __construct(
        Filesystem $filesystem,
        \MageOS\ShoppingFeed\Model\Feed $feed,
        \Magento\Catalog\Model\Product $product,
        \MageOS\ShoppingFeed\Model\FeedTypes\Config $feedTypesConfig,
        \MageOS\ShoppingFeed\Model\Product\Mapper\MapperFactory $mapperFactory,
        \MageOS\ShoppingFeed\Model\Product\Helper $helper,
        \Magento\Weee\Helper\Data $weeeData,
        \Magento\Tax\Helper\Data $taxData,
        \MageOS\ShoppingFeed\Model\Product\Helper\Catalog $catalogHelper,
        \Magento\CatalogRule\Model\ResourceModel\Rule\Product\Price\CollectionFactory $catalogRuleCollectionFactory,
        \Magento\Catalog\Model\Product\Type\Price $productTypePrice,
        \Magento\CatalogInventory\Model\StockState $stockState,
        \MageOS\ShoppingFeed\Model\Product\Filter $filter,
        \Magento\Framework\Locale\Resolver $localeResolver,
        \Magento\Framework\Stdlib\DateTime\Timezone $timezone,
        \Magento\Framework\Stdlib\DateTime $date,
        \MageOS\ShoppingFeed\Model\Product\Processors\OptionFactory $optionFactory,
        \MageOS\ShoppingFeed\Model\Generator\ProcessFactory $processFactory,
        \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\CollectionFactory $processCollectionFactory,
        \MageOS\ShoppingFeed\Model\Logger $logger,
        \MageOS\ShoppingFeed\Model\Generator\Cache $cache,
        \MageOS\ShoppingFeed\Model\Product\Adapter\AdapterFactory $adapterFactory,
        \MageOS\ShoppingFeed\Model\Product\Formatter\FormatterFactory $formatterFactory,
        \Magento\Catalog\Model\ResourceModel\Category\CollectionFactory $categoryCollectionFactory,
        \MageOS\ShoppingFeed\Model\Inventory\Api $sourceInventoryApi,
        \Magento\Framework\Serialize\SerializerInterface $jsonSerializer,
        protected \MageOS\ShoppingFeed\Model\ProductSelection\Selection $productSelection,
        array $data = []
    ) {
        $this->setFeed($feed);
        $this->setProduct($product);
        $this->logger = $logger;
        $this->stockState = $stockState;
        $this->adapterFactory = $adapterFactory;
        $this->filesystem = $filesystem;
        $this->helper = $helper;
        $this->weeeHelper = $weeeData;
        $this->taxHelper = $taxData;
        $this->catalogHelper = $catalogHelper;
        $this->catalogRuleCollectionFactory = $catalogRuleCollectionFactory;
        $this->productTypePrice = $productTypePrice;
        $this->mapperFactory = $mapperFactory;
        $this->feedTypesConfig = $feedTypesConfig;
        $this->filter = $filter;
        $this->filter->setFeed($feed);
        $this->localeResolver = $localeResolver;
        $this->timezone = $timezone;
        $this->date = $date;
        $this->optionFactory = $optionFactory;
        $this->processFactory = $processFactory;
        $this->processCollectionFactory = $processCollectionFactory;
        $this->cache = $cache;
        $this->formatterFactory = $formatterFactory;
        $this->categoryCollectionFactory = $categoryCollectionFactory;
        $this->sourceInventoryApi = $sourceInventoryApi;
        $this->jsonSerializer = $jsonSerializer;
        $this->skippedData = [];

        parent::__construct($data);

        $this->setAdapterData();
    }

    /**
     * Store the currency code and media URL/path prefixes the mappers read from adapter data.
     *
     * @return void
     */
    protected function setAdapterData()
    {
        $this->setData('store_currency_code', $this->getStore()->getCurrentCurrency()->getCode());
        $this->setData(
            'images_url_prefix',
            $this->getStore()->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA, false) . 'catalog/product'
        );
        $this->setData(
            'images_path_prefix',
            $this->filesystem->getDirectoryRead(DirectoryList::MEDIA)->getAbsolutePath()
        );
    }

    /**
     * Feed generation logger.
     *
     * @return \MageOS\ShoppingFeed\Model\Logger
     */
    public function getLogger()
    {
        return $this->logger;
    }

    /**
     * Gets value either from directive method or attribute method.
     *
     * @param  array $column
     * @return mixed
     */
    public function getMapValue(array $column = [])
    {
        // One fixed-depth leaf per distinct mapping. A variable-length path let a shorter key (no param)
        // read the subtree of a longer one, and "/" in a column name changed the depth.
        $cacheKey = [
            'row',
            'map',
            'product',
            (string)$this->getProduct()->getId(),
            'cell',
            $this->getMapValueFingerprint($column),
        ];
        if ($this->cache->getCache($cacheKey, false) === false) {
            $feedType = $this->feed->getData('type');

            if ($this->feedTypesConfig->isAllowedDirective($feedType, $column['attribute'])
                && !isset($column['skip_directive'])
            ) {
                $directive = $this->feedTypesConfig->getDirective($feedType, $column['attribute']);
                $mapper = $this->mapperFactory->create($directive, $this);
                $value = $mapper->map($column);
                $mapper->popAdapter();
            } else {
                $attribute = $this->getMapAttribute($column);
                $value = $this->getAttributeValue($this->product, $attribute);
                $value = $this->getFilter()->cleanField($value, $column);
            }

            if ($value == '') {
                $value = $this->mapEmptyValues($column);
            }

            $this->cache->setCache($cacheKey, $value);
        } else {
            $value = $this->cache->getCache($cacheKey);
        }

        return $value;
    }

    /**
     * Exact identity of one mapping lookup, covering every input that changes its result.
     *
     * Strings are hex-encoded first so the JSON is lossless and never fails on invalid UTF-8.
     *
     * @param array<mixed> $column
     * @return string
     */
    private function getMapValueFingerprint(array $column): string
    {
        $parentAdapter = $this->hasData('parent_adapter') ? $this->getData('parent_adapter') : null;
        $parentProduct = is_object($parentAdapter) && method_exists($parentAdapter, 'getProduct')
            ? $parentAdapter->getProduct() : null;
        $identity = [
            'column' => $column['column'] ?? null,
            'attribute' => $column['attribute'] ?? null,
            'has_cache_key' => array_key_exists('cache_key', $column),
            'cache_key' => $column['cache_key'] ?? null,
            'has_param' => array_key_exists('param', $column),
            'param' => $column['param'] ?? null,
            'skip_directive' => isset($column['skip_directive']),
            'adapter' => static::class,
            'parent' => is_object($parentProduct) && method_exists($parentProduct, 'getId')
                ? $parentProduct->getId() : null,
        ];
        array_walk_recursive($identity, static function (&$value): void {
            if (is_string($value)) {
                $value = 's:' . bin2hex($value);
            } elseif (is_object($value)) {
                $value = 'o:' . get_class($value) . ':' . spl_object_id($value);
            }
        });

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Pull price & special price with & without tax
     *
     * @return array
     */
    public function getPrices()
    {
        if ($this->hasData('price_array')) {
            return $this->getData('price_array');
        }

        /**
 * @var \Magento\Weee\Helper\Data $weeeHelper
*/
        $weeeHelper = $this->weeeHelper;
        /**
 * @var \Magento\Tax\Helper\Data $taxHelper
*/
        $taxHelper = $this->taxHelper;
        /**
 * @var \MageOS\ShoppingFeed\Model\Product\Helper\Catalog $catalogHelper
*/
        $catalogHelper = $this->catalogHelper;
        $helper = $this->helper;

        $store = $this->getStore();
        $algorithm = $taxHelper->getConfig()->getAlgorithm($store);

        /**
 * @var \Magento\Catalog\Model\Product $product
*/
        $product = $this->product;

        $qtyIncrements = $helper->getQuantityIcrements(
            ($this->hasParentAdapter() ? $this->getParentAdapter()->getProduct() : $product),
            $this->getFeed()
        );

        $weeeExcludingTax = $weeeHelper->getAmountExclTax($product);
        $weeeIncludingTax = $weeeExcludingTax;
        if ($weeeHelper->isTaxable()) {
            $amount = 0;
            $attributes = $weeeHelper->getProductWeeeAttributesForRenderer($product, null, null, null, true);
            foreach ($attributes as $attribute) {
                $amount += $attribute->getAmount();
            }
            $weeeIncludingTax = $amount;
        }

        $prices = $this->getProductPrices($product);

        if ($algorithm !== \Magento\Tax\Model\Calculation::CALC_UNIT_BASE && $qtyIncrements > 1.0) {
            // We need to multiply base before calculating tax for whole ((itemPrice * qty) + vat = total)
            $prices['p_excl_tax'] *= $qtyIncrements;
            $prices['p_incl_tax'] = $catalogHelper->getTaxPrice($product, $prices['p_excl_tax'], true);

            $prices['sp_excl_tax'] *= $qtyIncrements;
            $prices['sp_incl_tax'] = $catalogHelper->getTaxPrice($product, $prices['sp_excl_tax'], true);
        } elseif ($qtyIncrements > 1.0) {
            // We just need to multiply incl_tax/excl_tax prices
            foreach ($prices as $code => $price) {
                $prices[$code] = $price * $qtyIncrements;
            }
        }

        foreach ($prices as $code => $price) {
            if (strpos($code, '_incl_') !== false) {
                $price = $price + $weeeIncludingTax;
            } else {
                $price = $price + $weeeExcludingTax;
            }
            $prices[$code] = $price;
        }

        $this->setData('price_array', $prices);
        return $this->getData('price_array');
    }

    /**
     * Whether the product sells below its regular price (catalog rule, MSRP, special or tier price).
     *
     * @param  bool|true                           $processRules
     * @param  \Magento\Catalog\Model\Product|null $product
     * @return bool
     */
    public function hasSpecialPrice($processRules = true, $product = null)
    {
        $has = false;
        if ($product === null) {
            $product = $this->product;
        }

        if ($processRules && $this->hasPriceByCatalogRules()) {
            $has = true;
        } elseif ($this->helper->hasMsrp($product)) {
            $has = true;
        } else {
            $specialPrice = $product->getSpecialPrice();
            $has = $specialPrice > 0
                && $specialPrice < $product->getPrice()
                && $this->isSpecialPriceActive($product);
        }

        return $has || $this->getSingleUnitTierPrice($product) !== null;
    }

    /**
     * Whether today is within the product's special price dates, as Magento decides it for the storefront.
     *
     * The price model is asked with fixed amounts, so the result depends on the dates only and also holds
     * for bundles, whose special price is a percentage.
     *
     * @param \Magento\Catalog\Model\Product|null $product
     * @return bool
     */
    protected function isSpecialPriceActive(?\Magento\Catalog\Model\Product $product): bool
    {
        return $product !== null && $product->getPriceModel()->calculateSpecialPrice(
            100.0,
            50.0,
            $product->getSpecialFromDate(),
            $product->getSpecialToDate(),
            \Magento\Store\Api\Data\WebsiteInterface::ADMIN_CODE
        ) < 100.0;
    }

    /**
     * Return a discounted tier available to a guest buying one unit, in the store's base currency.
     *
     * @param \Magento\Catalog\Model\Product $product
     * @return float|null
     */
    protected function getSingleUnitTierPrice(\Magento\Catalog\Model\Product $product): ?float
    {
        $guestProduct = clone $product;
        $guestProduct->setCustomerGroupId(\Magento\Customer\Model\Group::NOT_LOGGED_IN_ID);
        $price = $guestProduct->getTierPrice(1);
        return is_numeric($price) && $price > 0 && $price < $product->getPrice() ? (float)$price : null;
    }

    /**
     * Saleable quantity for the feed's website, or for one inventory source when a source code is given.
     *
     * @param string|null $sourceCode
     * @return float|int
     */
    public function getInventoryCount($sourceCode = null)
    {
        $stockQty = 0;
        if ($this->sourceInventoryApi->getAllItems($this->product)) {
            $websiteCode = $this->feed->getStore()->getWebsite()->getCode();
            $sourceItems = $this->sourceInventoryApi->getItems($this->product, $websiteCode);
            foreach ($sourceItems as $item) {
                if (!$item->getStatus() || ($sourceCode !== null && $item->getSourceCode() != $sourceCode)) {
                    continue;
                }
                $stockQty += (float)$item->getQuantity();
            }
            // Reservations belong to the website stock, never to an individual physical source.
            if ($sourceCode === null && $this->getFeed()->getConfig('general_use_stock_reservations')) {
                $stockQty += $this->sourceInventoryApi->getReservations(
                    $this->getProduct()->getSku(),
                    null,
                    $websiteCode
                );
            }
        } else {
            $stockState = $this->stockState;
            $stockQty = $stockState->getStockQty($this->product->getId(), $this->feed->getStore()->getWebsiteId());
            if ($this->getFeed()->getConfig('general_use_stock_reservations')) {
                $reservationCount = $this->sourceInventoryApi->getReservations(
                    $this->getProduct()->getSku(),
                    null,
                    $this->feed->getStore()->getWebsite()->getCode()
                );
                $stockQty += $reservationCount;
            }
        }

        return $stockQty > 0 ? $stockQty : 0;
    }

    /**
     * Get an array of sale price effective dates from catalog rules or product's special price
     *
     * @return false|array<string, \DateTime> Keyed 'start' and 'end'
     */
    public function getSalePriceEffectiveDates()
    {
        $product = $this->product;

        $tierPrice = $this->getSingleUnitTierPrice($product);
        if ($tierPrice !== null && $tierPrice <= $product->getFinalPrice()) {
            // A tier price has no date range, even when an expired special-price attribute is still present.
            return false;
        }

        if ($this->hasPriceByCatalogRules($product)) {
            return $this->getCatalogRuleEffectiveDates($product);
        } elseif ($this->hasSpecialPrice(false)) {
            $specialPrice = $product->getSpecialPrice();
            return $this->getSpecialPriceEffectiveDates($product, !$specialPrice);
        }

        return false;
    }

    /**
     * Get the price array (regular/special + incuding/excluding tax)
     *
     * @param  \Magento\Catalog\Model\Product $product
     * @return array
     */
    protected function getProductPrices(\Magento\Catalog\Model\Product $product)
    {
        /**
 * @var \MageOS\ShoppingFeed\Model\Product\Helper\Catalog
*/
        $catalogHelper = $this->catalogHelper;

        $prices = [];
        // Compute equivalent to default/template/catalog/product/price.phtml
        $price = $product->getPrice();
        $convertedPrice = $this->convertPrice($price);
        $prices['p_excl_tax'] = $catalogHelper->getTaxPrice(
            $product,
            $convertedPrice,
            null,
            null,
            null,
            null,
            $product->getStore()
        );
        $prices['p_incl_tax'] = $catalogHelper->getTaxPrice(
            $product,
            $convertedPrice,
            true,
            null,
            null,
            null,
            $product->getStore()
        );

        $catalogRulesPrice = $this->getPriceByCatalogRules();
        $finalPrice = $catalogRulesPrice
            ? min($catalogRulesPrice, $product->getFinalPrice())
            : $product->getFinalPrice();
        $tierPrice = $this->getSingleUnitTierPrice($product);
        if ($tierPrice !== null) {
            $finalPrice = min($finalPrice, $tierPrice);
        }
        $convertedFinalPrice = $this->convertPrice($finalPrice);

        $prices['sp_excl_tax'] = $catalogHelper->getTaxPrice(
            $product,
            $convertedFinalPrice,
            null,
            null,
            null,
            null,
            $product->getStore()
        );
        $prices['sp_incl_tax'] = $catalogHelper->getTaxPrice(
            $product,
            $convertedFinalPrice,
            true,
            null,
            null,
            null,
            $product->getStore()
        );

        return $prices;
    }

    /**
     * Whether a catalog price rule changes the product price and is not beaten by its special price.
     *
     * @param  \Magento\Catalog\Model\Product|null $product
     * @return bool
     */
    public function hasPriceByCatalogRules($product = null)
    {
        $has = false;
        if ($product === null) {
            $product = $this->product;
        }

        if ($this->getFeed()->getConfig('general_apply_catalog_price_rules')) {
            $rulesPrice = $this->getPriceByCatalogRules();

            if ($product->getPrice() != null && round($product->getPrice(), 2) != round($rulesPrice, 2)) {
                $specialPrice = $product->getSpecialPrice();
                $hasSpecialPrice = $this->hasSpecialPrice(false);

                if ($hasSpecialPrice && $specialPrice > 0 && floatval($specialPrice) <= floatval($rulesPrice)) {
                    $has = false;
                } else {
                    $has = true;
                }
            }
        }

        return $has;
    }

    /**
     * Retrieves the start and end date for the product's special price, if they exist.
     *
     * @see self::hasSpecialPrice() - you should check to see if the product is using a special price
     *
     * @param \Magento\Catalog\Model\Product $product
     * @param bool $returnEmpty
     * @return false|array
     */
    protected function getSpecialPriceEffectiveDates($product, $returnEmpty = true)
    {
        $specialFromDate = $product->getSpecialFromDate();
        $specialToDate = $product->getSpecialToDate();

        if (empty($specialFromDate) && empty($specialToDate) && $returnEmpty) {
            return false;
        }

        // The dates are whole days in the timezone Magento prices with. That is the default scope's, even
        // when the website overrides it.
        $timezone = new \DateTimeZone(
            $this->timezone->getConfigTimezone(null, \Magento\Store\Api\Data\WebsiteInterface::ADMIN_CODE) ?: 'UTC'
        );
        $now = (new \DateTime('@' . time()))->setTimezone($timezone);

        if (!$this->date->isEmptyDate($specialFromDate)) {
            $fromDate = new \DateTime($specialFromDate, $timezone);
        } else {
            $fromDate = (clone $now)->modify('-30 days');
        }

        if (!$this->date->isEmptyDate($specialToDate)) {
            $toDate = new \DateTime($specialToDate, $timezone);
            // Read the stored text itself: where clocks change at midnight, that local time may not exist.
            $stored = new \DateTime($specialToDate, new \DateTimeZone('UTC'));
            if ($stored->format('H:i:s') === '00:00:00') {
                // The To date is included, so it ends one second before the next local day starts.
                $nextDay = new \DateTime($stored->modify('+1 day')->format('Y-m-d'), $timezone);
                $toDate = $nextDay->setTimestamp($nextDay->getTimestamp() - 1);
            }
        } else {
            $toDate = clone $fromDate;
            do {
                $toDate->modify('+5 years');
            } while ($toDate <= $now);
        }

        return [
            'start' => $fromDate,
            'end' => $toDate
        ];
    }

    /**
     * Retrieves the start and end date for the catalog rule that applies to the product.
     *
     * If there's no rule, or if the rule doesn't have dates, it defaults 365 days
     *
     * @see self::hasPriceByCatalogRules() - you should first check if the product has catalog rules
     *
     * @param \Magento\Catalog\Model\Product $product
     * @return false|\DateTime[]
     */
    protected function getCatalogRuleEffectiveDates($product)
    {
        /**
 * @var \DateTime $date
*/
        $date = $this->timezone->date();

        /**
 * @var \Magento\CatalogRule\Model\ResourceModel\Rule\Product\Price\Collection $catalogRuleCollection
*/
        $catalogRuleCollection = $this->catalogRuleCollectionFactory->create();
        $catalogRuleCollection->addFieldToFilter('rule_date', ['eq' => $this->date->formatDate($date, false)])
            ->addFieldToSelect(['latest_start_date', 'earliest_end_date'])
            ->addFieldToFilter('website_id', ['eq' => $this->getStore()->getWebsiteId()])
            ->addFieldToFilter('product_id', ['eq' => $product->getId()])
            ->addFieldToFilter('rule_price', ['eq' => $this->getPriceByCatalogRules()])
            ->addFieldToFilter('customer_group_id', ['eq' => \Magento\Customer\Model\Group::NOT_LOGGED_IN_ID]);

        /**
 * @var \Magento\CatalogRule\Model\Rule $rule
*/
        $rule = $catalogRuleCollection->getFirstItem();
        $timezoneCode = $this->timezone->getConfigTimezone() ?: 'UTC';
        $storeTimezone = new \DateTimeZone($timezoneCode);

        if ($rule->getData('latest_start_date')) {
            $fromDate = \DateTime::createFromFormat(
                '!Y-m-d',
                $rule->getData('latest_start_date'),
                $storeTimezone
            );
            $fromDate->setTime(1, 0);
        } else {
            $fromDate = null;
        }

        if ($rule->getData('earliest_end_date')) {
            $toDate = \DateTime::createFromFormat(
                '!Y-m-d',
                $rule->getData('earliest_end_date'),
                $storeTimezone
            );
            $toDate->setTime(1, 0);
        } else {
            $toDate = null;
        }

        if ($fromDate === null) {
            $fromDate = $date;
        }

        if ($toDate === null) {
            $toDate = clone $date;
            $toDate->add(new \DateInterval('P1Y'));
        }

        return [
            'start' => $fromDate,
            'end' => $toDate
        ];
    }

    /**
     * When computing the special price, we send the $price parameter from associated items
     *
     * @param float|null $price
     * @return mixed
     */
    protected function getPriceByCatalogRules($price = null)
    {
        if ($price === null) {
            $price = $this->product->getPrice();
        }

        return $this->productTypePrice->calculatePrice(
            $price,
            0.0,
            false,
            false,
            false,
            $this->getStore()->getWebsiteId(),
            \Magento\Customer\Model\Group::NOT_LOGGED_IN_ID,
            $this->product->getId()
        );
    }

    /**
     * Resolve the product attribute a column map entry reads.
     *
     * @param  array|string $column Column map entry, or a bare attribute code
     * @return false|\Magento\Eav\Model\Entity\Attribute\AbstractAttribute
     * @throws FeedException
     */
    public function getMapAttribute($column = [])
    {
        if (!is_array($column)) {
            $column = ['attribute' => $column];
        }

        $attributeCode = $column['attribute'];
        /** @var \Magento\Catalog\Model\ResourceModel\Product $resource Set by Product::_construct() */
        $resource = $this->product->getResource();
        $attribute = $resource->getAttribute($attributeCode);

        if ($attribute === false) {
            throw new FeedException(
                new \Magento\Framework\Phrase('Couldn\'t find attribute \'%1\'.', [$column['attribute']])
            );
        }
        return $attribute;
    }

    /**
     * Product attribute value as feed text: Yes/No for booleans, option labels for selects.
     *
     * @param  \Magento\Catalog\Model\Product                        $product
     * @param  \Magento\Eav\Model\Entity\Attribute\AbstractAttribute $attribute
     * @throws FeedException
     * @return string
     */
    public function getAttributeValue($product, $attribute)
    {
        // phpcs:ignore Magento2.PHP.LiteralNamespaces.LiteralClassUsage -- compared with the stored source_model string
        if ($attribute->getSourceModel() == 'Magento\Eav\Model\Entity\Attribute\Source\Boolean') {
            $attributeCode = $attribute->getAttributeCode();
            $value = $product->getData($attributeCode) ? 'Yes' : 'No';
        } elseif ($attribute->getFrontendInput() == "select" || $attribute->getFrontendInput() == "multiselect") {
            $value = $this->getAttributeSelectValue($product, $attribute, $this->getStore()->getId());
        } else {
            $value = $product->getData($attribute->getAttributeCode());
        }

        if (is_array($value)) {
            $value = implode(',', $value);
        } else {
            $value = (string) $value;
        }

        return $value;
    }

    /**
     * Gets option text value from product for attributes with frontend_type select.
     * Multiselect values are by default imploded with comma.
     * Uses the requested store's source labels, falling back to admin labels through the source.
     *
     * @param \Magento\Catalog\Model\Product                        $product
     * @param \Magento\Eav\Model\Entity\Attribute\AbstractAttribute $attribute
     * @param int|null                                              $storeId
     *
     * @return string
     */
    protected function getAttributeSelectValue($product, $attribute, $storeId = null)
    {
        $attrValue = $product->getData($attribute->getAttributeCode());
        if (!$attrValue) {
            return '';
        }

        if (is_array($attrValue)) {
            $attrValue = implode(',', $attrValue);
        }

        $storeId = (int)$storeId;
        $cacheKey = ['select', 'attribute', $attribute->getAttributeCode(), 'options', $storeId];
        if ($this->cache->getCache($cacheKey, false) === false) {
            $originalStoreId = $attribute->getStoreId();
            $attribute->setStoreId($storeId);
            try {
                $data = $attribute->getSource()->getAllOptions();
            } finally {
                $attribute->setStoreId($originalStoreId);
            }
            $options = [];
            foreach ($data as $item) {
                // Sources outside Magento's options table may omit the value, use null, or nest option groups.
                $value = $item['value'] ?? null;
                if ((!is_int($value) && !is_string($value)) || $value === '') {
                    continue;
                }
                $options[$value] = $item['label'] ?? '';
            }
            $this->cache->setCache($cacheKey, $this->jsonSerializer->serialize($options));
        } else {
            $options = $this->jsonSerializer->unserialize($this->cache->getCache($cacheKey, []));
        }

        // find the label(s)
        $attributeValues = explode(",", $attrValue);
        $returnArray = [];
        foreach ($attributeValues as $val) {
            if (array_key_exists($val, $options)) {
                $returnArray[] = $options[$val];
            }
        }

        return implode(', ', $returnArray);
    }

    /**
     * Value from the first matching "replace empty column" rule for the given column.
     *
     * @param array<string,mixed> $args Column map entry
     * @return mixed|string
     */
    public function mapEmptyValues($args)
    {
        $value = '';
        $column = $args['column'];
        $columnsMapReplaced = $this->hasData('columns_map_replaced') ? $this->getData('columns_map_replaced') : [];

        // Avoid infinite loop, and not process if already replaced
        if (isset($columnsMapReplaced[$column]) && array_key_exists('empty_replaced', $columnsMapReplaced[$column])) {
            return $value;
        }

        $emptyColumnsReplaceMaps = $this->feed->getConfig('filters_map_replace_empty_columns', []);
        if (is_array($emptyColumnsReplaceMaps) && count($emptyColumnsReplaceMaps) > 0) {
            usort(
                $emptyColumnsReplaceMaps,
                static fn (array $left, array $right): int => ($left['order'] ?? 0) <=> ($right['order'] ?? 0)
            );

            // Go through replacement rules and pick the one matching current column.
            foreach ($emptyColumnsReplaceMaps as $arr) {
                if ($column == $arr['column']) {
                    $columnsMapReplaced[$column]['empty_replaced'] = true;
                    $this->setData('columns_map_replaced', $columnsMapReplaced);

                    $attribute = $arr['attribute'] ?? '';
                    $static = $arr['static'] ?? null;
                    if ($static !== null && $static !== ''
                        && (!$attribute || $attribute == 'directive_static_value')
                    ) {
                        $value = $static;
                    } else {
                        $arr['attribute'] = $attribute;
                        $value = $this->getMapValue($arr);
                    }
                    // First value wins, and "0" is a value (a zero fee or quantity), not an empty cell.
                    if ($value !== null && $value !== '' && $value !== []) {
                        break;
                    }
                }
            }
        }

        return $value;
    }

    /**
     * Apply the "skip products with empty column" filters to a row.
     *
     * @param  array $row
     * @return bool False when the row has a column the feed requires to be non-empty
     */
    protected function checkEmptyColumns($row)
    {
        $skipEmptyColumn = $this->feed->getConfig('filters_skip_column_empty');

        if (is_array($skipEmptyColumn)) {
            foreach ($skipEmptyColumn as $column) {
                if (isset($row[$column]) && $row[$column] == "") {
                    $this->setSkipProduct(sprintf("by product skip rule, has %s empty.", $column));
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Generates feed row(s) based on the given product
     *
     * This is called for each Enabled & Visible (Catalog & Search) product
     *
     * @return array
     */
    public function map()
    {
        $this->beforeMap();
        try {
            $rows = $this->internalMap();
            return $this->afterMap($rows);
        } catch (\Throwable $exception) {
            // afterMap() resets the row cache only on success; a caller that skips this product goes on.
            $this->cache->setCache('row', []);
            $this->unsetData('mode_parent');
            throw $exception;
        }
    }

    /**
     * Implement product options on top of complex product variants.
     *
     * @return $this
     */
    public function beforeMap()
    {
        $this->setData('is_skipped', false);
        return $this;
    }

    /**
     * Forms product's data row. [column] => [value]
     *
     * @param bool $checkDuplicates
     * @param bool $mapAssociatedProducts Reserved for composite adapters
     * @return array
     */
    public function internalMap(bool $checkDuplicates = true, bool $mapAssociatedProducts = true): array
    {
        $rows = [];
        if ($this->isExcludedByConditions() || ($checkDuplicates && $this->isDuplicate())) {
            return $rows;
        }

        // Map current product
        $fields = [];
        $mapped = [];
        foreach ($this->feed->getColumnsMap() as $arr) {
            $this->addMappedValue($fields, $mapped, $arr['column'], $this->getMapValue($arr));
        }
        $rows[] = $fields;

        return $rows;
    }

    /**
     * Add the value of one mapping to a row.
     *
     * A column that is mapped more than once holds a list. For delimited output the list has one entry for each
     * mapping, in Columns Map order, so a mapping that returns a list, an empty list or nothing keeps its own
     * cell. XML output writes one element for each value and keeps the flat list it has always had.
     *
     * @param array<int|string,mixed> $fields Row so far, keyed by column
     * @param array<int|string,int> $mapped Mappings added so far, keyed like the row
     * @param mixed $column Column name. Feed::validate() accepts any scalar
     * @param mixed $value
     * @return void
     */
    protected function addMappedValue(array &$fields, array &$mapped, $column, $value): void
    {
        $position = $mapped[$column] ?? 0;
        $mapped[$column] = $position + 1;
        if ($position === 0) {
            $fields[$column] = $value;
            return;
        }
        if ($this->getFeed()->getConfig('output_params_format', 'delimited') === 'xml') {
            if (!isset($fields[$column])) {
                $fields[$column] = $value;
            } elseif (is_array($fields[$column])) {
                $fields[$column][] = $value;
            } else {
                $fields[$column] = [$fields[$column], $value];
            }
            return;
        }
        if ($position === 1) {
            $fields[$column] = [$fields[$column], $value];
        } else {
            $fields[$column][] = $value;
        }
    }

    /**
     * Filter the current output row without rejecting a composite product's children.
     *
     * @return bool
     */
    public function isExcludedByConditions(): bool
    {
        $product = $this->getProduct();
        if ($product === null) {
            throw new FeedException(__('Product selection requires a loaded product.'));
        }
        if (!$this->productSelection->isExcluded(
            $this->getFeed(),
            $product,
            $this->getParentAdapter()?->getProduct()
        )) {
            return false;
        }
        $this->getGenerator()->addSelectionExclusion(
            $product->getId(),
            $this->getParentAdapter()?->getProduct()?->getId()
        );
        return true;
    }

    /**
     * Checks if option is enabled and if categories match with the product
     *
     * @return bool
     */
    protected function canAddProductOptions()
    {
        $multipleRowsEnabled = $this->getFeed()->getConfig('options_mode')
            == \MageOS\ShoppingFeed\Model\Feed\Source\Product\OptionHandling::MULTIPLE_ROWS;
        if ($multipleRowsEnabled) {
            $categories = $this->getFeed()->getConfig('options_vary_categories', []);
            $matchingCategories = array_intersect($categories, $this->getProduct()->getCategoryIds());
            if (empty($categories) || (count($categories) > 0 && count($matchingCategories) > 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Run the column filters and formatters of the feed's directives over the mapped rows.
     *
     * @param array<mixed> $rows
     * @return array<mixed>
     */
    protected function filterAndFormatRows(array $rows)
    {
        $feedType = $this->feed->getData('type');
        foreach ($this->feed->getColumnsMap() as $arr) {
            $isAllowed = $this->feedTypesConfig->isAllowedDirective($feedType, $arr['attribute']);
            if (!$isAllowed) {
                continue;
            }

            $column = $arr['column'];
            $directive = $this->feedTypesConfig->getDirective($feedType, $arr['attribute']);
            $mapperData = $this->mapperFactory->getMapperData($directive, $feedType);
            $hasFilter = isset($mapperData['filter']) && $mapperData['filter'];

            if ($hasFilter) {
                $mapper = $this->mapperFactory->create($directive, $this);

                foreach ($rows as $key => &$row) {
                    $skip = $mapper->filter($row[$column]);
                    if ($skip) {
                        unset($rows[$key]);
                        $this->setSkipProduct(sprintf('filtered by column "%s"', $column));
                    }
                }
            }

            $hasFormat = $this->formatterFactory->getFormatterData($directive, $feedType) !== null;
            if ($hasFormat) {
                $formatter = $this->formatterFactory->create($directive, $this);
                foreach ($rows as &$row) {
                    $row[$column] = $formatter->setColumn($column)->run($row[$column]);
                }
            }
        }

        return $rows;
    }

    /**
     * Run additional processors, filters, formatters and empty-column checks over the mapped rows.
     *
     * @param array $rows
     * @return array
     */
    protected function afterMap(array $rows)
    {
        foreach ($this->getAdditionalProcessors() as $processor) {
            $processor->setAdapter($this);
            $rows = $processor->execute($rows);
        }

        // If we don't have any rows, they might be skipped, so don't process filters/formats/empty cells
        if (count($rows)) {
            // Format rows (add currency to prices, ...)
            $rows = $this->filterAndFormatRows($rows);
            $rows = $this->getFilter()->modifyRows($rows, (string)$this->getData('store_currency_code'));
            $rejections = $this->getFilter()->takeRejections();

            foreach ($rows as $k => $row) {
                if (isset($rejections[$k])) {
                    // Kept apart from column data, so the generator can report it and no column can mimic it.
                    $rows[$k] = new \MageOS\ShoppingFeed\Model\Output\RejectedRow($row, $rejections[$k]);
                    continue;
                }
                if (!$this->checkEmptyColumns($row)) {
                    unset($rows[$k]);
                }
            }
        }

        // Reset the row cache, leave the feed cache
        $this->cache->setCache('row', []);
        $this->unsetData('mode_parent');
        return $rows;
    }

    /**
     * Catch any undefined currency rate
     *
     * @param float $price
     * @return float
     */
    public function convertPrice($price)
    {
        try {
            return $this->getStore()
                ->getBaseCurrency()
                ->convert($price, $this->getStore()->getCurrentCurrency());
        } catch (\Exception $e) {
            return $price;
        }
    }

    /**
     * Record why the product (the adapter's own product by default) was left out of the feed.
     *
     * @param string $reason
     * @param int|string|null $productId
     * @return $this
     */
    public function setSkipProduct($reason, $productId = null)
    {
        if ($productId === null) {
            $productId = $this->getProduct()->getId();
        }

        $this->getGenerator()->addSkippedProduct($reason, $productId);
        $this->setData('is_skipped', true);

        return $this;
    }

    /**
     * Check if product is set to be skipped in the Product Edit page
     *
     * @return bool
     */
    public function isSkipped()
    {
        $product = $this->getProduct();
        if ($product->getData('mageos_shopping_feed_skip_submit') == 1) {
            $this->setSkipProduct("'Skip from Being Submitted' = 'Yes'.");
            return true;
        }

        $includeAllProducts = (bool)$this->getFeed()->getConfig('categories_include_all_products');

        if (!empty($product->getCategoryIds()) && !$includeAllProducts) {
            $collection = $this->categoryCollectionFactory->create()
                ->addIsActiveFilter()
                ->addFieldToFilter('entity_id', ['in' => $product->getCategoryIds()]);
            $count = $collection->getSize();

            if (!$count) {
                $this->setSkipProduct("categories are disabled.");
                return true;
            }
        }

        return (bool)$this->getData('is_skipped');
    }

    /**
     * Check if product was already processed (either as a standalone product or associated product of some other)
     *
     * @return bool
     */
    public function isDuplicate()
    {
        // We don't check for duplicates if this is a test mode
        if ($this->isTestMode()) {
            return false;
        }

        // Check if this is a simple product that's part of an enabled complex product
        if ($this->getFeed()->getConfig('general_complex_duplicates_check')) {
            $parent_ids = $this->getProductInComplexProduct();

            if (!empty($parent_ids)) {
                $first_parent_id = min(array_keys($parent_ids));
                $this->setSkipProduct(
                    sprintf(
                        'simple product scheduled to be processed as part of the complex product (ID: %s %s)',
                        $first_parent_id,
                        $parent_ids[$first_parent_id]
                    ),
                    $this->getProduct()->getId()
                );
                return true;
            }
        }

        /** @var \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\Collection $processLookup */
        $processLookup = $this->processCollectionFactory->create()
            ->setFeedFilter($this->getFeed())
            ->setProductFilter($this->getProduct());
        /** @var \MageOS\ShoppingFeed\Model\Generator\Process $process */
        $process = ($processLookup->count()) ? $processLookup->getFirstItem() : $this->processFactory->create();

        if ($this->hasParentAdapter()) {
            $process->setParentItemId($this->getParentAdapter()->getProduct()->getId());
        }

        if ($process->getId()) {
            if ($process->getStatus() == \MageOS\ShoppingFeed\Model\Generator\Process::STATUS_PROCESSED) {
                $this->setSkipProduct(
                    sprintf(
                        'omitted because it has been already processed%s',
                        ($process->getParentItemId() > 0
                            ? sprintf(' as part of product ID %s', $process->getParentItemId())
                            : ' as a standalone product'
                        )
                    ),
                    $this->getProduct()->getId()
                );
                return true;
            }
        } else {
            $process->setFeedId($this->getFeed()->getId())
                ->setItemId($this->getProduct()->getId());
        }
        $process->setStatus(\MageOS\ShoppingFeed\Model\Generator\Process::STATUS_PROCESSED)
            ->save();

        return false;
    }

    /**
     * Get number of total rows for this adapter
     *
     * @return int
     */
    public function getChildrenCount()
    {
        return self::DEFAULT_CHILDREN_COUNT;
    }

    /**
     * Store of the feed set on this adapter.
     *
     * @return \Magento\Store\Model\Store
     * @throws FeedException
     */
    public function getStore()
    {
        if (!$this->storeObject instanceof \Magento\Store\Model\Store) {
            throw new FeedException(
                new \Magento\Framework\Phrase('Adapter failed, feed was not set!')
            );
        }
        return $this->storeObject;
    }

    /**
     * Returns filter instance
     *
     * @return \MageOS\ShoppingFeed\Model\Product\Filter
     */
    public function getFilter()
    {
        return $this->filter;
    }

    /**
     * Feed being generated.
     *
     * @return \MageOS\ShoppingFeed\Model\Feed
     */
    public function getFeed()
    {
        return $this->feed;
    }

    /**
     * Timezone used for price effective dates.
     *
     * @return \Magento\Framework\Stdlib\DateTime\Timezone
     */
    public function getTimezone()
    {
        return $this->timezone;
    }

    /**
     * Set the feed and its store on this adapter.
     *
     * @param  \MageOS\ShoppingFeed\Model\Feed $feed
     * @return $this
     */
    public function setFeed(\MageOS\ShoppingFeed\Model\Feed $feed)
    {
        $this->storeObject = $feed->getStore();
        $this->feed = $feed;
        return $this;
    }

    /**
     * Enable test mode, which skips the duplicate-product check.
     *
     * @return $this
     */
    public function setTestMode()
    {
        $this->isTestMode = true;
        return $this;
    }

    /**
     * Whether the adapter runs in test mode.
     *
     * @return mixed
     */
    public function isTestMode()
    {
        return (bool) $this->isTestMode;
    }

    /**
     * Sets the product for this adapter
     *
     * @param  \Magento\Catalog\Model\Product $product
     * @return $this
     * @throws FeedException
     */
    public function setProduct(\Magento\Catalog\Model\Product $product)
    {
        if (!$product->getId()) {
            throw new FeedException(
                new \Magento\Framework\Phrase('Adapter can\'t be created, product is not loaded')
            );
        }
        $this->product = $product;
        return $this;
    }

    /**
     * Product being mapped.
     *
     * @return \Magento\Catalog\Model\Product|null
     */
    public function getProduct()
    {
        return $this->product;
    }

    /**
     * Row processors to run after mapping; adds the product options processor when it applies.
     *
     * @param  array $processors
     * @return array
     */
    public function getAdditionalProcessors($processors = [])
    {
        if ($this->canAddProductOptions()) {
            if ($this->option === null) {
                $this->option = $this->optionFactory->create();
            }
            array_push($processors, $this->option);
        }
        return $processors;
    }

    /**
     * Product options processor bound to this adapter, created on first use.
     *
     * @return \MageOS\ShoppingFeed\Model\Product\Processors\Option
     */
    public function getOptionProcessor()
    {
        if ($this->option === null) {
            $this->option = $this->optionFactory->create()->setAdapter($this);
        }
        return $this->option;
    }

    /**
     * Default database connection, resolved on first use.
     *
     * @return \Magento\Framework\DB\Adapter\AdapterInterface
     */
    public function getDbConnection()
    {
        if ($this->dbConnection === null) {
            $this->dbConnection = $this->getDbResource()->getConnection();
        }
        return $this->dbConnection;
    }

    /**
     * Resource connection used to resolve table names, including the store's table prefix.
     *
     * @return \Magento\Framework\App\ResourceConnection
     */
    private function getDbResource()
    {
        if ($this->dbResource === null) {
            // The object manager always returns a shared instance for a concrete class name.
            /** @var \Magento\Framework\App\ResourceConnection $resource */
            $resource = \Magento\Framework\App\ObjectManager::getInstance()
                ->get(\Magento\Framework\App\ResourceConnection::class);
            $this->dbResource = $resource;
        }
        return $this->dbResource;
    }

    /**
     * Product entity link field (row_id on staging editions, entity_id otherwise), resolved on first use.
     *
     * @return string
     */
    private function getEavLinkField()
    {
        if ($this->eavLinkField === null) {
            $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
            $metadataPool = $objectManager->get(\Magento\Framework\EntityManager\MetadataPool::class);
            $metadata = $metadataPool->getMetadata(\Magento\Catalog\Api\Data\ProductInterface::class);
            $this->eavLinkField = $metadata->getLinkField();
        }
        return $this->eavLinkField;
    }

    /**
     * ID of the product status attribute, resolved on first use.
     *
     * The parent lookup runs for every simple product, so it takes the ID from Magento's cached EAV configuration
     * instead of joining eav_attribute. That table has no index on the attribute code alone, and on Adobe Commerce
     * a second entity type (rma_item) has a "status" attribute too.
     *
     * @return int
     */
    private function getStatusAttributeId()
    {
        if ($this->statusAttributeId === null) {
            /** @var \Magento\Eav\Model\Config $eavConfig */
            $eavConfig = \Magento\Framework\App\ObjectManager::getInstance()->get(\Magento\Eav\Model\Config::class);
            $this->statusAttributeId = (int)$eavConfig
                ->getAttribute(\Magento\Catalog\Model\Product::ENTITY, 'status')
                ->getId();
        }
        return $this->statusAttributeId;
    }

    /**
     * Check if the current product is a simple product that's part of an enabled complex product
     * (configurable, bundle, or grouped) and is individually visible
     * One single-row lookup per enabled complex type, resolved through prefixed table names
     *
     * @return array
     */
    private function getProductInComplexProduct()
    {
        $complexParents = [];
        $product = $this->getProduct();

        // Complex products and simple associated products are not considered here
        if ($product->getTypeId() !== \Magento\Catalog\Model\Product\Type::TYPE_SIMPLE || $this->hasParentAdapter()) {
            return [];
        }

        // Search-only products can be processed before their parent too.
        $visibility = $product->getVisibility();
        if ($visibility == \Magento\Catalog\Model\Product\Visibility::VISIBILITY_NOT_VISIBLE) {
            return [];
        }

        $productId = $product->getId();
        try {
            $websiteId = $this->getFeed()->getStore()->getWebsite()->getId();
            $storeId = $this->getFeed()->getStoreId();
        } catch (\Exception $e) {
            return [];
        }

        // Link tables and attribute values refer to the parent's link field: row_id on Adobe Commerce, where a
        // product has a row for each staged version, and entity_id otherwise. Websites and children use entity IDs,
        // so only row_id needs the product table, for the row of the current version.
        $linkField = $this->getEavLinkField();
        $usesEntityId = $linkField === 'entity_id';
        $parentKey = $usesEntityId ? 'cpw.product_id' : 'parent.' . $linkField;
        $statusAttributeId = $this->getStatusAttributeId();
        $connection = $this->getDbConnection();
        $resource = $this->getDbResource();

        // Link table, parent column and child column for each complex type, in lookup order.
        $parentLinks = [
            'configurable' => ['catalog_product_super_link', 'parent_id', 'product_id'],
            'bundle' => ['catalog_product_bundle_selection', 'parent_product_id', 'product_id'],
            'grouped' => ['catalog_product_link', 'product_id', 'linked_product_id'],
        ];
        foreach ($parentLinks as $type => [$linkTable, $parentColumn, $childColumn]) {
            if (!$this->getFeed()->isProductTypeEnabled($type)) {
                continue;
            }
            $select = $connection->select();
            $websites = ['cpw' => $resource->getTableName('catalog_product_website')];
            if ($usesEntityId) {
                $select->from($websites, ['product_id']);
            } else {
                $select->from(['parent' => $resource->getTableName('catalog_product_entity')], ['entity_id'])
                    ->joinInner($websites, 'parent.entity_id = cpw.product_id', []);
            }
            $select->joinInner(
                ['link' => $resource->getTableName($linkTable)],
                $parentKey . ' = link.' . $parentColumn,
                []
            );
            if ($type === 'grouped') {
                $select->joinInner(
                    ['cplt' => $resource->getTableName('catalog_product_link_type')],
                    'link.link_type_id = cplt.link_type_id',
                    []
                )->where('cplt.code = ?', 'super');
            }
            // As in Magento's product collection, an existing store view value decides, else the default value.
            $statusJoin = '%1$s.' . $linkField . ' = ' . $parentKey
                . ' AND %1$s.attribute_id = %3$d AND %1$s.store_id = %2$d';
            $select->joinLeft(
                ['status_default' => $resource->getTableName('catalog_product_entity_int')],
                sprintf($statusJoin, 'status_default', 0, $statusAttributeId),
                []
            )->joinLeft(
                ['status_store' => $resource->getTableName('catalog_product_entity_int')],
                sprintf($statusJoin, 'status_store', (int)$storeId, $statusAttributeId),
                []
            )->where('link.' . $childColumn . ' = ?', $productId)
                ->where('IF(status_store.value_id > 0, status_store.value, status_default.value) = ?', 1)
                ->where('cpw.website_id = ?', $websiteId)
                ->order('cpw.product_id ASC')
                ->limit(1);
            $parentId = $connection->fetchOne($select);
            if ($parentId) {
                $complexParents[$parentId] = $type;
            }
        }

        return $complexParents;
    }
}
