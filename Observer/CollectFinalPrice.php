<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Observer;

use Fullmetrix\Connector\Model\Collect\CollectContext;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;

/**
 * Applies the catalog price rules to the final price while a collection runs from the cron or the console.
 *
 * Magento declares its own observer for the storefront only, so without this one a product exported from
 * the cron would show its price without the catalog rules, unlike the same product exported over HTTP.
 * The Magento observer itself does the work, it is resolved on use so a store without Magento_CatalogRule
 * never loads it.
 */
class CollectFinalPrice implements ObserverInterface
{
    private const MODULE = 'Magento_CatalogRule';
    private const FRONT_OBSERVER = \Magento\CatalogRule\Observer\ProcessFrontFinalPriceObserver::class;

    /**
     * @var ObserverInterface|null
     */
    private ?ObserverInterface $delegate = null;

    /**
     * @var bool
     */
    private bool $resolved = false;

    /**
     * @param CollectContext $context
     * @param ObjectManagerInterface $objectManager
     * @param ModuleManager $moduleManager
     */
    public function __construct(
        private readonly CollectContext $context,
        private readonly ObjectManagerInterface $objectManager,
        private readonly ModuleManager $moduleManager,
    ) {
    }

    /**
     * Runs the storefront catalog rule observer, only during a collection.
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        if (!$this->context->isActive()) {
            return;
        }
        $delegate = $this->delegate();
        if (null !== $delegate) {
            $delegate->execute($observer);
        }
    }

    /**
     * Returns the Magento storefront observer, null when Magento_CatalogRule is absent or cannot be built.
     *
     * @return ObserverInterface|null
     */
    private function delegate(): ?ObserverInterface
    {
        if (!$this->resolved) {
            $this->resolved = true;
            if ($this->moduleManager->isEnabled(self::MODULE) && class_exists(self::FRONT_OBSERVER)) {
                try {
                    $instance = $this->objectManager->get(self::FRONT_OBSERVER);
                    if ($instance instanceof ObserverInterface) {
                        $this->delegate = $instance;
                    }
                // Without the module the price has no catalog rule, exactly as on the storefront.
                // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
                } catch (\Throwable) {
                }
            }
        }

        return $this->delegate;
    }
}
