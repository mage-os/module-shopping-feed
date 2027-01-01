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
 * @author    RocketWeb
 */

namespace MageOS\ShoppingFeed\Model;

use Magento\Framework\DataObject;
use MageOS\ShoppingFeed\Model\Exception as FeedException;
use MageOS\ShoppingFeed\Model\Product\Adapter\AdapterFactory;
use MageOS\ShoppingFeed\Model\Product\CollectionProvider;

class Generator extends DataObject
{
    public const XML_LOG_LEVEL = 'mageos_shopping_feed/log/level';
    public const XML_LOG_ROTATE = 'mageos_shopping_feed/log/rotate';
    public const XML_LOG_PROGRESS = 'mageos_shopping_feed/log/progress_every';
    public const UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * Path of the file a generation writes before it is complete, from the feed file and the feed ID.
     *
     * Feeds can be configured with the same file, so the ID keeps their unfinished output apart.
     */
    public const PARTIAL_FILE = '%s.%d.tmp';

    /**
     * @var AdapterFactory
     */
    protected $adapterFactory;

    /**
     * @var Generator\Batch|null
     */
    protected $batch;

    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\Cache
     */
    protected $cache;

    /**
     * @var int
     */
    protected $countProductsExported = 0;

    /**
     * @var int
     */
    protected $countProductsSkipped = 0;

    /**
     * Number of products processed, including earlier batches
     *
     * @var int
     */
    protected $currentIteration = 0;

    /**
     * Skipped product ids keyed by skip reason, logged with the next progress line
     *
     * @var array<string,array<int,int|string|null>>
     */
    protected $skippedData = [];

    /** @var array<string, true> Selection exclusions in the current collection product. */
    private array $selectionExclusions = [];

    /**
     * @var \Magento\Catalog\Model\ResourceModel\Product\Collection|null
     */
    protected $collection;

    /**
     * @var CollectionProvider
     */
    protected $collectionProvider;

    /**
     * @var \Magento\Framework\Stdlib\DateTime\TimezoneInterface
     */
    protected $dateTime;

    /**
     * @var \Magento\Framework\Filesystem\Driver\File
     */
    protected $fileDriver;

    /**
     * @var Feed
     */
    protected $feed;

    /** @var Output\Xml|null */
    private ?Output\Xml $xmlWriter = null;

    /**
     * Output columns of this generation: in Columns Map order, and with the id column moved last.
     *
     * @var array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}|null
     */
    private ?array $outputColumns = null;

    /** @var \MageOS\ShoppingFeed\Model\Feed\Validation\MetaCatalog */
    private $metaCatalogValidator;

    /** @var \MageOS\ShoppingFeed\Model\Feed\Validation\MicrosoftMerchantCenter */
    private $microsoftMerchantCenterValidator;

    /** @var \MageOS\ShoppingFeed\Model\Feed\Validation\TikTokCatalog */
    private $tikTokCatalogValidator;

    /** @var \MageOS\ShoppingFeed\Model\Feed\Validation\PinterestCatalog */
    private $pinterestCatalogValidator;

    /** @var \MageOS\ShoppingFeed\Model\Feed\Validation\OpenAiGoogleCompatible */
    private $openAiGoogleCompatibleValidator;

    /**
     * @var \Magento\Framework\Model\ResourceModel\Iterator
     */
    protected $iterator;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var Generator\Memory
     */
    protected $memory;

    /**
     * @var \Magento\Catalog\Model\ProductFactory
     */
    protected $productFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Uploader\UploaderFactory
     */
    protected $uploaderFactory;

    /**
     * @var \MageOS\ShoppingFeed\Model\Uploader\GzipCompressor
     */
    protected $gzipCompressor;

    /**
     * @var \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\CollectionFactory
     */
    protected $processCollectionFactory;

    /**
     * @var string|null
     */
    protected $testSku = null;

    /**
     * @var array
     */
    protected $testOutput = [];

    /**
     * @var Generator\Queue|null
     */
    protected $queue;

    /**
     * @var Feed\ScheduleFactory
     */
    protected $scheduleFactory;

    /**
     * @var \Magento\Framework\Event\ManagerInterface
     */
    protected $eventManager;

    /**
     * @var \Magento\Framework\App\Filesystem\DirectoryList
     */
    protected $directoryList;

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var \MageOS\ShoppingFeed\Model\Feed\OutputPath
     */
    protected $outputPath;

    /** @var Logger\Rotator */
    private $logRotator;

