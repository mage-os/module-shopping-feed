<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model\Output;

use MageOS\ShoppingFeed\Model\Feed;
use MageOS\ShoppingFeed\Model\Output\Rss;
use MageOS\ShoppingFeed\Model\Output\RssFactory;
use MageOS\ShoppingFeed\Model\Output\Xml;
use MageOS\ShoppingFeed\Model\Output\XmlFactory;

/**
 * XML writer factories for feed doubles. The unit framework generates factories with an empty create(),
 * so these build the real writers.
 */
class WriterFactories
{
    /**
     * Factory for the generic XML writer.
     *
     * @return XmlFactory
     */
    public static function xml(): XmlFactory
    {
        return new class () extends XmlFactory {
            public function __construct()
            {
            }

            /**
             * @param array<string,mixed> $data
             * @return Xml
             */
            public function create(array $data = [])
            {
                return new Xml(...$data);
            }
        };
    }

    /**
     * Factory for the preset RSS writer.
     *
     * @return RssFactory
     */
    public static function rss(): RssFactory
    {
        return new class () extends RssFactory {
            public function __construct()
            {
            }

            /**
             * @param array<string,mixed> $data
             * @return Rss
             */
            public function create(array $data = [])
            {
                return new Rss(...$data);
            }
        };
    }

    /**
     * Give a feed double built without its constructor the factories the constructor would have set.
     *
     * @param Feed $feed
     * @return Feed
     */
    public static function inject(Feed $feed): Feed
    {
        (new \ReflectionProperty(Feed::class, 'xmlFactory'))->setValue($feed, self::xml());
        (new \ReflectionProperty(Feed::class, 'rssFactory'))->setValue($feed, self::rss());
        return $feed;
    }
}
