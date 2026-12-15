<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model\Collect;

/**
 * Tells the collection observers whether a collection request is being executed in this process.
 */
class CollectContext
{
    /**
     * @var bool
     */
    private bool $active = false;

    /**
     * Tells whether a collection request is being executed.
     *
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Marks the start or the end of a collection request.
     *
     * @param bool $active
     * @return void
     */
    public function setActive(bool $active): void
    {
        $this->active = $active;
    }
}
