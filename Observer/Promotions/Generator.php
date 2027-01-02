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

namespace MageOS\ShoppingFeed\Observer\Promotions;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;

class Generator implements ObserverInterface
{
    /**
     * @var \Magento\Framework\Json\Helper\Data
     */
    protected $helper;

    /**
     * @var \Magento\SalesRule\Model\RuleFactory
     */
    protected $ruleFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Promotions\Provider
     */
    protected $provider;

    /**
     * @var \MageOS\ShoppingFeed\Model\Promotions\Provider\Map
     */
    protected $map;

    /**
     * @var \MageOS\ShoppingFeed\Model\Promotions\Provider\Collection
     */
    protected $promotionsCollection;

    /**
     * @var \Magento\Framework\Filesystem\Driver\File
     */
    protected $fileDriver;

    /**
     * @param \Magento\Framework\Json\Helper\Data $helper
     * @param \MageOS\ShoppingFeed\Model\Promotions\Provider $provider
     * @param \MageOS\ShoppingFeed\Model\Promotions\Provider\Map $map
     * @param \MageOS\ShoppingFeed\Model\Promotions\Provider\Collection $promotionsCollection
     * @param \Magento\SalesRule\Model\RuleFactory $ruleFactory
     * @param \Magento\Framework\Filesystem\Driver\File $fileDriver
     */
    public function __construct(
        \Magento\Framework\Json\Helper\Data $helper,
        \MageOS\ShoppingFeed\Model\Promotions\Provider $provider,
        \MageOS\ShoppingFeed\Model\Promotions\Provider\Map $map,
        \MageOS\ShoppingFeed\Model\Promotions\Provider\Collection $promotionsCollection,
        \Magento\SalesRule\Model\RuleFactory $ruleFactory,
        \Magento\Framework\Filesystem\Driver\File $fileDriver
    ) {

        $this->helper = $helper;
        $this->provider = $provider;
        $this->map = $map;
        $this->ruleFactory = $ruleFactory;
        $this->promotionsCollection = $promotionsCollection;
        $this->fileDriver = $fileDriver;
    }

    /**
     * Stage the Google promotions file for the feed when its promotion data changed
     *
     * The Publisher observer publishes it with the product file of the same generation.
     *
     * @param EventObserver $observer
     * @return $this
     */
    public function execute(EventObserver $observer)
    {
        // Every run reads the rules and products as they are now, and so does a preview.
        $this->provider->clearPromotionCache();

        /** @var \MageOS\ShoppingFeed\Model\Generator $generator */
        $generator = $observer->getEvent()->getData('generator');
        if ($generator->isTestMode()) {
            return $this;
        }

        $feed = $observer->getEvent()->getData('feed');
        $generator->getLogger()->info(sprintf('START GOOGLE_PROMOTIONS FEED #%s', $feed->getId()));
        if (!$feed->getConfig('promotions_enabled')) {
            $generator->getLogger()->info('Promotions disabled!');
            return $this;
        }

        // Adjust promotions data to cart rules data.
        $this->provider->setFeed($feed);
        $this->provider->validateGooglePromotions();

        $config = $feed->getConfig('promotions_provider_widget');
        $config = is_array($config) ? $config : [];
        $promotion = is_array($config['promotion'] ?? null) ? $config['promotion'] : [];
        $counter = (int) ($config['counter'] ?? 0);
        $file = $this->provider->getPromotionFile();

        $this->map->setProvider($this->provider);
        $fileLines = [$this->createFeedHeader()];
        foreach ($promotion as $key => $row) {
            if (is_array($row) && !empty($row['include'])) {
                /** @var \Magento\SalesRule\Model\Rule $rule */
                $rule = $this->ruleFactory->create()->load($key);
                $fileLines[] = $this->createFeedLine($counter, $rule, $this->map, $row);
            }
        }

        $fileOutput = '';
        foreach ($fileLines as $line) {
            $fileOutput .= implode("\t", $line) . "\n";
        }

        // A cart price rule can change while the settings of the feed stay the same, so the output counts as well.
        $hash = hash('sha256', $counter . $this->helper->jsonEncode($promotion) . $fileOutput);

        if (!isset($config['hash']) || $config['hash'] != $hash || !$this->provider->hasFileFor($hash)) {
            $this->writePromotionFile($this->provider->getStagedFile(), $fileOutput);

            // The output always contains the header line, so exclude it from the count.
            $linesCount = count($fileLines) - 1;
            // Before the hash: a run that stops in between builds the file again.
            $this->provider->setStaged($hash, $linesCount, $fileOutput);
            if ($linesCount) {
                // Save the new hash so we don't regenerate the feed if no changes were made.
                $config['hash'] = $hash;
                $feed = $this->promotionsCollection->updatePromotionsData($feed, $config);
                // Update the provider feed to take new config
                $this->provider->setFeed($feed);
            }

            $generator->getLogger()->info(sprintf('Added %d lines | for %s', $linesCount, $file));
        } else {
            $generator->getLogger()->info(sprintf('No changes | in %s', $file));
        }
        return $this;
    }

    /**
     * Replace a promotions file only after the complete new file has been written.
     *
     * @param string $file
     * @param string $contents
     * @return void
     */
    protected function writePromotionFile($file, $contents)
    {
        $temporaryFile = $file . '.tmp';
        if ($this->fileDriver->isExists($temporaryFile)) {
            $this->fileDriver->deleteFile($temporaryFile);
        }

        try {
            $this->fileDriver->filePutContents($temporaryFile, $contents);
            $this->fileDriver->rename($temporaryFile, $file);
        } catch (\Throwable $exception) {
            if ($this->fileDriver->isExists($temporaryFile)) {
                $this->fileDriver->deleteFile($temporaryFile);
            }
            throw $exception;
        }
    }

    /**
     * Creates feed header
     *
     * @return array
     */
    protected function createFeedHeader()
    {
        return [
            'promotion_id',
            'product_applicability',
            'long_title',
            'promotion_effective_dates',
            'promotion_display_dates',
            'redemption_channel',
            'promotion_destination',
            'promotion_destination',
            'offer_type',
            'generic_redemption_code',
            'minimum_purchase_amount'
        ];
    }

    /**
     * Create feed line
     *
     * @param int $counter
     * @param \Magento\SalesRule\Model\Rule $rule
     * @param \MageOS\ShoppingFeed\Model\Promotions\Provider\Map $map
     * @param array $row
     * @return array
     */
    protected function createFeedLine($counter, \Magento\SalesRule\Model\Rule $rule, $map, $row = [])
    {
        return [
            $map->mapPromotionId($counter, $rule),
            $map->mapProductApplicability($rule),
            trim(preg_replace('/[\t\r\n ]+/', ' ', (string)($row['title'] ?? $rule->getName()))),
            $map->mapEffectiveDates($row),
            $map->mapDisplayDates($row),
            'online',
            'shopping_ads',
            'free_listings',
            $map->mapOfferType($rule),
            $map->mapGenericRedemptionCode($rule),
            $map->mapMinimumPurchaseAmount($rule)
        ];
    }
}