    /**
     * Generator constructor.
     *
     * @param \Magento\Framework\Event\ManagerInterface $eventManager
     * @param \Magento\Catalog\Model\ProductFactory $productFactory
     * @param \MageOS\ShoppingFeed\Model\Uploader\UploaderFactory $uploaderFactory
     * @param \Magento\Framework\Filesystem\Driver\File $fileDriver
     * @param \Magento\Framework\Model\ResourceModel\Iterator $iterator
     * @param Generator\Cache $cache
     * @param \Magento\Framework\Stdlib\DateTime\TimezoneInterface $dateTime
     * @param CollectionProvider $collectionProvider
     * @param Logger $logger
     * @param AdapterFactory $adapterFactory
     * @param Generator\Batch $batch
     * @param Generator\Memory $memory
     * @param \MageOS\ShoppingFeed\Model\Uploader\GzipCompressor $gzipCompressor
     * @param \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\CollectionFactory $processCollectionFactory
     * @param Feed $feed
     * @param Feed\ScheduleFactory $scheduleFactory
     * @param \Magento\Framework\App\Filesystem\DirectoryList $directoryList
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     * @param Feed\OutputPath $outputPath
     * @param Feed\Validation\MetaCatalog $metaCatalogValidator
     * @param Feed\Validation\MicrosoftMerchantCenter $microsoftMerchantCenterValidator
     * @param Feed\Validation\TikTokCatalog $tikTokCatalogValidator
     * @param Feed\Validation\PinterestCatalog $pinterestCatalogValidator
     * @param Feed\Validation\OpenAiGoogleCompatible $openAiGoogleCompatibleValidator
     * @param Logger\Rotator $logRotator
     * @param \MageOS\ShoppingFeed\Model\ProductSelection\Selection $productSelection
     * @param Generator\Queue|null $queue
     * @param string|null $testSku
     * @param array $data
     */
    public function __construct(
        \Magento\Framework\Event\ManagerInterface $eventManager,
        \Magento\Catalog\Model\ProductFactory $productFactory,
        \MageOS\ShoppingFeed\Model\Uploader\UploaderFactory $uploaderFactory,
        \Magento\Framework\Filesystem\Driver\File $fileDriver,
        \Magento\Framework\Model\ResourceModel\Iterator $iterator,
        \MageOS\ShoppingFeed\Model\Generator\Cache $cache,
        \Magento\Framework\Stdlib\DateTime\TimezoneInterface $dateTime,
        \MageOS\ShoppingFeed\Model\Product\CollectionProvider $collectionProvider,
        \MageOS\ShoppingFeed\Model\Logger $logger,
        \MageOS\ShoppingFeed\Model\Product\Adapter\AdapterFactory $adapterFactory,
        \MageOS\ShoppingFeed\Model\Generator\Batch $batch,
        \MageOS\ShoppingFeed\Model\Generator\Memory $memory,
        \MageOS\ShoppingFeed\Model\Uploader\GzipCompressor $gzipCompressor,
        \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\CollectionFactory $processCollectionFactory,
        \MageOS\ShoppingFeed\Model\Feed $feed,
        \MageOS\ShoppingFeed\Model\Feed\ScheduleFactory $scheduleFactory,
        \Magento\Framework\App\Filesystem\DirectoryList $directoryList,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig,
        \MageOS\ShoppingFeed\Model\Feed\OutputPath $outputPath,
        \MageOS\ShoppingFeed\Model\Feed\Validation\MetaCatalog $metaCatalogValidator,
        \MageOS\ShoppingFeed\Model\Feed\Validation\MicrosoftMerchantCenter $microsoftMerchantCenterValidator,
        \MageOS\ShoppingFeed\Model\Feed\Validation\TikTokCatalog $tikTokCatalogValidator,
        \MageOS\ShoppingFeed\Model\Feed\Validation\PinterestCatalog $pinterestCatalogValidator,
        \MageOS\ShoppingFeed\Model\Feed\Validation\OpenAiGoogleCompatible $openAiGoogleCompatibleValidator,
        \MageOS\ShoppingFeed\Model\Logger\Rotator $logRotator,
        private \MageOS\ShoppingFeed\Model\ProductSelection\Selection $productSelection,
        ?\MageOS\ShoppingFeed\Model\Generator\Queue $queue = null,
        $testSku = null,
        $data = []
    ) {

        $this->eventManager = $eventManager;
        $this->adapterFactory = $adapterFactory;
        $this->batch = $batch;
        $this->cache = $cache;
        $this->collectionProvider = $collectionProvider;
        $this->dateTime = $dateTime;
        $this->feed = $feed;
        $this->fileDriver = $fileDriver;
        $this->iterator = $iterator;
        $this->logger = $logger;
        $this->memory = $memory;
        $this->gzipCompressor = $gzipCompressor;
        $this->processCollectionFactory = $processCollectionFactory;
        $this->productFactory = $productFactory;
        $this->uploaderFactory = $uploaderFactory;
        $this->setTestSku($testSku);
        $this->queue = $queue;
        $this->directoryList = $directoryList;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- is_null() kept: "=== null" changes the baselined PHPStan always-false finding
        if ($queue !== null && !is_null($queue->getBatch())) {
            $this->batch = $queue->getBatch();
            $this->currentIteration = $this->batch->getOffset();
            if ($this->batch->isEnabled() && $this->batch->getOffset() > 0) {
                // A checkpoint without counts restarts in prepareBatchResume().
                $this->countProductsExported = (int)$this->batch->getData('exported');
                $this->countProductsSkipped = (int)$this->batch->getData('skipped');
            }
        }
        $this->scheduleFactory = $scheduleFactory;
        $this->scopeConfig = $scopeConfig;
        $this->outputPath = $outputPath;
        $this->logRotator = $logRotator;
        $this->metaCatalogValidator = $metaCatalogValidator;
        $this->microsoftMerchantCenterValidator = $microsoftMerchantCenterValidator;
        $this->tikTokCatalogValidator = $tikTokCatalogValidator;
        $this->pinterestCatalogValidator = $pinterestCatalogValidator;
        $this->openAiGoogleCompatibleValidator = $openAiGoogleCompatibleValidator;

        parent::__construct($data);
    }

