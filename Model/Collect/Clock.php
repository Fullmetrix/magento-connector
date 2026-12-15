<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model\Collect;

/**
 * Time source of the collection loop.
 */
class Clock
{
    /**
     * Returns the current time in seconds.
     *
     * @return float
     */
    public function now(): float
    {
        return microtime(true);
    }

    /**
     * Waits before sending a page again.
     *
     * @param int $milliseconds
     * @return void
     */
    public function sleep(int $milliseconds): void
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        usleep($milliseconds * 1000);
    }
}
