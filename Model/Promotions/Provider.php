<?php

namespace MageOS\ShoppingFeed\Model\Promotions;

use MageOS\ShoppingFeed\Model\Feed\Upload;

class Provider
{
    public const MAX_PROMOTION_DAYS = 183;

    /**
     * @var \Magento\Store\Model\StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var \Magento\Framework\App\Filesystem\DirectoryList
     */
    protected $directoryList;

    /**
     * @var \Magento\Framework\Json\Helper\Data
     */
    protected $helper;

    /**
     * @var \Magento\Framework\ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * @var \Magento\Quote\Model\Quote\ItemFactory
     */
    protected $quoteItem;

    /**
     * @var Provider\Map
     */
    protected $map;

    /**
     * @var Provider\Collection
     */
    protected $promotionsCollection;

    /**
     * @var \MageOS\ShoppingFeed\Model\Feed\OutputPath
     */
    protected $outputPath;

    /**
     * @var \Magento\Framework\Filesystem\Driver\File
     */
    protected $fileDriver;

    /**
     * @var \MageOS\ShoppingFeed\Model\Feed
     */
    private $feed = null;

    /**
     * IDs of the promotions that apply to each product, by product ID.
     *
     * @var array<int|string, array<int|string, string>>
     */
    private array $promotionIds = [];

    /**
     * Included rules, loaded with the first product of a generation.
     *
     * @var \Magento\SalesRule\Model\Rule[]|null
     */
    private ?array $includedRules = null;

    /**
     * @param \Magento\Framework\Json\Helper\Data $helper no longer used, kept for subclasses
     * @param \Magento\Store\Model\StoreManagerInterface $storeManager
     * @param \Magento\Quote\Model\Quote\ItemFactory $quoteItem
     * @param \Magento\Framework\App\Filesystem\DirectoryList $directoryList no longer used, kept for subclasses
     * @param \Magento\Framework\ObjectManagerInterface $objectManager
     * @param \MageOS\ShoppingFeed\Model\Promotions\Provider\Map $map
     * @param \MageOS\ShoppingFeed\Model\Promotions\Provider\Collection $promotionsCollection
     * @param \MageOS\ShoppingFeed\Model\Feed\OutputPath $outputPath
     * @param \Magento\Framework\Filesystem\Driver\File $fileDriver
     */
    public function __construct(
        \Magento\Framework\Json\Helper\Data $helper,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        \Magento\Quote\Model\Quote\ItemFactory $quoteItem,
        \Magento\Framework\App\Filesystem\DirectoryList $directoryList,
        \Magento\Framework\ObjectManagerInterface $objectManager,
        \MageOS\ShoppingFeed\Model\Promotions\Provider\Map $map,
        \MageOS\ShoppingFeed\Model\Promotions\Provider\Collection $promotionsCollection,
        \MageOS\ShoppingFeed\Model\Feed\OutputPath $outputPath,
        \Magento\Framework\Filesystem\Driver\File $fileDriver
    ) {

        $this->helper = $helper;
        $this->directoryList = $directoryList;
        $this->storeManager = $storeManager;
        $this->quoteItem = $quoteItem;
        $this->objectManager = $objectManager;
        $this->map = $map;
        $this->promotionsCollection = $promotionsCollection;
        $this->outputPath = $outputPath;
        $this->fileDriver = $fileDriver;
    }

    /**
     * Switch to another feed and forget the promotions found for the previous one.
     *
     * @param \MageOS\ShoppingFeed\Model\Feed $feed
     * @return $this
     */
    public function setFeed(\MageOS\ShoppingFeed\Model\Feed $feed)
    {
        if ($this->feed === $feed) {
            return $this;
        }
        $this->feed = $feed;
        return $this->clearPromotionCache();
    }

    /**
     * Current feed.
     *
     * @return mixed
     */
    public function getFeed()
    {
        return $this->feed;
    }

    /**
     * Date format of promotion display dates in feed rows.
     *
     * @return string
     */
    public function getDateFormat()
    {
        return 'Y/m/d';
    }

    /**
     * Date format of cart rule from/to dates.
     *
     * @return string
     */
    public function getPromotionDateFormat()
    {
        return 'Y-m-d';
    }

    /**
     * Absolute path of the promotions file that waits for the product file of the same generation.
     *
     * A name of its own, so that it stays the same when the promotions file is renamed. No configured file can have it,
     * and neither can a partial product file, because every configured name ends in the extension of a feed.
     *
     * @return string
     */
    public function getStagedFile(): string
    {
        return sprintf(
            '%s/promotions.%d.tmp',
            $this->fileDriver->getParentDirectory($this->getPromotionFile()),
            (int)$this->getFeed()->getId()
        );
    }