    /**
     * Generate the feed file (or test output) for the feed, or the current batch of it.
     *
     * @return $this
     */
    public function run()
    {
        if (!$this->feed->getId()) {
            throw new FeedException(
                new \Magento\Framework\Phrase('Generator must be created using existing feed - no Feed Id found!')
            );
        }

        // Marks one generation (a batch counts as one) so compiled modifiers and validated rules held by
        // shared services are rebuilt from the current configuration, even when the feed object is reused.
        $this->feed->setData('generation_run_id', bin2hex(random_bytes(8)));
        // The class cache is shared by every generation in the process. Values such as the shipping
        // calculator, origin and weights belong to one feed and store, so start each run empty.
        $this->cache->reset();

        // Bind the shared logger before validation or events can fail. Each run owns its feed log file:
        // a preview keeps only its memory handler and the console handler of a CLI SKU test, any other
        // run drops the previous feed's file handler and keeps the rest, such as that console handler.
        $this->unsetData('feed_log_file');
        $testMode = $this->isTestMode();
        $keptHandlers = array_filter(
            $this->logger->getHandlers(),
            static fn ($handler) => $testMode
                ? $handler instanceof Logger\Handler\MemoryStream || $handler instanceof Logger\Handler\Console
                : !$handler instanceof \Magento\Framework\Logger\Handler\Base
        );
        $this->logger->resetHandler();
        // pushHandler() prepends, so push in reverse to keep the original order.
        foreach (array_reverse($keptHandlers) as $handler) {
            $this->logger->pushHandler($handler);
        }
        $logger = $this->getLogger();
        try {
            $this->productSelection->beginRun($this->feed->getData(
                'config',
                \MageOS\ShoppingFeed\Model\ProductSelection\Selection::CONFIG_KEY
            ));
        } catch (\Magento\Framework\Exception\LocalizedException $exception) {
            $logger->error($exception->getMessage());
            $this->updateStatus(\MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_ERROR);
            throw $exception;
        }

        $this->eventManager->dispatch(
            sprintf('mageos_shopping_feed_before_generate_%s', $this->feed->getData('type')),
            [
            'generator' => $this,
            'feed' => $this->feed
            ]
        );

        $time = $this->dateTime->date()->getTimestamp();
        $this->setData('started_at', $time);
        $this->memory->setStartUsage();
        $this->updateStatus(\MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_PROCESSING);

        // Log rotate
        $logger = $this->getLogger();
        $logFile = $this->directoryList->getRoot(). $this->getData('feed_log_file');
        $rotateKb = $this->scopeConfig->getValue(self::XML_LOG_ROTATE);
        $rotateKb = is_numeric($rotateKb) && (float)$rotateKb > 0 && is_finite((float)$rotateKb)
            ? (float)$rotateKb : 512;
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- log rotation keeps native false-on-error semantics; the driver throws
        if (is_file($logFile) && filesize($logFile) > 1024 * $rotateKb) {
            try {
                $this->logRotator->rotate($logFile);
            } catch (\RuntimeException $exception) {
                $logger->warning('Feed log rotation failed; the original log was retained.');
            }
        }

        $logger->notice(sprintf('START %s FEED #%s', strtoupper($this->feed->getType()), $this->feed->getId()));
        $this->prepareBatchResume();

        // Run any custom pre-generation processes
        //$this->runPreHook();

        /**
 * @var \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
*/
        $collection = $this->getCollection();
        if (!$this->isTestMode() && (!$this->batch->isEnabled() || $this->batch->isNew())) {
            /**
 * @var \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Process\Collection $processCollection
*/
            $processCollection = $this->processCollectionFactory->create();
            $processCollection->truncate($this->feed);
            $this->writeFeed($this->getHeader(), false);
        }

        $this->iterator->walk(
            $collection->getSelect(),
            [[$this, 'processProductCallback']]
        );
        $this->logSkippedProducts();

        $addedItems = $this->currentIteration;
        if ($this->batch->isEnabled()) {
            $addedItems = $addedItems - (int)$this->batch->getOffset();
        }

        if (!$this->isTestMode() && $this->isXmlOutput() && $this->batch !== null
            && (!$this->batch->isEnabled() || $this->getTotalItems() <= $this->currentIteration)
        ) {
            $this->fileDriver->fileWrite($this->getTemporaryHandle(), $this->getXmlWriter()->footer());
        }
        $this->closeTemporaryHandle()
            ->copyDataFromTemporaryFeedFile();

        if (!$this->isTestMode()) {
            $this->getLogger()->debug("---------------------------------------------------------------------");
            $this->getLogger()->notice(
                sprintf(
                    'Processed %d products (%s/%s) | Added %d rows, %d skipped | for file %s',
                    $addedItems,
                    $this->currentIteration,
                    $this->getTotalItems(),
                    $this->getCountProductsExported(),
                    $this->getCountProductsSkipped(),
                    $this->getFeedFile(false)
                )
            );
        }

        $t = round($this->dateTime->date()->getTimestamp() - $time);
        $c = $t/60;
        $h = $t/3600;
        $m = (int)$c%60;
        $s = (int)$t%60;
        $this->getLogger()->notice(
            sprintf(
                'FINISHED | MEMORY USAGE: %s | TIME SPENT: %s',
                $this->memory->format(true),
                sprintf('%02d:%02d:%02d', $h, $m, $s)
            )
        );
        return $this;
    }

    /**
     * Iterator callback: add one product row to the feed; switches to batch mode near PHP limits.
     *
     * @param array<string,mixed> $args iterator arguments; "row" holds the product row
     * @throws Generator\PausedException when PHP limits are close and the queue holds the checkpoint
     * @throws FeedException when PHP limits are close and nothing can resume the generation
     */
    public function processProductCallback($args)
    {
        $this->selectionExclusions = [];
        $row = $args['row'];

        // Skip if product type is not enabled
        if (!$this->feed->isProductTypeEnabled($row['type_id'])) {
            // The batch offset counts collection rows, so a rejected row must advance it too.
            $this->currentIteration++;
            return false;
        }

        $this->getLogger()->debug(
            sprintf(
                '%s | adding product - SKU #%s, ID %s',
                $this->memory->format(),
                $row['sku'],
                $row['entity_id']
            )
        );

        // Prepare product and map object
        try {
            $product = $this->productFactory->create()
                ->setStoreId($this->feed->getStoreId())
                ->load($row['entity_id']);
        } catch (\Exception $e) {
            $this->logger->error(sprintf('Product ID %s - %s', $row['entity_id'], $e->getMessage()));
            $this->currentIteration++;
            return;
        }

        $adapter = $this->adapterFactory->create($product, $this->feed, false);

        if ($adapter === false) {
            $this->updateCountSkip();

            $this->getLogger()->warning(
                sprintf(
                    'Adapter creation failed for type "%s", SKU #%s.',
                    $row['type_id'],
                    $row['sku']
                )
            );
        } else {
            $adapter->setData('generator', $this);
            $this->addProductToFeed($adapter);
        }
        $this->currentIteration++;
        $this->logProgress();

        if ($this->memory->isCloseToPhpLimit($this->getData('started_at'))) {
            // Automatically swicth to batch mode
            $newLimit = $this->currentIteration - $this->batch->getOffset();

            if (!$this->batch->isEnabled()) {
                $this->getLogger()->warning('Automatic switch to batch mode.');

                // Manual feeds may have no schedules; their queue still stores the checkpoint.
                $schedules = $this->feed->getSchedules();
                if (!empty($schedules[0]['id'])) {
                    $schedules[0]['batch_mode'] = 1;
                    $schedules[0]['batch_limit'] = $newLimit;
                    $schedule = $this->scheduleFactory->create()->load($schedules[0]['id']);
                    $schedule->setData($schedules[0]);
                    $schedule->save();
                }

                // Persist batch state, will be saved in the queue messages
                $this->batch->setData(
                    ['offset' => $this->currentIteration,
                    'limit' => $newLimit,
                    'enabled' => true]
                );
            }

            if ($this->updateBatchQueue()) {
                // Exit the iterator but don't set the feed as failed
                throw new Generator\PausedException(
                    new \Magento\Framework\Phrase('EARLY END / PHP Limits reached')
                );
            }
            // Without a saved queue item, such as a direct CLI run, no worker can continue.
            throw new FeedException(__(
                'PHP limits were reached before every product was processed. '
                . 'Raise memory_limit or max_execution_time, or use Run Now to generate the feed in batches.'
            ));
        }

        unset($product, $adapter, $row);
    }

