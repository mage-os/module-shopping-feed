<?php

namespace MageOS\ShoppingFeed\Model\Generator;

use Magento\Framework\Model\AbstractModel;
use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\FeedFactory;
use MageOS\ShoppingFeed\Model\Generator;

class Queue extends AbstractModel
{
    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\Batch
     */
    protected $batch;

    /**
     * @var \MageOS\ShoppingFeed\Model\Generator\Factory
     */
    protected $generatorFactory;

    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting -- typing it as FeedFactory surfaces unbaselined Feed::load() service-contract debt
    protected $feedFactory;

    /**
     * @var \Magento\Framework\Serialize\SerializerInterface
     */
    protected $serializer;

    /**
     * @param \Magento\Framework\Model\Context $context
     * @param \Magento\Framework\Registry $registry
     * @param \MageOS\ShoppingFeed\Model\Generator\BatchFactory $batchFactory
     * @param \MageOS\ShoppingFeed\Model\FeedFactory $feedFactory
     * @param \MageOS\ShoppingFeed\Model\Generator\Factory $generatorFactory
     * @param \Magento\Framework\Serialize\SerializerInterface $serializer
     * @param \Magento\Framework\Model\ResourceModel\AbstractResource|null $resource
     * @param \Magento\Framework\Data\Collection\AbstractDb|null $resourceCollection
     * @param array $data
     */
    public function __construct(
        \Magento\Framework\Model\Context $context,
        \Magento\Framework\Registry $registry,
        \MageOS\ShoppingFeed\Model\Generator\BatchFactory $batchFactory,
        \MageOS\ShoppingFeed\Model\FeedFactory $feedFactory,
        \MageOS\ShoppingFeed\Model\Generator\Factory $generatorFactory,
        \Magento\Framework\Serialize\SerializerInterface $serializer,
        ?\Magento\Framework\Model\ResourceModel\AbstractResource $resource = null,
        ?\Magento\Framework\Data\Collection\AbstractDb $resourceCollection = null,
        array $data = []
    ) {

        $this->batch = $batchFactory->create();
        $this->generatorFactory = $generatorFactory;
        $this->feedFactory = $feedFactory;
        $this->serializer = $serializer;

        parent::__construct($context, $registry, $resource, $resourceCollection, $data);
    }

    /**
     * Initialize resource model
     *
     * @return void
     */
    protected function _construct()
    {
        $this->_init(\MageOS\ShoppingFeed\Model\ResourceModel\Generator\Queue::class);
    }

    /**
     * Load this item's feed and create a generator bound to this queue item.
     *
     * @return \MageOS\ShoppingFeed\Model\Generator
     */
    public function getGenerator()
    {
        $feed = $this->feedFactory->create()->load($this->getFeedId());
        return $this->generatorFactory->create($feed, $this);
    }

    /**
     * Mark a saved queue item as being read; a stale read item restarts from offset 0.
     *
     * @return $this
     */
    public function setRunning()
    {
        if ($this->getId()) {
            // The caller holds the feed lock. A read row left behind by a worker
            // has uncommitted file output, so restart instead of appending it twice.
            if ($this->getData('is_read')) {
                $this->batch->setOffset(0);
            }
            $this->setIsRead(true);
            $this->save();
        }
        return $this;
    }

    /**
     * Drop this item and mark its feed as Error when the generation failed before a generator existed.
     *
     * The feed log is bound by the generator, so the reason goes to the Magento log instead.
     *
     * The caller passes both IDs, because a failed reload leaves this item empty.
     *
     * @param \Throwable $reason
     * @param int $feedId
     * @param int $queueId 0 when the run has no saved queue item
     * @return void
     */
    public function fail(\Throwable $reason, int $feedId, int $queueId): void
    {
        // Each step runs even when an earlier one throws.
        try {
            $feedResource = $this->feedFactory->create()->getResource();
            try {
                $feedResource->updateStatus($feedId, \MageOS\ShoppingFeed\Model\Feed\Source\Status::STATUS_ERROR);
            } finally {
                if ($queueId > 0) {
                    $feedResource->deleteQueueItem($queueId);
                }
            }
        } finally {
            $this->_logger->critical($reason);
        }
    }

    /**
     * Save a new unread queue item for the feed, linked to the schedule when it has an id.
     *
     * @param \MageOS\ShoppingFeed\Model\Feed|int $feed
     * @param \MageOS\ShoppingFeed\Model\Feed\Schedule|null $schedule
     * @return $this
     */
    public function add($feed, $schedule = null)
    {
        if ($feed instanceof \MageOS\ShoppingFeed\Model\Feed) {
            $feed = $feed->getId();
        }

        if ($this->getId()) {
            $this->setId(null);
        }

        $data = [
            'feed_id'       => $feed,
            'is_read'       => 0
        ];
        if ($schedule !== null && $schedule->getId() !== null) {
            $data['schedule_id'] = $schedule->getId();
        }

        $this->addData($data);
        $this->save();

        return $this;
    }

    /**
     * Unserialize the stored message and restore the batch state from it.
     *
     * @return $this
     */
    protected function _afterLoad()
    {
        $message = $this->getMessage();
        if (!empty($message) && !is_array($message)) {
            $message = $this->serializer->unserialize($message);
            $this->setMessage($message);
        }

        if (is_array($message)) {
            $this->batch->addData($message);
        }

        return parent::_afterLoad();
    }

    /**
     * Serialize the batch state into the message before saving.
     *
     * @return $this
     */
    public function beforeSave()
    {
        $message = $this->getMessage();
        $batch = $this->batch->getData();
        if (is_array($batch)) {
            $message = $batch;
        }

        if (is_array($message)) {
            $message = $this->serializer->serialize($message);
            $this->setMessage($message);
        }

        return parent::beforeSave();
    }

    /**
     * Batch state of this queue item.
     *
     * @return Batch
     */
    public function getBatch()
    {
        return $this->batch;
    }

    /**
     * Replace the batch state of this queue item.
     *
     * @param Batch $batch
     * @return $this
     */
    public function setBatch(Batch $batch)
    {
        $this->batch = $batch;
        return $this;
    }
}