    /**
     * Record the staged file in the feed, so another worker can publish it.
     *
     * @param string $hash settings the file was built from
     * @param int $rows
     * @param string $contents what was written to the file
     * @return void
     */
    public function setStaged(string $hash, int $rows, string $contents): void
    {
        $this->getFeed()->saveMessages([
            'promotion_staged' => ['hash' => $hash, 'rows' => $rows, 'contents' => hash('sha256', $contents)],
        ]);
    }

    /**
     * Whether the file that this generation will leave published was built from these settings.
     *
     * Only the file that was recorded when it was staged or published counts. A file with the current name can also
     * come from an earlier time, from a stopped run, from another feed with the same name or, with a feed of 1.3.0 or
     * earlier, have no promotions in it.
     *
     * @param string $hash
     * @return bool
     */
    public function hasFileFor(string $hash): bool
    {
        $messages = $this->getFeed()->getMessages() ?: [];
        $staged = $messages['promotion_staged'] ?? null;
        if (is_array($staged)) {
            return ($staged['hash'] ?? null) === $hash
                && $this->hasContents($this->getStagedFile(), $staged['contents'] ?? null);
        }
        $published = $messages['promotion_published'] ?? null;
        if (!is_array($published)
            || ($published['hash'] ?? null) !== $hash
            || ($published['file'] ?? null) !== $this->getConfiguredFile()
        ) {
            return false;
        }
        $contents = $published['contents'] ?? null;
        return $this->isProductFile()
            ? $contents === null
            : $this->hasContents($this->getPromotionFile(), $contents);
    }

    /**
     * Whether the feed has one name for its promotions and its products, so only the products can be published.
     *
     * @return bool
     */
    public function isProductFile(): bool
    {
        return $this->getPromotionFile() === $this->outputPath->getFeedFile($this->getFeed());
    }

    /**
     * Whether a file still has the contents that were recorded for it.
     *
     * @param string $file
     * @param string|null $checksum
     * @return bool
     */
    private function hasContents(string $file, ?string $checksum): bool
    {
        return $checksum !== null
            && $this->fileDriver->isExists($file)
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the driver can only read the whole file into memory
            && hash_file('sha256', $file) === $checksum;
    }

    /**
     * Replace the published promotions file with the staged one, which no destination has received yet.
     *
     * @return bool false when nothing was staged
     */
    public function publishStagedFile(): bool
    {
        $staged = ($this->getFeed()->getMessages() ?: [])['promotion_staged'] ?? null;
        if (!is_array($staged)) {
            return false;
        }
        $file = $this->getPromotionFile();
        $contents = $staged['contents'] ?? null;
        $versions = [];
        if ($this->isProductFile()) {
            $this->fileDriver->deleteFile($this->getStagedFile());
            // Nothing is published, so the promotions are due everywhere once they have their own name.
            $file = $contents = null;
        } else {
            $versions = $this->compareWithFirstVersion();
            $this->fileDriver->rename($this->getStagedFile(), $file);
        }
        $this->getFeed()->saveMessages($versions + [
            'promotion_staged' => null,
            'promotion_published' => [
                'hash' => $staged['hash'] ?? null,
                'file' => $this->getConfiguredFile(),
                'contents' => $contents,
            ],
            'promotion_uploaded' => [],
            'promotion_file' => $file,
            'promotion_added' => (int)($staged['rows'] ?? 0),
        ]);
        return true;
    }

    /**
     * IDs of the published promotions that differ from the first version with the same ID.
     *
     * Google may have approved that version, and then ignores changes until the promotion gets a new ID.
     *
     * @return string[]
     */
    public function getChangedPromotions(): array
    {
        $changed = ($this->getFeed()->getMessages() ?: [])['promotion_changed'] ?? null;
        return is_array($changed) ? $changed : [];
    }

    /**
     * Whether the published promotion of a rule differs from the first version with its current ID.
     *
     * @param \Magento\SalesRule\Model\Rule $rule
     * @return bool
     */
    public function isPromotionChanged(\Magento\SalesRule\Model\Rule $rule): bool
    {
        return in_array($this->map->mapPromotionId($this->getCounter(), $rule), $this->getChangedPromotions(), true);
    }

    /**
     * Saved counter that is part of every promotion ID of the feed.
     *
     * @return int
     */
    private function getCounter(): int
    {
        $config = $this->getFeed()->getConfig('promotions_provider_widget');
        return is_array($config) ? (int)($config['counter'] ?? 0) : 0;
    }

