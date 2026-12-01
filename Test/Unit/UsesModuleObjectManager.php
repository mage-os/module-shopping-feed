<?php
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit;

use Magento\Framework\App\ObjectManager;
use Magento\Framework\ObjectManagerInterface;

/**
 * For tests whose Feed, Filter or ModifierChain double bypasses the constructor. Those classes then
 * resolve their collaborators through the ObjectManager, which this trait supplies for the test.
 */
trait UsesModuleObjectManager
{
    /** @var ObjectManagerInterface|null */
    private $objectManagerBeforeTest = null;

    /**
     * @before
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\Before]
    protected function installModuleObjectManager(): void
    {
        try {
            $this->objectManagerBeforeTest = ObjectManager::getInstance();
        } catch (\RuntimeException $uninitialized) {
            $this->objectManagerBeforeTest = null;
        }
        ObjectManager::setInstance(new ModuleObjectManager());
    }

    /**
     * @after
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\After]
    protected function restoreObjectManager(): void
    {
        if ($this->objectManagerBeforeTest !== null) {
            ObjectManager::setInstance($this->objectManagerBeforeTest);
        }
    }
}
