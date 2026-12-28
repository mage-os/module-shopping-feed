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

namespace MageOS\ShoppingFeed\Model\Product\Adapter\Type;

use \MageOS\ShoppingFeed\Model\Product\Adapter\AdapterInterface;

/**
 * Bundle Adapter, holds business logic between Product, Config and Mapper
 *
 * Class Bundle
 *
 */
class Bundle extends Composite implements AdapterInterface
{
    /** @var bool Whether a mapped column asked for the price of the bundle */
    private $usesPrice = false;

    /** @var bool|null Whether the price is complete; null until it is checked */
    private $isPriceComplete;

    /**
     * @inheritdoc
     */
    public function beforeMap()
    {
        if (!$this->hasData('associated_product_adapters')
            || !is_array($this->getData('associated_product_adapters'))
        ) {
            // Get associated products with this one
            $bundleProduct = $this->getProduct();
            /**
 * @var \Magento\Bundle\Model\Product\Type $bundleTypeInstance
*/
            $bundleTypeInstance = $bundleProduct->getTypeInstance();
            $associatedProductAdapters = [];

            $optionIds = $bundleTypeInstance->getOptionsIds($bundleProduct);
            if ($optionIds) {
                $bundleSelections = $bundleTypeInstance->getSelectionsCollection($optionIds, $bundleProduct);
                $bundleSelections->setFlag('has_stock_status_filter', true);
                $bundleSelections = $bundleSelections->addAttributeToSelect('*');

                $associatedProductAdapters = $this->prepareAssociatedProductAdapters($bundleSelections);
            }

            $this->setData('associated_product_adapters', $associatedProductAdapters);
        }

        return parent::beforeMap();
    }

    /**
     * @inheritdoc
     */
    public function getAssociatedProductsMode()
    {
        return $this->getFeed()->getConfig('bundle_associated_products_mode');
    }

    /**
     * @inheritdoc
     *
     * @return array<string, float|int>
     */
    public function getPrices()
    {
        $this->usesPrice = true;
        return parent::getPrices();
    }

    /**
     * Leave out the row of a bundle whose exported price would ignore a component that can be bought.
     *
     * Decided after mapping, so a feed without the price keeps the row. The storefront markup maps columns with
     * this adapter as well and never gets here.
     *
     * @return bool
     */
    protected function acceptParentRow(): bool
    {
        if (!$this->usesPrice) {
            return true;
        }
        if ($this->isPriceComplete === null) {
            $this->isPriceComplete = $this->hasCompletePrice();
            if (!$this->isPriceComplete) {
                /** @var \Magento\Catalog\Model\Product $product */
                $product = $this->product;
                $this->getGenerator()->updateCountSkip();
                $this->getGenerator()->addSkippedProduct(
                    'bundle with a component that has no price index row, so its price would be wrong. Check that its '
                    . 'components are enabled for the default store view of the website, then reindex Product Price.',
                    'SKU ' . $product->getSku()
                );
            }
        }
        return $this->isPriceComplete;
    }

