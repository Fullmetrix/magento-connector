<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Cron;

use Fullmetrix\Connector\Model\Collect\CollectRunner;

class Collect
{
    /**
     * @param CollectRunner $runner
     */
    public function __construct(
        private readonly CollectRunner $runner,
    ) {
    }

    /**
     * Answers what Fullmetrix asks for when a pass is due, and returns at once otherwise.
     *
     * @return void
     */
    public function execute(): void
    {
        try {
            $this->runner->run(CollectRunner::SRC_CRON);
        // The schedule and the circuit breaker are kept by the runner, the next minute retries.
        // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock
        } catch (\Throwable) {
        }
    }
}