    /**
     * Compare the staged promotions with the first version published with the same ID, and remember new ones.
     *
     * @return array<string, mixed> messages to save
     */
    private function compareWithFirstVersion(): array
    {
        $counter = $this->getCounter();
        $promotions = $this->readPromotions($this->getStagedFile());
        $recorded = ($this->getFeed()->getMessages() ?: [])['promotion_first'] ?? null;
        // Up to 1.3.0 nothing was recorded, but the published file is still the one Google received.
        $first = is_array($recorded)
            ? $recorded[$counter] ?? []
            : array_intersect_key($this->readPromotions($this->getPromotionFile()), $promotions);

        return [
            // A new counter means new IDs, so what belongs to the previous one is not needed any more.
            'promotion_first' => [$counter => $first + $promotions],
            'promotion_changed' => array_keys(array_diff_assoc(array_intersect_key($promotions, $first), $first)),
        ];
    }

    /**
     * Short checksum of each promotion in a file, by promotion ID. The feed keeps them in a column of 64 KB.
     *
     * @param string $file
     * @return array<string, string>
     */
    private function readPromotions(string $file): array
    {
        $lines = $this->fileDriver->isExists($file) ? explode("\n", $this->fileDriver->fileGetContents($file)) : [];
        $promotions = [];
        foreach (array_filter(array_slice($lines, 1)) as $line) {
            $promotions[explode("\t", $line, 2)[0]] = hash('crc32b', $line);
        }
        return $promotions;
    }

    /**
     * Whether an upload destination still has to receive the published promotions file.
     *
     * A file without promotions has another hash than the saved one and is not sent.
     *
     * @param Upload $upload
     * @return bool
     */
    public function isUploadPending(Upload $upload): bool
    {
        $hash = $this->getSavedHash();
        $messages = $this->getFeed()->getMessages() ?: [];
        return $hash !== null
            && ($messages['promotion_published']['hash'] ?? null) === $hash
            && ($messages['promotion_uploaded'][(int)$upload->getId()] ?? null) !== $this->getUploadTarget($upload)
            && !$this->isProductFile()
            && $this->fileDriver->isExists($this->getPromotionFile());
    }

    /**
     * Record that an upload destination has the published promotions file.
     *
     * @param Upload $upload
     * @return void
     */
    public function setUploaded(Upload $upload): void
    {
        $uploaded = ($this->getFeed()->getMessages() ?: [])['promotion_uploaded'] ?? [];
        $uploaded[(int)$upload->getId()] = $this->getUploadTarget($upload);
        $this->getFeed()->saveMessages(['promotion_uploaded' => $uploaded]);
    }

    /**
     * Where an upload puts the promotions file, as a hash because the feed stores it.
     *
     * A new password or host key does not change the place, so neither is part of it. A new file name is published as a
     * new file, which every destination has to receive anyway.
     *
     * @param Upload $upload
     * @return string
     */
    private function getUploadTarget(Upload $upload): string
    {
        $target = [];
        foreach (['mode', 'host', 'port', 'username', 'path', 'gzip'] as $field) {
            $target[] = (string)$upload->getData($field);
        }
        return hash('sha256', implode("\n", $target));
    }

    /**
     * Folder and name of the promotions file as configured, which stay the same when a deployment moves Magento.
     *
     * @return string
     */
    private function getConfiguredFile(): string
    {
        $feed = $this->getFeed();
        return $feed->getConfig('general_feed_dir') . '/' . $feed->getConfig('file_promotion');
    }

    /**
     * Hash of the last promotion settings with at least one promotion.
     *
     * @return string|null
     */
    private function getSavedHash(): ?string
    {
        $config = $this->getFeed()->getConfig('promotions_provider_widget');
        return is_array($config) && isset($config['hash']) ? (string)$config['hash'] : null;
    }

    /**
     * Absolute path of the current feed's promotions file.
     *
     * @return string
     */
    public function getPromotionFile()
    {
        return $this->outputPath->getPromotionFile($this->getFeed());
    }

    /**
     * Compare magento collection & saved data collection.
     *
     * If saved row doesn't exists in magento collection, it should be removed!
     *
     * @return $this
     */
    public function validateGooglePromotions()
    {
        $config = $this->getFeed()->getConfig('promotions_provider_widget');
        $cartRulesIds = $this->promotionsCollection->getPromotionRules($this->getFeed())->getAllIds();

        if (is_array($config) && is_array($config['promotion'] ?? null)) {
            $promotionIds = array_keys($config['promotion']);
            $removeIds = array_diff($promotionIds, $cartRulesIds);
            if (count($removeIds) > 0) {
                foreach ($removeIds as $removeId) {
                    unset($config['promotion'][$removeId]);
                }
                $this->promotionsCollection->updatePromotionsData($this->getFeed(), $config);
            }
        }
        return $this;
    }