    /**
     * Which of these products can be bought in the feed's store, and whether each has a price index row there.
     *
     * @param int[] $productIds
     * @return array<int, bool>
     */
    public function getSaleablePriceIndexState(array $productIds): array
    {
        return $this->collectionProvider->getSaleablePriceIndexState($productIds, (int)$this->feed->getStoreId());
    }

    /**
     * Code of a website, or of the current one, whose stock Magento uses for the price of a bundle.
     *
     * @param int|null $websiteId
     * @return string
     */
    public function getWebsiteCode(?int $websiteId = null): string
    {
        return $this->collectionProvider->getWebsiteCode($websiteId);
    }

    /**
     * The bundle selections of which the feed's store has enough stock for the bundle.
     *
     * @param \Magento\Bundle\Model\ResourceModel\Selection\Collection $selections
     * @return int[] Selection IDs
     */
    public function getSelectionIdsWithEnoughStock($selections): array
    {
        return $this->collectionProvider->getSelectionIdsWithEnoughStock($selections, (int)$this->feed->getStoreId());
    }

    /**
     * Product collection for the feed (or test SKU), limited to the current batch.
     *
     * @return \Magento\Catalog\Model\ResourceModel\Product\Collection
     */
    public function getCollection()
    {
        if ($this->collection === null) {
            $this->collectionProvider->setTestSku($this->testSku);
            $this->collection = $this->collectionProvider
                ->getCollection($this->feed);

            if ($this->batch->isEnabled()) {
                $limit = $this->batch->getLimit();
                $offset = $this->batch->getOffset();
                $this->collection->getSelect()->limit($limit, $offset);
            }
        }
        return $this->collection;
    }

    /**
     * Total number of products in the feed collection, ignoring batch limits.
     *
     * @return int
     */
    public function getTotalItems()
    {
        if (!$this->hasData('total_items')) {
            $this->collectionProvider->setTestSku($this->testSku);
            $countCollection = $this->collectionProvider->getCollection($this->feed);
            $countCollection->getSelect()->reset(\Magento\Framework\DB\Select::GROUP);
            $this->setData('total_items', $countCollection->getSize());
        }
        return $this->getData('total_items');
    }

    /**
     * Map the product through its adapter and write each resulting row.
     *
     * @param Product\Adapter\AdapterInterface|Product\Adapter\AdapterAbstract $productAdapter
     * @return $this
     */
    protected function addProductToFeed($productAdapter)
    {
        $rows = [];
        if ($this->isTestMode()) {
            $productAdapter->setTestMode();
        }

        if (!$productAdapter->isSkipped()) {
            try {
                $rows = $productAdapter->map();
            } catch (Output\InvalidValueException $exception) {
                // A value rejected while mapping, such as invalid text a modifier cannot transform.
                $this->updateCountSkip();
                $this->getLogger()->warning(sprintf(
                    'Skipped product SKU %s: %s Review Columns Map and product data.',
                    $productAdapter->getProduct()?->getSku() ?? '(unknown)',
                    $exception->getMessage()
                ));
                return $this;
            }
        }

        foreach ($rows as $row) {
            $requiresItemGroupId = in_array(
                $this->feed->getData('type'),
                ['pinterest_catalog', 'openai_google_compatible'],
                true
            )
                && ($productAdapter instanceof \MageOS\ShoppingFeed\Model\Product\Adapter\Type\Configurable
                    || $productAdapter->getParentAdapter()
                        instanceof \MageOS\ShoppingFeed\Model\Product\Adapter\Type\Configurable);
            try {
                if ($row instanceof Output\RejectedRow) {
                    throw new Output\InvalidValueException(__($row->reason));
                }
                $this->writeFeed($row, true, $requiresItemGroupId);
            } catch (Output\InvalidValueException $exception) {
                $this->updateCountSkip();
                $values = $row instanceof Output\RejectedRow ? $row->row : $row;
                $identifier = $values['id'] ?? $values['sku_id'] ?? '';
                $this->getLogger()->warning(sprintf(
                    'Skipped row %s for product SKU %s: %s Review Columns Map and product data.',
                    is_scalar($identifier) ? (string)$identifier : '(no id)',
                    $productAdapter->getProduct()?->getSku() ?? '(unknown)',
                    $exception->getMessage()
                ));
            }
        }
        return $this;
    }