    /**
     * Whether every component that can lower the price of the bundle takes part in it.
     *
     * Magento takes the cheapest component of each required option, or of all options when none is required. For a
     * dynamic price it finds them in the price index, so it does not see a component without a row there. It ignores
     * a component that is sold out, or of which there is less than the bundle needs.
     *
     * @return bool
     */
    private function hasCompletePrice(): bool
    {
        /** @var \Magento\Catalog\Model\Product $product */
        $product = $this->product;
        if ((int)$product->getPriceType() !== \Magento\Bundle\Model\Product\Price::PRICE_TYPE_DYNAMIC) {
            return true;
        }
        $required = [];
        /** @var \Magento\Bundle\Model\Product\Type $typeInstance */
        $typeInstance = $product->getTypeInstance();
        foreach ($typeInstance->getOptionsCollection($product) as $option) {
            if ($option->getRequired()) {
                $required[(int)$option->getOptionId()] = true;
            }
        }
        $groups = [];
        $productIds = [];
        foreach ($this->getData('associated_product_adapters') as $adapter) {
            $optionId = (int)$adapter->getProduct()->getData('option_id');
            if ($required === [] || isset($required[$optionId])) {
                $groups[$required === [] ? 0 : $optionId][] = $adapter;
                $productIds[] = (int)$adapter->getProduct()->getId();
            }
        }
        $state = $this->getGenerator()->getSaleablePriceIndexState(array_unique($productIds));
        if (!in_array(false, $state, true)) {
            return true;
        }
        $enoughStock = $this->getGenerator()->getSelectionIdsWithEnoughStock(
            $typeInstance->getSelectionsCollection($typeInstance->getOptionsIds($product), $product)
        );
        foreach ($groups as $adapters) {
            $lowest = [];
            foreach ([true, false] as $isIndexed) {
                foreach ($adapters as $adapter) {
                    if (($state[(int)$adapter->getProduct()->getId()] ?? null) !== $isIndexed
                        || !in_array((int)$adapter->getProduct()->getData('selection_id'), $enoughStock, true)
                    ) {
                        continue;
                    }
                    $prices = $adapter->getPrices();
                    foreach (['p_excl_tax', 'sp_excl_tax'] as $code) {
                        $price = $prices[$code] * (float)$adapter->getProduct()->getData('selection_qty');
                        if ($isIndexed) {
                            $lowest[$code] = min($lowest[$code] ?? $price, $price);
                        } elseif (!isset($lowest[$code]) || $price < $lowest[$code]) {
                            return false;
                        }
                    }
                }
            }
        }
        return true;
    }

    /**
     * @inheritdoc
     */
    protected function getProductPrices(\Magento\Catalog\Model\Product $product)
    {
        /**
 * @var \MageOS\ShoppingFeed\Model\Product\Helper\Catalog $catalogHelper
*/
        $catalogHelper = $this->catalogHelper;
        $this->usesPrice = true;

        $prices = [];
        /** @var \Magento\Bundle\Pricing\Price\RegularPriceInterface $regularPriceModel Bundle price pool */
        $regularPriceModel = $product->getPriceInfo()->getPrice('regular_price');
        $price = $regularPriceModel->getMinimalPrice()->getValue();
        $catalogRulesPrice = $this->getPriceByCatalogRules($price);
        $price = $catalogRulesPrice ? min($catalogRulesPrice, $price) : $price;
        $convertedPrice = $this->convertPrice($price);
        $prices['p_excl_tax'] = $catalogHelper->getTaxPrice($product, $convertedPrice);
        $prices['p_incl_tax'] = $catalogHelper->getTaxPrice($product, $convertedPrice, true);

        /** @var \Magento\Bundle\Pricing\Price\FinalPriceInterface $finalPriceModel Bundle price pool */
        $finalPriceModel = $product->getPriceInfo()->getPrice('final_price');
        $finalPrice = $finalPriceModel->getMinimalPrice()->getValue();
        $catalogRulesPrice = $this->getPriceByCatalogRules($finalPrice);
        $finalPrice = $catalogRulesPrice ? min($catalogRulesPrice, $finalPrice) : $finalPrice;
        $convertedFinalPrice = $this->convertPrice($finalPrice);
        $prices['sp_excl_tax'] = $catalogHelper->getTaxPrice($product, $convertedFinalPrice);
        $prices['sp_incl_tax'] = $catalogHelper->getTaxPrice($product, $convertedFinalPrice, true);

        return $prices;
    }

    /**
     * Whether the bundle sells below its regular price (catalog rule, MSRP or dated special price).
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
            $prices = $this->getProductPrices($product);
            $specialPrice = $prices['sp_incl_tax'];
            $price = $prices['p_incl_tax'];
            $locale = $this->localeResolver->getLocale();

            if ($specialPrice > 0 && $specialPrice < $price) {
                $cDate = $this->timezone->date(null, $locale);
                $dates = $this->getSpecialPriceEffectiveDates($product, false);
                $start = $dates['start'];
                $end = $dates['end'];

                if ($start <= $cDate && $end >= $cDate) {
                    $has = true;
                }
            }
        }

        return $has;
    }

    /**
     * Creates an array of current configurable attributes/values
     *
     * @param  \Magento\Catalog\Model\Product $product
     * @return array
     */
    public function getUrlOptions(\Magento\Catalog\Model\Product $product)
    {
        return [];
    }
}