    /**
     * Forget which promotions apply to which products. Rules and products can change before the next generation.
     *
     * @return $this
     */
    public function clearPromotionCache()
    {
        $this->promotionIds = [];
        $this->includedRules = null;
        return $this;
    }

    /**
     * Included rules, loaded once for all products of a generation.
     *
     * @param array<int|string> $ruleIds
     * @return \Magento\SalesRule\Model\Rule[]
     */
    private function getIncludedRules(array $ruleIds): array
    {
        if ($this->includedRules === null) {
            $this->map->setProvider($this);
            $collection = $this->promotionsCollection->getPromotionRules($this->getFeed());
            $collection->addFieldToFilter('rule_id', ['in' => $ruleIds]);
            /** @var \Magento\SalesRule\Model\Rule[] $rules */
            $rules = iterator_to_array($collection, false);
            $this->includedRules = $rules;
        }
        return $this->includedRules;
    }

    /**
     * Prepare date for output
     *
     * @param string|null $promotionDate cart rule date in getPromotionDateFormat()
     * @param string|null $rowDate saved row date in getDateFormat(); takes precedence
     * @param string|false $addDaysFrom
     * @param string|false $format
     * @return string
     */
    public function prepareDate($promotionDate, $rowDate, $addDaysFrom = false, $format = false)
    {
        /** @var \Magento\Framework\Stdlib\DateTime\TimezoneInterface $timezoneObject */
        $timezoneObject = $this->objectManager->create(\Magento\Framework\Stdlib\DateTime\Timezone::class);
        $store = $this->storeManager->getStore($this->getFeed()->getStoreId());

        $timezone = $timezoneObject->getConfigTimezone(\Magento\Store\Model\ScopeInterface::SCOPE_STORE, $store);
        $timezone = new \DateTimeZone($timezone ?: 'UTC');

        $add = true;
        $date = $timezoneObject->date();

        if (!empty($rowDate)) {
            //$date = $timezoneObject->date($rowDate);
            $date =  $date->createFromFormat($this->getDateFormat(), $rowDate, $timezone);
            $add = false;
        } elseif (!empty($promotionDate)) {
            // $date = $timezoneObject->date($promotionDate);
            $date = $date->createFromFormat($this->getPromotionDateFormat(), $promotionDate, $timezone);
            $add = false;
        }
        if (!$date) {
            return '';
        }
        $date->setTime(12, 0, 0);

        if ($addDaysFrom !== false && $add === true) {
            $date = $date->createFromFormat($this->getDateFormat(), $addDaysFrom, $timezone);
            $date->add(new \DateInterval('P'.self::MAX_PROMOTION_DAYS. 'D'));
        }

        if ($format === false) {
            $format = $this->getDateFormat();
        }

        return $date->format($format);
    }

    /**
     * Ids of included promotions whose actions apply to the product.
     *
     * @param \Magento\Catalog\Model\Product $product
     * @return array
     */
    public function getPromotionIds(\Magento\Catalog\Model\Product $product)
    {
        $ids = [];
        $activeIds = [];
        $productId = $product->getId();

        if ($this->getFeed() === null) {
            return $ids;
        }

        $config = $this->getFeed()->getConfig('promotions_provider_widget');
        /**
         * If promotion is not correctly structured, we don't go any further
         * If hash is not set, the promotions weren't generated
         */
        if ($this->getFeed()->getConfig('promotions_enabled')
            && is_array($config)
            && isset($config['hash'])
            && isset($config['promotion'])
            && is_array($config['promotion'])
            && count($config['promotion']) > 0
        ) {
            foreach ($config['promotion'] as $k => $row) {
                if (!empty($row['include'])) {
                    $activeIds[] = $k;
                }
            }
            if (!$activeIds) {
                return [];
            }

            if (!isset($this->promotionIds[$productId])) {
                foreach ($this->getIncludedRules($activeIds) as $rule) {
                    /**
                     * Because the rule->validate works on different types (quote/quote_item/...)
                     * the following manipulation is needed
                     */
                    $quoteItem = $this->quoteItem->create()->setProduct($product);
                    /** @var \Magento\SalesRule\Model\Rule\Condition\Product\Combine $actions */
                    $actions = $rule->getActions();
                    if ($actions->validate($quoteItem)) {
                        $ids[$rule->getId()] = $this->map->mapPromotionId($config['counter'], $rule);
                    }
                }
                $this->promotionIds[$productId] = $ids;
            }
            $ids = $this->promotionIds[$productId];
        }

        return array_filter(
            $ids,
            function ($key) use ($activeIds) {
                return in_array($key, $activeIds);
            },
            ARRAY_FILTER_USE_KEY
        );
    }
}