    /**
     * Validate a mapped row for the feed type and write it (or the header) to the temporary feed file.
     *
     * @param array<mixed> $fields row values keyed by column, or the header
     * @param bool $addNewLine false for the header row
     * @param bool $requiresItemGroupId
     * @return Generator
     */
    protected function writeFeed($fields, $addNewLine = true, bool $requiresItemGroupId = false)
    {
        if ($addNewLine && $this->feed->getData('type') === 'google_shopping') {
            $requiresDate = in_array($fields['availability'] ?? '', ['backorder', 'preorder'], true);
            $date = $this->normalizeAvailabilityDate($fields['availability_date'] ?? '');
            if ($requiresDate && $date === null) {
                $this->updateCountSkip();
                $this->getLogger()->warning(sprintf(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- single log message literal kept whole
                    'Skipped Google Shopping row %s: %s requires a valid future availability_date within one year. Map the expected shipping date in Columns Map.',
                    $fields['id'] ?? '(no id)',
                    $fields['availability']
                ));
                return $this;
            }
            $fields['availability_date'] = $date ?? '';
        }
        $isGoogleFeed = in_array(
            $this->feed->getData('type'),
            ['google_shopping', 'google_local_inventory'],
            true
        );
        $isMetaFeed = $this->feed->getData('type') === 'meta_catalog';
        $isMicrosoftFeed = $this->feed->getData('type') === 'microsoft_merchant_center';
        $isTikTokFeed = $this->feed->getData('type') === 'tiktok_catalog';
        $isPinterestFeed = $this->feed->getData('type') === 'pinterest_catalog';
        $isOpenAiFeed = $this->feed->getData('type') === 'openai_google_compatible';
        if ($addNewLine && $isOpenAiFeed && is_bool($fields['identifier_exists'] ?? null)) {
            $fields['identifier_exists'] = $fields['identifier_exists'] ? 'true' : 'false';
        }
        if ($addNewLine && ($isMetaFeed || $isMicrosoftFeed || $isTikTokFeed || $isPinterestFeed || $isOpenAiFeed)) {
            [$validator, $destination] = match (true) {
                $isOpenAiFeed => [$this->openAiGoogleCompatibleValidator, 'OpenAI Google-compatible'],
                $isPinterestFeed => [$this->pinterestCatalogValidator, 'Pinterest Catalog'],
                $isTikTokFeed => [$this->tikTokCatalogValidator, 'TikTok Catalog'],
                $isMicrosoftFeed => [$this->microsoftMerchantCenterValidator, 'Microsoft Merchant Center'],
                default => [$this->metaCatalogValidator, 'Meta Catalog'],
            };
            $validation = ($isPinterestFeed || $isOpenAiFeed)
                ? $validator->validate(Output\MappedValue::text($fields), $requiresItemGroupId)
                : $validator->validate(Output\MappedValue::text($fields));
            $identifier = $fields[$isTikTokFeed ? 'sku_id' : 'id'] ?? null;
            $id = is_scalar($identifier) ? (string)$identifier : '(no id)';
            if ($validation['errors']) {
                $this->updateCountSkip();
                $this->getLogger()->warning(sprintf(
                    'Skipped %s row %s: %s. Review Columns Map.',
                    $destination,
                    $id,
                    implode('; ', $validation['errors'])
                ));
                return $this;
            }
            foreach ($validation['warnings'] as $warning) {
                $this->getLogger()->warning(sprintf('%s row %s: %s.', $destination, $id, $warning));
            }
        }

        if ($addNewLine
            && ($isGoogleFeed || $isMetaFeed || $isMicrosoftFeed || $isTikTokFeed || $isPinterestFeed)
            && !empty($fields['sale_price'])
            && isset($fields['price'])
            && is_scalar($fields['sale_price'])
            && is_scalar($fields['price'])
            && (float)$fields['sale_price'] >= (float)$fields['price']
        ) {
            $fields['sale_price'] = '';
            if (isset($fields['sale_price_effective_date'])) {
                $fields['sale_price_effective_date'] = '';
            }
        }

        if ($this->isXmlOutput()) {
            $writer = $this->getXmlWriter();
            $output = [];
            foreach ($this->getOutputColumns(false) as $map) {
                $output[$map['column']] = $fields[$map['column']] ?? '';
            }
            $xml = $addNewLine ? $writer->row($output) : $writer->header();
            if ($this->isTestMode()) {
                $preview = [];
                foreach (Output\MappedValue::text($output) as $name => $values) {
                    foreach (is_array($values) ? $values : [$values] as $value) {
                        $preview[] = ['label' => $name, 'value' => $value];
                    }
                }
                $this->testOutput[] = $preview;
            } else {
                $this->fileDriver->fileWrite($this->getTemporaryHandle(), $xml);
            }
            if ($addNewLine) {
                $this->countProductsExported++;
            }
            return $this;
        }

        $params = $this->getWriteFeedParams();
        $defaultValue = $params['defaultValue'];
        $delimiter = $params['delimiter'];
        $encloseCell = $params['encloseCell'];
        $encloseEscape = $params['encloseEscape'];
        $row = [];

        // Joins a list inside one cell. Without an enclosure it must not look like the cell delimiter.
        $glue = $encloseCell === '' && str_contains($delimiter, ',') ? '|' : ',';
        foreach ($this->getOutputColumns($isGoogleFeed || $isMicrosoftFeed) as $arr) {
            $column = $arr['column'];
            // A scalar is the only mapping's value, or one a processor or formatter set for the whole column.
            $value = $fields[$column] ?? '';
            if (is_array($value)) {
                $value = $this->getCellValue($value, $arr['occurrence'], $arr['mappings'], $glue);
            }
            if ($value === null || $value == "") {
                $value = $defaultValue;
            }
            if (!$this->isTestMode()) {
                if ($encloseCell !== '') {
                    $value = str_replace($encloseCell, $encloseEscape . $encloseCell, $value);
                    $value = sprintf('%s%s%s', $encloseCell, $value, $encloseCell);
                }
                $row[] = $value;
            } else {
                $row[] = ['label' => $column, 'value' => $value];
            }
        }

        if (!$this->isTestMode()) {
            $this->fileDriver->fileWrite(
                $this->getTemporaryHandle(),
                ($addNewLine ? PHP_EOL : '') . implode($delimiter, $row)
            );
        } else {
            $this->testOutput[] = $row;
        }
        if ($addNewLine) {
            $this->countProductsExported++;
        }

        return $this;
    }

