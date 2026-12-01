<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit;

use Magento\Framework\ObjectManagerInterface;
use MageOS\ShoppingFeed\Model\Output\Rss;
use MageOS\ShoppingFeed\Model\Output\RssFactory;
use MageOS\ShoppingFeed\Model\Output\Xml;
use MageOS\ShoppingFeed\Model\Output\XmlFactory;
use MageOS\ShoppingFeed\Model\Product\Markup;
use MageOS\ShoppingFeed\Model\Product\ModifierChain;

/**
 * Stands in for Magento's ObjectManager in the unit suite, for the few classes this module resolves
 * through it when a constructor was bypassed. Everything else fails as an uninitialized manager does.
 */
class ModuleObjectManager implements ObjectManagerInterface
{
    /** @var array<string,object> */
    private array $shared = [];

    /**
     * Create one of the module's own collaborators.
     *
     * @param string $type
     * @param array<string,mixed> $arguments
     * @return object
     */
    public function create($type, array $arguments = [])
    {
        $type = ltrim((string)$type, '\\');
        // The unit framework generates factories with an empty create(), so these build the real writers.
        if ($type === XmlFactory::class) {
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
        if ($type === RssFactory::class) {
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
        if ($type === Markup::class) {
            return new Markup();
        }
        if ($type === ModifierChain::class) {
            return new ModifierChain(new Markup());
        }
        throw new \RuntimeException("ObjectManager isn't initialized");
    }

    /**
     * Shared instance of one of the module's own collaborators.
     *
     * @param string $type
     * @return object
     */
    public function get($type)
    {
        $type = ltrim((string)$type, '\\');
        return $this->shared[$type] ??= $this->create($type);
    }

    /**
     * Nothing to configure.
     *
     * @param array<string,mixed> $configuration
     * @return void
     */
    public function configure(array $configuration)
    {
    }
}
