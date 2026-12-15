<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model;

class ConnectorCommandHandler
{
    /**
     * @param CouponCommandHandler $couponCommandHandler
     * @param Config $config
     */
    public function __construct(
        private readonly CouponCommandHandler $couponCommandHandler,
        private readonly Config $config,
    ) {
    }

    /**
     * Handles the.
     *
     * @param string $action
     * @param array $payload
     * @return array
     */
    public function handle(string $action, array $payload): array
    {
        if ('sync.products.acknowledge' === $action) {
            if (!\array_key_exists('requested_before', $payload)) {
                $this->config->clearAllProductsRefresh();

                return ['success' => true, 'data' => ['acknowledged' => true]];
            }
            $before = \is_string($payload['requested_before']) ? strtotime($payload['requested_before']) : false;
            $cleared = false !== $before && $this->config->clearAllProductsRefreshRequestedBefore($before);

            return ['success' => true, 'data' => ['acknowledged' => $cleared]];
        }

        return $this->couponCommandHandler->handle($action, $payload);
    }
}