    /**
     * Normalize mapped ISO dates or Magento datetime attributes (UTC), without guessing dates.
     *
     * @param mixed $value
     * @return string|null ISO 8601 date within the next year, or null
     */
    private function normalizeAvailabilityDate($value): ?string
    {
        if (!is_string($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $value)
        ) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
            $errors = \DateTimeImmutable::getLastErrors();
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            if (($errors !== false && ($errors['warning_count'] || $errors['error_count']))
                || $date <= $now || $date > $now->modify('+1 year')
            ) {
                return null;
            }
            return $date->format('c');
        } catch (\Exception $exception) {
            return null;
        }
    }

    /**
     * Value of one delimited cell from the list its column holds.
     *
     * A column mapped once holds its value, which a custom mapper can return as a list. A column mapped several
     * times holds one entry for each mapping, in mapping order; the adapters build it in addMappedValue().
     *
     * @param array<mixed> $values
     * @param int $occurrence zero-based position of this mapping among the mappings of its column
     * @param int $mappings number of mappings of the column
     * @param string $glue joins a list that has to stay in one cell
     * @return mixed
     */
    private function getCellValue(array $values, int $occurrence, int $mappings, string $glue): mixed
    {
        if ($mappings > 1) {
            $values = array_slice(array_values($values), $occurrence);
            // More entries than mappings can only come from a processor. The last mapping keeps them.
            $values = $occurrence === $mappings - 1 && count($values) > 1 ? $values : $values[0] ?? '';
        }
        return is_array($values) ? $this->joinCell($values, $glue) : $values;
    }

    /**
     * Join a possibly nested list into one cell.
     *
     * @param array<mixed> $values
     * @param string $glue
     * @return string
     */
    private function joinCell(array $values, string $glue): string
    {
        return implode($glue, array_map(
            fn ($value): string => is_array($value) ? $this->joinCell($value, $glue) : (string)$value,
            $values
        ));
    }

    /**
     * Columns map in output order, optionally with the id column moved last.
     *
     * Each entry also has its "occurrence" among the "mappings" of the same column, counted before the move.
     * Built once for each generation, because every row needs it.
     *
     * @param bool $putIdLast
     * @return array
     */
    private function getOutputColumns(bool $putIdLast): array
    {
        if ($this->outputColumns === null) {
            $columns = $this->feed->getColumnsMap();
            // Counted under the array key the adapters store the column's values under. Feed::validate()
            // accepts any scalar name, and PHP stores true under 1, for example.
            $counts = [];
            foreach ($columns as $key => $column) {
                $columns[$key]['occurrence'] = $counts[$column['column']] ?? 0;
                $counts[$column['column']] = $columns[$key]['occurrence'] + 1;
            }
            foreach ($columns as $key => $column) {
                $columns[$key]['mappings'] = $counts[$column['column']];
            }
            $idLast = $columns;
            foreach ($idLast as $key => $column) {
                if ($column['column'] === 'id') {
                    unset($idLast[$key]);
                    $idLast[] = $column;
                    break;
                }
            }
            $this->outputColumns = [$columns, $idLast];
        }

        return $this->outputColumns[(int)$putIdLast];
    }

    /**
     * Close the temporary feed file handle when one is open.
     *
     * @return Generator
     */
    protected function closeTemporaryHandle()
    {
        if ($this->hasData('temporary_handle')) {
            $this->fileDriver->fileClose($this->getData('temporary_handle'));
            $this->unsetData('temporary_handle');
        }

        return $this;
    }

    /**
     * Publish the temporary feed file after the last batch, or after a non-batch run.
     *
     * Otherwise the batch queue is updated for the next run.
     *
     * @return $this
     */
    protected function copyDataFromTemporaryFeedFile()
    {
        if (!$this->isTestMode()) {
            if ($this->batch->isEnabled()) {
                // if this was the last batch
                if ($this->getTotalItems() <= $this->currentIteration) {
                    $this->assertHasRows();
                    $this->moveFeedFile();
                    $this->processUploads();
                } else {
                    $this->updateBatchQueue();
                }
            } else {
                $this->assertHasRows();
                $this->moveFeedFile();
                $this->processUploads();
            }
        }

        return $this;
    }

    /**
     * Fail a finished generation that has no rows, instead of replacing the published file with an empty one.
     *
     * The count includes earlier batches, so a last batch without rows is not a failure by itself.
     *
     * @return void
     * @throws FeedException
     */
    private function assertHasRows(): void
    {
        if ($this->getCountProductsExported() > 0) {
            return;
        }
        $total = (int)$this->getTotalItems();
        throw new FeedException($total === 0
            ? __(
                'No products match this feed, so the published file was not replaced and nothing was uploaded. '
                . 'Check the feed\'s store view, product filters, category settings and stock settings, '
                . 'and that the stock and price indexes are up to date.'
            )
            : __(
                'None of the %1 matching products produced a feed row, so the published file was not replaced '
                . 'and nothing was uploaded. Review the skipped products in the feed log, '
                . 'the Columns Map and Product Selection.',
                $total
            ));
    }

    /**
     * Absolute path of the partial file of this feed.
     *
     * @return string
     */
    private function getTemporaryFile(): string
    {
        return sprintf(self::PARTIAL_FILE, $this->getFeedFile(), (int)$this->feed->getId());
    }

    /**
     * Open (or reuse) the temporary feed file; a new file starts with the UTF-8 BOM except for Microsoft.
     *
     * @return mixed
     * @throws \Exception
     */
    protected function getTemporaryHandle()
    {
        if (!$this->hasData('temporary_handle') || $this->getData('temporary_handle') === null) {
            $mode = "a";
            if (!$this->batch->isEnabled() || $this->batch->isNew()) {
                $mode = "w";
            }
            $handle = $this->fileDriver->fileOpen($this->getTemporaryFile(), $mode);

            // Microsoft TSV uses plain UTF-8 so the first header has no BOM prefix.
            if ($mode === "w" && !$this->isXmlOutput()
                && $this->feed->getData('type') !== 'microsoft_merchant_center'
            ) {
                $this->fileDriver->fileWrite($handle, self::UTF8_BOM);
            }

            $this->setData('temporary_handle', $handle);
        }

        return $this->getData('temporary_handle');
    }

    /**
     * Moves the feed file to it's final location after being generated in a temporary location.
     *
     * Companion files are published first: a product row must not refer to a promotion that is not there yet. If the
     * product file then cannot be replaced, the companion is already the new one until the next successful run.
     *
     * Removes queue since we are done with generation
     *
     * @return Generator
     */
    protected function moveFeedFile()
    {
        $this->eventManager->dispatch(
            sprintf('mageos_shopping_feed_before_publish_%s', $this->feed->getData('type')),
            ['generator' => $this, 'feed' => $this->feed]
        );
        $this->fileDriver->rename($this->getTemporaryFile(), $this->getFeedFile());
        $this->removeQueue();
        $this->getLogger()->debug(
            sprintf('Moved %s to %s, queue removed', $this->getTemporaryFile(), $this->getFeedFile())
        );
        $this->updateStatus(\MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_COMPLETED);

        return $this;
    }

    /**
     * Uploads feed to all configured locations.
     */
    protected function processUploads()
    {
        if ($this->isTestMode()) {
            return $this;
        }

        $uploadCollection = $this->feed->getUploadCollection();

        if (!$this->fileDriver->isExists($this->getFeedFile())) {
            return $this;
        }

        $gzipFile = null;
        try {
            foreach ($uploadCollection as $upload) {
                try {
                    $uploader = $this->uploaderFactory->create($upload);
                    $file = $this->getFeedFile();
                    if ((bool) $upload->getGzip()) {
                        $gzipFile = $gzipFile ?: $this->gzipCompressor->compress($file);
                        $file = $gzipFile;
                    }
                    $result = $uploader->upload($file);

                    $this->eventManager->dispatch(
                        'mageos_shopping_feed_upload_after',
                        [
                        'generator' => $this,
                        'feed' => $this->feed,
                        'uploader' => $uploader,
                        'upload' => $upload,
                        'result' => $result
                        ]
                    );
                    if ($result) {
                        $this->getLogger()->info(
                            sprintf("File %s uploaded to %s:%s", $file, $upload->getHost(), $upload->getPath())
                        );
                    } else {
                        $this->getLogger()->warning(sprintf('Failed to upload %s', $file));
                    }
                } catch (\Throwable $e) {
                    $this->getLogger()->warning(sprintf('Problem with the upload: %s', $e->getMessage()));
                }
            }
        } finally {
            if ($gzipFile !== null) {
                $this->gzipCompressor->remove($gzipFile);
            }
        }

        return $this;
    }

    /**
     * Header row keyed by column; repeated column names collect into an array.
     *
     * @return array
     */
    protected function getHeader()
    {
        $header = [];
        foreach ($this->feed->getColumnsMap() as $map) {
            $column = $map['column'];
            if (isset($header[$column])) {
                if (is_array($header[$column])) {
                    $header[$column][] = $column;
                } else {
                    $header[$column] = [$header[$column], $column];
                }
            } else {
                $header[$column] = $column;
            }
        }
        return $header;
    }

    /**
     * Output parameters: default cell value, delimiter, cell enclosure and its escape.
     *
     * @return array
     */
    protected function getWriteFeedParams()
    {
        $encloseCell = (string)$this->feed->getConfig('output_params_enclose_cell', '');
        $cellEncloseEscape = (string)$this->feed->getConfig('output_params_enclose_escape', '');
        $delimiter = $this->feed->getConfig('output_params_delimiter', "\t");
        $delimiter_other = $this->feed->getConfig('output_params_delimiter_other', "\t");
        $delimiter = $delimiter == 'other' ? "$delimiter_other" : ($delimiter == '\t' ? "\t" : "$delimiter");
        if ($this->feed->getData('type') === 'generic' && $delimiter === ',' && $encloseCell === '') {
            $encloseCell = '"';
        }
        $params = [
            'defaultValue' => $this->feed->getConfig('output_params_default_value', ''),
            'delimiter' => $delimiter,
            'encloseCell' => $encloseCell,
            'encloseEscape' => $encloseCell !== ''
                ? ($cellEncloseEscape !== '' ? $cellEncloseEscape : $encloseCell)
                : ''
        ];
        return $params;
    }

    /**
     * Check the explicitly selected output format.
     *
     * @return bool
     */
    private function isXmlOutput(): bool
    {
        return $this->feed->getConfig('output_params_format', 'delimited') === 'xml';
    }

    /**
     * Build and validate the XML configuration once per generation process.
     *
     * @return Output\Xml
     */
    private function getXmlWriter(): Output\Xml
    {
        if ($this->xmlWriter === null) {
            $writer = $this->feed->createXmlWriter();
            // Feeds saved before the duplicate check existed must not silently drop a mapped value.
            $writer->validateColumns(array_column($this->getOutputColumns(false), 'column'));
            $this->xmlWriter = $writer;
        }
        return $this->xmlWriter;
    }

    /**
     * Log skipped products and progress, and save progress messages, at the configured interval.
     *
     * @return $this
     */
    protected function logProgress()
    {
        $time = $this->dateTime->date()->getTimestamp();

        if ($time - $this->getProgressTiming() > (int) $this->scopeConfig->getValue(self::XML_LOG_PROGRESS)
            || $this->currentIteration <= 1
            || $this->currentIteration == $this->getTotalItems()
            || ($this->batch !== null && ($this->batch->isEnabled()
            && ($this->currentIteration % $this->batch->getLimit() == 0
            || $this->memory->isCloseToPhpLimit($this->getData('started_at'), false)            )))
        ) {
            $this->logSkippedProducts();

            // Log no. of products
            $percent = sprintf('%d', round($this->currentIteration / $this->getTotalItems() * 100));
            if (!$this->isTestMode()) {
                $origData = $this->feed->getMessages();
                $this->feed->saveMessages(
                    [
                    'date' => $this->dateTime->formatDateTime($this->dateTime->date()),
                    'progress' => $percent,
                    'added' => $this->currentIteration,
                    'exported' => $this->getCountProductsExported(),
                    'skipped' => $this->getCountProductsSkipped(),
                    'file' => $this->getFeedFile(false),
                    'store_id' => $this->feed->getStoreId()
                    ]
                );
            }

            $this->getLogger()->info(
                sprintf("Processed %s of %s (%s%%)", $this->currentIteration, $this->getTotalItems(), $percent)
            );
            $this->setProgressTiming($time);
        }
        return $this;
    }

    /**
     * Log the products skipped since the last call, grouped by reason.
     *
     * @return void
     */
    private function logSkippedProducts(): void
    {
        foreach ($this->skippedData as $message => $ids) {
            $this->logger->warning(
                sprintf("Skipped product(s) [%s] - %s", implode(', ', $ids), $message)
            );
        }
        $this->skippedData = [];
    }

    /**
     * Could take negative value to decrease count
     *
     * @param int $val
     * @return Generator
     */
    public function updateCountSkip($val = 1)
    {
        $this->countProductsSkipped = $this->countProductsSkipped + $val;
        return $this;
    }

    /**
     * Count each rejected output candidate once, even when an adapter evaluates it repeatedly.
     *
     * @param int|string|null $productId
     * @param int|string|null $parentId
     * @return void
     */
    public function addSelectionExclusion($productId, $parentId = null): void
    {
        $key = $productId . ':' . $parentId;
        if (isset($this->selectionExclusions[$key])) {
            return;
        }
        $this->selectionExclusions[$key] = true;
        $reason = 'product selection conditions did not match.';
        if ($parentId !== null) {
            $reason .= ' Parent context: ' . $parentId . '.';
        }
        $this->addSkippedProduct($reason, $productId);
        $this->updateCountSkip();
    }

    /**
     * Collect a skipped product id under its skip reason for the next progress log.
     *
     * @param string $reason
     * @param int|string|null $productId
     * @return void
     */
    public function addSkippedProduct($reason, $productId)
    {
        if (array_key_exists($reason, $this->skippedData)) {
            array_push($this->skippedData[$reason], $productId);
        } else {
            $this->skippedData[$reason] = [$productId];
        }
    }

    /**
     * Number of rows written, including earlier batches.
     *
     * @return int
     */
    public function getCountProductsExported()
    {
        return $this->countProductsExported;
    }

    /**
     * Number of rows skipped, including earlier batches.
     *
     * @return int
     */
    public function getCountProductsSkipped()
    {
        return $this->countProductsSkipped;
    }

    /**
     * Whether the generator runs for a single test SKU instead of writing the feed.
     *
     * @return bool
     */
    public function isTestMode()
    {
        return $this->testSku !== null;
    }

    /**
     * Set the SKU to test; null generates the full feed.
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
     * Rows produced in test mode (an array of rows of label/value cells).
     */
    public function getTestOutput()
    {
        return $this->testOutput;
    }

    /**
     * Sets the logger handler if it doesn't exists yet
     *
     * @return Logger
     */
    public function getLogger()
    {
        if (!$this->hasData('feed_log_file') && !$this->isTestMode()) {
            $feedLogFile = '/' . $this->outputPath->getLogFile($this->feed, false);
            $this->logger->addHandler($feedLogFile, $this->scopeConfig->getValue(self::XML_LOG_LEVEL));
            $this->setData('feed_log_file', $feedLogFile);
        }
        return $this->logger;
    }

    /**
     * Sets the feed file path and returns the data
     *
     * @param bool $absolute
     * @return string
     */
    public function getFeedFile($absolute = true)
    {
        if (!$this->hasData('feed_file')) {
            $this->setData('feed_file', $this->outputPath->getFeedFile($this->feed));
        }
        return $absolute
            ? $this->getData('feed_file')
            : $this->outputPath->getFeedFile($this->feed, false);
    }

    /**
     * Update queue batch data for next run
     *
     * @return bool
     */
    public function updateBatchQueue()
    {
        // The next worker starts with an empty list, so name the products this one skipped.
        $this->logSkippedProducts();
        // Flush output before making the next offset available to another worker.
        $this->closeTemporaryHandle();
        $this->batch->setOffset($this->currentIteration);
        $this->batch?->setData('output_signature', $this->getOutputSignature());
        $this->batch?->setData('exported', $this->countProductsExported);
        $this->batch?->setData('skipped', $this->countProductsSkipped);

        if ($this->queue !== null && $this->queue->getId()) {
            $this->queue->setBatch($this->batch);
            $this->queue->setData('is_read', 0);
            $this->queue->save();
            $this->batch = null;
            return true;
        }
        return false;
    }

    /**
     * Restart a resumed batch from the first product when its partial file no longer matches the feed.
     *
     * Appending to a partial file written with other settings, such as a different XML root, would
     * publish a malformed document. The last published file stays in place until a full run completes.
     *
     * @return void
     */
    protected function prepareBatchResume(): void
    {
        $batch = $this->batch;
        if ($batch === null || $this->isTestMode() || !$batch->isEnabled() || $batch->isNew()) {
            return;
        }
        $reason = null;
        if ($batch->getData('output_signature') !== $this->getOutputSignature()) {
            $reason = 'the feed settings or file name changed since the previous batch';
        } elseif (!$this->fileDriver->isExists($this->getTemporaryFile())) {
            $reason = 'its partial file is missing';
        } elseif ($batch->getData('exported') === null) {
            // Without the count of written rows a finished generation could be mistaken for an empty one.
            $reason = 'an earlier version saved it without row counts';
        }
        if ($reason === null) {
            return;
        }
        $this->getLogger()->warning(sprintf(
            'Restarting batch generation from the first product because %s.',
            $reason
        ));
        $batch->setData('offset', 0);
        $this->currentIteration = 0;
        $this->countProductsExported = 0;
        $this->countProductsSkipped = 0;
    }

    /**
     * Fingerprint of everything that shapes the partial file: its path, feed type, store view and settings.
     *
     * @return string
     */
    private function getOutputSignature(): string
    {
        // Feed settings are a DataObject, whose protected data json_encode() would serialize as {}.
        $config = $this->feed->getConfig();
        if ($config instanceof \Magento\Framework\DataObject) {
            $config = $config->getData();
        }
        // The path of the partial file, not of the feed file: a checkpoint of a version that used another partial
        // file for the same feed must not resume with this one, which can hold fewer rows.
        $parts = [$this->getTemporaryFile(), $this->feed->getData('type'), (string)$this->feed->getStoreId(), $config];
        // RSS presets build the document from the preset itself and write the feed name and store URL.
        $parts[] = (string)$this->feed->getData('name');
        if (!$this->isXmlOutput()) {
            // The cells written for the same settings. A checkpoint of a version that wrote more cells for a
            // repeated column must not resume with this one, whose rows would not match the header.
            $parts[] = 'one cell for each mapping';
        }
        $preset = $this->isXmlOutput() ? $this->feed->getXmlPreset() : [];
        if ($preset !== []) {
            $parts[] = $preset;
            $parts[] = (string)$this->feed->getStore()->getBaseUrl();
        }
        return hash('sha256', (string)json_encode($parts, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Save the feed status unless running in test mode.
     *
     * @param int $status one of Feed\Source\Status::STATUS_*
     * @return void
     */
    public function updateStatus($status)
    {
        if (!$this->isTestMode()) {
            $this->feed->saveStatus($status);
        }
    }

    /**
     * Delete the queue item once generation is complete.
     *
     * @return bool whether a queue item was removed
     */
    protected function removeQueue()
    {
        if ($this->queue !== null) {
            $this->queue->delete();
            // We unset this so queue is not recreated
            $this->queue = null;
            $this->batch = null;
            return true;
        }
        return false;
    }

    /**
     * End a failed generation: mark the feed as Error, delete its queue item and discard its partial file.
     *
     * This does not touch the published file. Deleting the queue item keeps cron from starting the same
     * failure again every minute; the next schedule or manual request starts from the first product.
     *
     * @return void
     */
    public function fail(): void
    {
        // Saving the status of a feed that does not exist would create an empty one.
        if ($this->isTestMode() || !$this->feed->getId()) {
            return;
        }
        $steps = [
            fn () => $this->updateStatus(\MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_ERROR),
            fn () => $this->removeTemporaryFile(),
            fn () => $this->removeQueue(),
        ];
        $errors = [];
        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }
        // Log after the last step, because an unwritable log throws too.
        foreach ($errors as $error) {
            $this->logger->error(sprintf('Cleanup after a failed generation: %s', $error));
        }
    }

    /**
     * Close and delete the partial file of this feed; the queue item that could resume it is removed as well.
     *
     * @return void
     */
    private function removeTemporaryFile(): void
    {
        $this->closeTemporaryHandle();
        $file = $this->getTemporaryFile();
        if ($this->fileDriver->isExists($file)) {
            $this->fileDriver->deleteFile($file);
        }
    }

    /**
     * Close output without committing progress from an interrupted batch.
     */
    public function __destruct()
    {
        $this->closeTemporaryHandle();
    }
}
