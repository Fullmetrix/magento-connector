<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model\Collect;

use Fullmetrix\Connector\Model\StoreSettingsProvider;
use Magento\Framework\App\Area;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\App\Emulation;

/**
 * Runs an export from the cron or the console with the context of the same export served over HTTPS.
 *
 * The configured store becomes the current store with its locale and design, the request is seen as secure
 * when the store has a secure address, so media and product addresses match, and the catalog price rules
 * apply to final prices. Everything is restored afterwards, even on failure.
 */
class CollectEnvironment
{
    private const HTTPS = 'HTTPS';

    /**
     * @param Emulation $emulation
     * @param StoreSettingsProvider $storeSettings
     * @param RequestInterface $request
     * @param CollectContext $context
     */
    public function __construct(
        private readonly Emulation $emulation,
        private readonly StoreSettingsProvider $storeSettings,
        private readonly RequestInterface $request,
        private readonly CollectContext $context,
    ) {
    }

    /**
     * Runs the callback inside the storefront context of the configured store.
     *
     * @param callable $callback
     * @return mixed
     */
    public function run(callable $callback): mixed
    {
        $store = $this->storeSettings->getStore();
        $this->emulation->startEnvironmentEmulation((int) $store->getId(), Area::AREA_FRONTEND, true);
        $secure = false;
        $previousHttps = null;
        try {
            if ($this->request instanceof Http
                && str_starts_with((string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, true), 'https://')
            ) {
                $previousHttps = $this->request->getServer(self::HTTPS);
                $this->request->getServer()->set(self::HTTPS, 'on');
                $secure = true;
            }
            $this->context->setActive(true);

            return $callback();
        } finally {
            $this->context->setActive(false);
            if ($secure) {
                $this->restoreHttps($previousHttps);
            }
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * Puts back the HTTPS server value seen before the export.
     *
     * @param mixed $previous
     * @return void
     */
    private function restoreHttps(mixed $previous): void
    {
        $server = $this->request->getServer();
        if (null === $previous) {
            $server->offsetUnset(self::HTTPS);

            return;
        }
        $server->set(self::HTTPS, $previous);
    }
}
