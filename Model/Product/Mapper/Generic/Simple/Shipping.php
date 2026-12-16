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

namespace MageOS\ShoppingFeed\Model\Product\Mapper\Generic\Simple;

use MageOS\ShoppingFeed\Model\Generator\Cache;
use \MageOS\ShoppingFeed\Model\Product\Mapper\MapperAbstract;

/**
 * Fetches shipping values from:
 * 1. Cache Class
 * 2. Cache/Shipping DB table
 * 3. Calculates the values and saves them in DB & Class cache
 *
 * Class Shipping
 *
 */
class Shipping extends MapperAbstract
{
    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\Cache\ShippingProvider
     */
    protected $shippingProvider;

    /**
     * @var Cache
     */
    protected $cache;

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * Shipping mapper constructor.
     *
     * @param Cache $cache
     * @param \MageOS\ShoppingFeed\Model\Generator\Cache\ShippingProvider $shippingProvider
     * @param \MageOS\ShoppingFeed\Model\Logger $logger
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        Cache $cache,
        \MageOS\ShoppingFeed\Model\Generator\Cache\ShippingProvider $shippingProvider,
        \MageOS\ShoppingFeed\Model\Logger $logger,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
    ) {

        $this->shippingProvider = $shippingProvider;
        $this->cache = $cache;
        $this->scopeConfig = $scopeConfig;

        parent::__construct($logger);
    }

    /**
     * Shipping value from the class cache, the persistent shipping cache, or freshly computed rates.
     *
     * @param  array $params
     * @return string|\MageOS\ShoppingFeed\Model\Output\MappedValue
     */
    public function map(array $params = [])
    {
        $allowedCountries = $this->getAdapter()->getFeed()->getConfig('shipping_country');
        if (!is_array($allowedCountries)) {
            return '';
        }

        $allowedCountries = array_filter($allowedCountries);
        if (count($allowedCountries) == 0) {
            return '';
        }

        $xml = $this->getAdapter()->getFeed()->getConfig('output_params_format', 'delimited') === 'xml';
        // Separate formats so switching a feed cannot reuse a flattened XML value.
        $format = $xml ? 'xml-v1' : 'delimited';
        // The class cache is shared by every generation in the process, so key it by the current run:
        // a value cached for one feed must not answer for another feed or a later preview.
        $run = $this->generationKey();
        $cacheKey = ['shipping', 'map', 'product', 'rate', $run, $this->getAdapter()->getProduct()->getId(), $format];
        $value = $this->cache->getCache($cacheKey, false);
        if ($value !== false && $value !== null) {
            return $value;
        }

        // product persistent cache
        $scheduledCurrencyUpdateEnabled = $this->scopeConfig->getValue(
            \Magento\Directory\Model\Observer::IMPORT_ENABLE,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );
        $useShippingCache = $this->getAdapter()->getFeed()->getConfig('shipping_cache_enabled')
            && !$scheduledCurrencyUpdateEnabled;
        $cacheTtl = $useShippingCache ? $this->getAdapter()->getFeed()->getConfig('shipping_ttl') : 0;

        $this->shippingProvider->prepareCache($this->getAdapter(), $this->getAdapter()->getProduct(), $cacheTtl);
        $stored = $this->shippingProvider->getCache();
        $value = $stored;
        // Old flattened entries are recomputed for XML. The marker is impossible in a country code.
        $marker = 'xml-shipping-v1:';
        $encoded = is_string($stored) && str_starts_with($stored, $marker);
        if ($encoded && $xml) {
            $data = json_decode(substr($stored, strlen($marker)), true);
            if (!is_array($data) || !isset($data['values'], $data['text'])) {
                $value = false;
            } elseif ($data['values'] === []) {
                // An empty result is cached too, so products without rates are not recomputed every run.
                $value = (string)$data['text'];
            } else {
                $value = new \MageOS\ShoppingFeed\Model\Output\MappedValue($data['values'], $data['text']);
            }
        } elseif ($xml || $encoded) {
            $value = false;
        }
        if ($value !== false) {
            // A hit must not be written back: that renewed its age, so a feed generated more often than
            // the cache lifetime kept a stale rate (or a stale empty result) forever.
            $this->cache->setCache($cacheKey, $value);
            return $value;
        }

        try {
            $shipping = $this->shippingProvider->getShipping($this->getAdapter());

            // price_weight cache
            $weight = $shipping->getProductWeight($this->getAdapter()->getProduct());
            $price = $this->getAdapter()->getProduct()->getPrice();
            $secondCacheKey = ['shipping', 'map', 'price_weight', 'rate', $run, $weight, $price, $format];
            if (($value = $this->cache->getCache($secondCacheKey, false)) === false) {
                $request = $shipping->setRequest($this->getAdapter()->getProduct());
                $shipping->collectRates($request);
                $value = $xml ? $shipping->getStructuredValue() : $shipping->getFormatedValue();
            }

            $this->cache->setCache($secondCacheKey, $value);
            $stored = $value;
            if ($xml) {
                $stored = $marker . json_encode([
                    'values' => $value instanceof \MageOS\ShoppingFeed\Model\Output\MappedValue ? $value->values : [],
                    'text' => (string)$value,
                ], JSON_THROW_ON_ERROR);
            }
            $this->shippingProvider->setCache($stored);
            $this->cache->setCache($cacheKey, $value);
            return $value;
        } catch (\Exception $e) {
            $this->getAdapter()->getLogger()->error(
                sprintf(
                    'ERROR when computing shipping value for product id %s: %s',
                    $this->getAdapter()->getProduct()->getId(),
                    $e->getMessage()
                )
            );
            return '';
        }
    }

    /**
     * Identify the current generation; Generator::run() sets a new ID for every run, including previews.
     *
     * @return string
     */
    private function generationKey(): string
    {
        $feed = $this->getAdapter()->getFeed();
        $run = $feed->getData('generation_run_id');
        return is_string($run) && $run !== '' ? $run : 'feed-' . (string)$feed->getId();
    }
}
