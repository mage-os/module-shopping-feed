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
namespace MageOS\ShoppingFeed\Cron;

use MageOS\ShoppingFeed\Model\Generator\PausedException;
use MageOS\ShoppingFeed\Model\Logger;

class Process
{
    public const XML_PATH_ENABLED = 'mageos_shopping_feed/general/cron_enabled';

    /**
     * @var \Magento\Framework\App\Filesystem\DirectoryList
     */
    protected $directoryList;

    /**
     * @var \Magento\Framework\Filesystem\Driver\File
     */
    protected $file;

    /**
     * @var resource|null
     */
    protected $lockFile;

    /**
     * @var Logger
     */
    protected $logger;

    /**
     * @var \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue\Collection
     */
    protected $queueCollection;

    /**
     * @var int|string|null feedId to force generation of that feed.
     */
    protected $feedId = null;

    /**
     * @var \Magento\Framework\App\Config\ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * Is set to true when process is initiated through console and not magento's cron
     *
     * @var bool
     */
    protected $detached = false;

    /**
     * @param \Magento\Framework\App\Filesystem\DirectoryList $directoryList
     * @param \Magento\Framework\Filesystem\Driver\File $file
     * @param \MageOS\ShoppingFeed\Model\Logger $logger
     * @param \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue\Collection $queueCollection
     * @param \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        \Magento\Framework\App\Filesystem\DirectoryList $directoryList,
        \Magento\Framework\Filesystem\Driver\File $file,
        \MageOS\ShoppingFeed\Model\Logger $logger,
        \MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue\Collection $queueCollection,
        \Magento\Framework\App\Config\ScopeConfigInterface $scopeConfig
    ) {

        $this->directoryList = $directoryList;
        $this->file = $file;
        $this->logger = $logger;
        $this->queueCollection = $queueCollection;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Check whether cron generation is enabled or the process was started from the console
     *
     * @return bool
     */
    public function isEnabled()
    {
        return (bool) ($this->scopeConfig->getValue(self::XML_PATH_ENABLED)) || $this->detached;
    }

    /**
     * Process feeds from queue
     *
     * @return bool True when the generation completed or paused with a saved checkpoint.
     */
    public function execute()
    {
        if (!$this->isEnabled()) {
            return true;
        }

        if ($this->feedId === null) {
            $queue = $this->queueCollection->getQueue();
        } else {
            $queue = $this->queueCollection->getQueue($this->feedId);
            if (!$queue->getFeedId()) {
                $queue->setFeedId($this->feedId);
            }
        }

        if ($queue->getFeedId()) {
            $this->feedId = $queue->getFeedId();

            if ($this->acquireLock()) {
                $succeeded = true;
                $generator = null;
                $queueId = $queue->getId();
                try {
                    if ($queueId) {
                        $queue->unsetData()->load($queueId);
                        if (!$queue->getId()) {
                            // A worker completed this row between lookup and lock.
                            return true;
                        }
                    }
                    $queue->setRunning();
                    $generator = $queue->getGenerator();
                    $generator->run();
                } catch (PausedException $e) {
                    // Limits reached and the queue holds the checkpoint; the next worker resumes.
                    $this->logger->notice($e->getMessage());
                } catch (\Throwable $e) {
                    $succeeded = false;
                    $cleanupError = null;
                    // Clean up first: an unwritable log also throws, and must not leave the queue item behind.
                    try {
                        if ($generator !== null) {
                            $generator->fail();
                        } else {
                            $queue->fail($e, (int)$this->feedId, (int)$queueId);
                        }
                    } catch (\Throwable $cleanup) {
                        $cleanupError = $cleanup->getMessage();
                    }
                    $this->logger->error($e->getMessage());
                    if ($cleanupError !== null) {
                        $this->logger->error($cleanupError);
                    }
                } finally {
                    $this->releaseLock();
                }
                return $succeeded;
            }

            return false;
        } else {
            $this->logger->debug('Nothing in queue.');
        }

        return true;
    }

    /**
     * Fore feed generation for $feedId
     *
     * @param int|string $feedId
     * @return $this
     */
    public function setFeedId($feedId)
    {
        $this->feedId = $feedId;
        return $this;
    }

    /**
     * Mark the process as started from the console instead of Magento's cron, returning this process
     */
    public function setDetached()
    {
        $this->detached = true;
        return $this;
    }

    /**
     * Get the lock file path for the current feed, creating the tmp directory when missing
     *
     * @return string
     */
    protected function getLockFile()
    {
        $id = $this->feedId !== null ? $this->feedId : 0;
        if (!$this->file->isDirectory($this->directoryList->getPath('tmp'))) {
            $this->file->createDirectory($this->directoryList->getPath('tmp'));
        }
        return $this->directoryList->getPath('tmp') . '/mageos_shopping_feed_'. $id . '.lock';
    }

    /**
     * Uses flock to lock generation of a feed in one process
     *
     * @return bool
     */
    public function acquireLock()
    {
        $lockFile = $this->getLockFile();
        try {
            $this->lockFile = $this->file->fileOpen($lockFile, "w");
        } catch (\Magento\Framework\Exception\FileSystemException) {
            $this->logger->error(sprintf('Can\'t create lock file %s, grant write permissions!', $lockFile));
            $this->closeLockFile();
            return false;
        }

        if (!is_resource($this->lockFile) || !$this->file->isExists($lockFile)) {
            $this->logger->error(sprintf('Can\'t create lock file %s, grant write permissions!', $lockFile));
            $this->closeLockFile();
            return false;
        }

        // If the location is not writable, flock() does not work and it doesn't mean another script instance is running
        if (!$this->file->isWritable($lockFile)) {
            $this->logger->error(sprintf('Path %s is not writable, grant write permissions!', $lockFile));
            $this->closeLockFile();
            return false;
        }

        try {
            $this->file->fileLock($this->lockFile, LOCK_EX | LOCK_NB);
        } catch (\Magento\Framework\Exception\FileSystemException) {
            $this->logger->debug(sprintf('Another process is generating the feed! Remove %s to continue.', $lockFile));
            $this->closeLockFile();
            return false;
        }

        $this->file->fileWrite($this->lockFile, date('Y-m-d H:i:s'));
        $this->file->fileFlush($this->lockFile); // flush output before releasing the lock
        return true;
    }

    /**
     * Release and close the feed lock file
     *
     * @return $this
     */
    public function releaseLock()
    {
        try {
            if (is_resource($this->lockFile)) {
                $this->file->fileUnlock($this->lockFile);
            }
        } finally {
            $this->closeLockFile();
        }
        return $this;
    }

    /**
     * Close the lock handle without attempting to unlock it.
     *
     * @return void
     */
    private function closeLockFile()
    {
        $lockFile = $this->lockFile;
        $this->lockFile = null;
        if (is_resource($lockFile)) {
            $this->file->fileClose($lockFile);
        }
    }
}
