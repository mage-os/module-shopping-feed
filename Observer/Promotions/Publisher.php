<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Observer\Promotions;

use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use MageOS\ShoppingFeed\Model\Promotions\Provider;

/**
 * Publish the promotions prepared for this generation right before its product file.
 */
class Publisher implements ObserverInterface
{
    /**
     * @param Provider $provider
     */
    public function __construct(private Provider $provider)
    {
    }

    /**
     * Replace the published promotions file with the staged one, when there is one
     *
     * @param EventObserver $observer
     * @return void
     */
    public function execute(EventObserver $observer)
    {
        $feed = $observer->getEvent()->getData('feed');
        if (!$feed->getConfig('promotions_enabled')) {
            return;
        }

        $this->provider->setFeed($feed);
        $logger = $observer->getEvent()->getData('generator')->getLogger();
        $published = $this->provider->publishStagedFile();
        if ($this->provider->isProductFile()) {
            $logger->warning(
                'The promotions file has the same name as the product file, so only the products are published. '
                . 'Give the promotions file its own name.'
            );
        } elseif ($published) {
            $logger->info(
                sprintf('Published promotions in %s', $this->provider->getPromotionFile())
            );
            $changed = $this->provider->getChangedPromotions();
            if ($changed) {
                $logger->warning(sprintf(
                    'Promotions changed since they were first published with the same ID: %s. '
                    . 'If Google had already approved them, it keeps the old values. '
                    . 'In that case, click "Submit as new promotion" under Google Promotions, save and run the feed, '
                    . 'then end the old promotions in Google Merchant Center.',
                    implode(', ', $changed)
                ));
            }
        }
    }
}
