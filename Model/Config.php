<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\FlagManager;

class Config
{
    public const VERSION = '1.9.0';

    public const FLAG_CONNECTION_CODE = 'fullmetrix_connection_code';
    public const FLAG_CONNECTION_SECRET = 'fullmetrix_connection_secret';
    public const FLAG_REGISTERED = 'fullmetrix_registered';
    public const FLAG_WEBHOOKS_ENABLED = 'fullmetrix_webhooks_enabled';
    public const FLAG_PLUGIN_CONFIG = 'fullmetrix_plugin_config';
    public const FLAG_PLUGIN_CONFIG_AT = 'fullmetrix_plugin_config_at';
    public const FLAG_PLUGIN_CONFIG_FAILED_AT = 'fullmetrix_plugin_config_failed_at';
    public const FLAG_API_BASE_OVERRIDE = 'fullmetrix_api_base';
    public const FLAG_STORE_ID = 'fullmetrix_store_id';
    public const FLAG_INSTALLATION_ID = 'fullmetrix_installation_id';
    public const FLAG_REFRESH_ALL_PRODUCTS = 'fullmetrix_refresh_all_products';
    public const FLAG_LAST_SYNC = 'fullmetrix_last_sync';
    public const FLAG_SYNC_IN_PROGRESS = 'fullmetrix_sync_in_progress';
    public const FLAG_QUEUE_PURGED_AT = 'fullmetrix_queue_purged_at';
    public const FLAG_COMMAND_NONCES = 'fullmetrix_command_nonces';
    public const FLAG_TRACKER_SYNC = 'fullmetrix_tracker_sync';
    public const FLAG_MODULE_VERSION = 'fullmetrix_module_version';
    public const FLAG_COLLECT = 'fullmetrix_collect';
    public const FLAG_COLLECT_ROWS = 'fullmetrix_collect_rows';
    public const COLLECT_BOOST_SECONDS = 900;
    public const NONCE_STORED = 'stored';
    public const NONCE_REPLAYED = 'replayed';
    public const NONCE_FAILED = 'failed';

    private const XML_PATH_API_BASE = 'fullmetrix/general/api_base';
    private const XML_PATH_SIGNATURE_V1 = 'fullmetrix/security/signature_v1';
    private const XML_PATH_PAGE_CACHE_TTL = 'system/full_page_cache/ttl';
    private const LOCAL_SCRIPT_KEY = '_fullmetrixLocalScript';
    private const TAG_SETTINGS_KEY = '_fullmetrixTag';
    private const RESERVED_KEYS = [self::LOCAL_SCRIPT_KEY, self::TAG_SETTINGS_KEY];
    private const DEFAULT_PAGE_CACHE_TTL_SECONDS = 86400;
    private const COMMAND_NONCES_KEPT = 64;
    private const CONFIG_TTL_SECONDS = 1800;
    private const CONFIG_FAILURE_TTL_SECONDS = 300;
    private const SYNC_STALE_AFTER_SECONDS = 600;
    private const FLAG_CACHE_TTL_SECONDS = 60;

    /**
     * @var array
     */
    private array $flags = [];

    /**
     * @var array
     */
    private array $flagsReadAt = [];

    /**
     * @param FlagManager $flagManager
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly FlagManager $flagManager,
        private readonly ScopeConfigInterface $scopeConfig,
    ) {
    }

    /**
     * Returns the Fullmetrix plugin API base URL.
     *
     * @return string
     */
    public function getApiBase(): string
    {
        $override = $this->readFlag(self::FLAG_API_BASE_OVERRIDE);
        if (\is_string($override) && '' !== trim($override)) {
            return rtrim(trim($override), '/');
        }
        $configured = (string) $this->scopeConfig->getValue(self::XML_PATH_API_BASE);

        return rtrim('' !== trim($configured) ? trim($configured) : 'https://fullmetrix.com/api/plugin', '/');
    }

    /**
     * Returns the origin of the Fullmetrix application.
     *
     * @return string
     */
    public function getAppOrigin(): string
    {
        $base = $this->getApiBase();
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        $parts = parse_url($base);
        if (false === $parts || empty($parts['host'])) {
            return 'https://fullmetrix.com';
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }

    /**
     * Returns the connection code entered by the merchant.
     *
     * @return string
     */
    public function getConnectionCode(): string
    {
        $value = $this->readFlag(self::FLAG_CONNECTION_CODE);

        return \is_string($value) ? $value : '';
    }

    /**
     * Returns the shared secret used to sign requests.
     *
     * @return string
     */
    public function getConnectionSecret(): string
    {
        $value = $this->readFlag(self::FLAG_CONNECTION_SECRET);

        return \is_string($value) ? $value : '';
    }

    /**
     * Tells whether the store is paired with a Fullmetrix account.
     *
     * @return bool
     */
    public function isRegistered(): bool
    {
        return (bool) $this->readFlag(self::FLAG_REGISTERED)
            && '' !== $this->getConnectionCode()
            && '' !== $this->getConnectionSecret();
    }

    /**
     * Tells whether the local emergency setting re-enables v1 signatures.
     *
     * @return bool
     */
    public function allowsSignatureV1(): bool
    {
        return '1' === (string) $this->scopeConfig->getValue(self::XML_PATH_SIGNATURE_V1);
    }

    /**
     * Records a command nonce and tells whether it was stored, already used or not storable.
     *
     * @param string $nonce
     * @return string
     */
    public function rememberCommandNonce(string $nonce): string
    {
        try {
            $seen = $this->flagManager->getFlagData(self::FLAG_COMMAND_NONCES);
            $seen = \is_array($seen) ? $seen : [];
            if (\in_array($nonce, $seen, true)) {
                return self::NONCE_REPLAYED;
            }
            $seen[] = $nonce;
            $saved = $this->flagManager->saveFlag(
                self::FLAG_COMMAND_NONCES,
                array_values(\array_slice($seen, -self::COMMAND_NONCES_KEPT))
            );
        } catch (\Throwable) {
            return self::NONCE_FAILED;
        }

        return false === $saved ? self::NONCE_FAILED : self::NONCE_STORED;
    }

    /**
     * Tells whether webhooks may be sent.
     *
     * @return bool
     */
    public function areWebhooksEnabled(): bool
    {
        $value = $this->readFlag(self::FLAG_WEBHOOKS_ENABLED);

        return null === $value ? true : (bool) $value;
    }

    /**
     * Tells whether the connector is registered and allowed to send data.
     *
     * @return bool
     */
    public function isActive(): bool
    {
        return $this->isRegistered() && $this->areWebhooksEnabled();
    }

    /**
     * Stores the credentials returned by Fullmetrix after pairing.
     *
     * @param string $code
     * @param string $secret
     * @param int $storeId
     * @return void
     */
    public function saveConnection(string $code, string $secret, int $storeId): void
    {
        $this->writeFlag(self::FLAG_CONNECTION_CODE, $code);
        $this->writeFlag(self::FLAG_CONNECTION_SECRET, $secret);
        $this->writeFlag(self::FLAG_REGISTERED, true);
        $this->writeFlag(self::FLAG_WEBHOOKS_ENABLED, true);
        $this->writeFlag(self::FLAG_STORE_ID, $storeId);
        $this->removeFlag(self::FLAG_PLUGIN_CONFIG);
        $this->removeFlag(self::FLAG_PLUGIN_CONFIG_AT);
        $this->writeFlag(self::FLAG_COLLECT, [
            'version' => self::VERSION,
            'boost_until' => time() + self::COLLECT_BOOST_SECONDS,
        ]);
    }

    /**
     * Returns a stable identifier for a store view of this installation.
     *
     * @param int $storeId
     * @return string
     */
    public function getStoreCanonicalId(int $storeId): string
    {
        $installationId = $this->readFlag(self::FLAG_INSTALLATION_ID);
        if (!\is_string($installationId) || '' === $installationId) {
            $installationId = bin2hex(random_bytes(16));
            $this->writeFlag(self::FLAG_INSTALLATION_ID, $installationId);
        }

        return hash('sha256', $installationId . ':' . $storeId);
    }

    /**
     * Erases every trace of the current connection.
     *
     * @return void
     */
    public function clearConnection(): void
    {
        $this->removeFlag(self::FLAG_CONNECTION_CODE);
        $this->removeFlag(self::FLAG_CONNECTION_SECRET);
        $this->removeFlag(self::FLAG_REGISTERED);
        $this->removeFlag(self::FLAG_STORE_ID);
        $this->removeFlag(self::FLAG_PLUGIN_CONFIG);
        $this->removeFlag(self::FLAG_PLUGIN_CONFIG_AT);
        $this->removeFlag(self::FLAG_PLUGIN_CONFIG_FAILED_AT);
        $this->removeFlag(self::FLAG_REFRESH_ALL_PRODUCTS);
        $this->removeFlag(self::FLAG_LAST_SYNC);
        $this->removeFlag(self::FLAG_SYNC_IN_PROGRESS);
        $this->removeFlag(self::FLAG_TRACKER_SYNC);
        $this->removeFlag(self::FLAG_COLLECT);
        $this->removeFlag(self::FLAG_COLLECT_ROWS);
    }

    /**
     * Records that an export has started.
     *
     * @param string $syncType
     * @return void
     */
    public function markSyncStarted(string $syncType): void
    {
        $this->writeFlag(self::FLAG_SYNC_IN_PROGRESS, [
            'started_at' => time(),
            'type' => $syncType,
        ]);
    }

    /**
     * Records the row counts of a finished export.
     *
     * @param array $counts
     * @return void
     */
    public function markSyncCompleted(array $counts): void
    {
        $previous = $this->readFlag(self::FLAG_LAST_SYNC);
        $entities = \is_array($previous) && \is_array($previous['entities'] ?? null)
            ? $previous['entities']
            : [];

        foreach ($counts as $entity => $count) {
            $entities[$entity] = (int) $count;
        }

        $this->writeFlag(self::FLAG_LAST_SYNC, [
            'completed_at' => time(),
            'entities' => $entities,
        ]);
        $this->removeFlag(self::FLAG_SYNC_IN_PROGRESS);
    }

    /**
     * Tells whether an export is running, clearing the flag once it goes stale.
     *
     * @return bool
     */
    public function isSyncInProgress(): bool
    {
        $value = $this->readFlag(self::FLAG_SYNC_IN_PROGRESS);
        if (!\is_array($value)) {
            return false;
        }

        $startedAt = (int) ($value['started_at'] ?? 0);
        if ($startedAt <= 0 || (time() - $startedAt) > self::SYNC_STALE_AFTER_SECONDS) {
            $this->removeFlag(self::FLAG_SYNC_IN_PROGRESS);

            return false;
        }

        return true;
    }

    /**
     * Returns the row count exported per entity during the last sync.
     *
     * @return array
     */
    public function getLastSyncEntities(): array
    {
        $value = $this->readFlag(self::FLAG_LAST_SYNC);
        if (!\is_array($value) || !\is_array($value['entities'] ?? null)) {
            return [];
        }

        $entities = [];
        foreach ($value['entities'] as $entity => $count) {
            $entities[(string) $entity] = (int) $count;
        }

        return $entities;
    }

    /**
     * Tells whether at least one export has completed.
     *
     * @return bool
     */
    public function hasCompletedSync(): bool
    {
        $value = $this->readFlag(self::FLAG_LAST_SYNC);

        return \is_array($value) && (int) ($value['completed_at'] ?? 0) > 0;
    }

    /**
     * Returns the plugin configuration pulled from Fullmetrix, if still fresh.
     *
     * @return ?array
     */
    public function getCachedPluginConfig(): ?array
    {
        $storedAt = (int) $this->readFlag(self::FLAG_PLUGIN_CONFIG_AT);
        if (0 === $storedAt || (time() - $storedAt) > self::CONFIG_TTL_SECONDS) {
            return null;
        }

        return $this->getStalePluginConfig();
    }

    /**
     * Returns the last plugin configuration pulled, however old it is.
     *
     * @return ?array
     */
    public function getStalePluginConfig(): ?array
    {
        $data = $this->readFlag(self::FLAG_PLUGIN_CONFIG);
        if (!\is_array($data)) {
            return null;
        }
        foreach (self::RESERVED_KEYS as $key) {
            unset($data[$key]);
        }

        return [] === $data ? null : $data;
    }

    /**
     * Tells whether a failed configuration fetch should not be retried yet.
     *
     * @return bool
     */
    public function isPluginConfigFetchOnCooldown(): bool
    {
        $failedAt = (int) $this->readFlag(self::FLAG_PLUGIN_CONFIG_FAILED_AT);

        return $failedAt > 0 && (time() - $failedAt) < self::CONFIG_FAILURE_TTL_SECONDS;
    }

    /**
     * Stores the plugin configuration pulled from Fullmetrix.
     *
     * @param array $config
     * @return void
     */
    public function savePluginConfig(array $config): void
    {
        $stored = $this->readStoredReserved();
        foreach (self::RESERVED_KEYS as $key) {
            unset($config[$key]);
            if (\is_array($stored[$key] ?? null) && [] !== $stored[$key]) {
                $config[$key] = $stored[$key];
            }
        }
        $this->writeFlag(self::FLAG_PLUGIN_CONFIG, $config);
        $this->writeFlag(self::FLAG_PLUGIN_CONFIG_AT, time());
        $this->removeFlag(self::FLAG_PLUGIN_CONFIG_FAILED_AT);
    }

    /**
     * Returns the state of the tracker file served from the store, kept beside the plugin configuration.
     *
     * The storefront already reads the plugin configuration, so the tag decision costs no extra query.
     *
     * @return array
     */
    public function getLocalScript(): array
    {
        $data = $this->readFlag(self::FLAG_PLUGIN_CONFIG);
        $state = \is_array($data) ? ($data[self::LOCAL_SCRIPT_KEY] ?? null) : null;

        return \is_array($state) ? $state : [];
    }

    /**
     * Stores the state of the tracker file without touching the freshness of the plugin configuration.
     *
     * @param array $state
     * @return void
     */
    public function saveLocalScript(array $state): void
    {
        $this->saveReserved(self::LOCAL_SCRIPT_KEY, $state);
    }

    /**
     * Tells whether the storefront tracker is enabled, from the last configuration the cron pulled.
     *
     * @return bool
     */
    public function isTrackerEnabled(): bool
    {
        $pluginConfig = $this->getStalePluginConfig();
        if (null === $pluginConfig) {
            return true;
        }

        return !\array_key_exists('trackerEnabled', $pluginConfig) || false !== $pluginConfig['trackerEnabled'];
    }

    /**
     * Returns the tag settings pushed by Fullmetrix: keeper switch, lifetime, opaque key and sending origin.
     *
     * @return array
     */
    public function getTagSettings(): array
    {
        $data = $this->readFlag(self::FLAG_PLUGIN_CONFIG);

        return TagSettings::normalize(\is_array($data) ? ($data[self::TAG_SETTINGS_KEY] ?? null) : null);
    }

    /**
     * Stores the tag settings without touching the freshness of the plugin configuration.
     *
     * @param array $settings
     * @return void
     */
    public function saveTagSettings(array $settings): void
    {
        $this->saveReserved(self::TAG_SETTINGS_KEY, [] === $settings ? [] : TagSettings::normalize($settings));
    }

    /**
     * Writes one module owned entry beside the plugin configuration.
     *
     * @param string $key
     * @param array $value
     * @return void
     */
    private function saveReserved(string $key, array $value): void
    {
        $data = $this->flagManager->getFlagData(self::FLAG_PLUGIN_CONFIG);
        $data = \is_array($data) ? $data : [];
        if ([] === $value) {
            unset($data[$key]);
        } else {
            $data[$key] = $value;
        }
        if ([] === $data) {
            $this->removeFlag(self::FLAG_PLUGIN_CONFIG);

            return;
        }
        $this->writeFlag(self::FLAG_PLUGIN_CONFIG, $data);
    }

    /**
     * Returns the circuit breaker state of the tracker file refresh.
     *
     * @return array
     */
    public function getTrackerSync(): array
    {
        $value = $this->readFlag(self::FLAG_TRACKER_SYNC);

        return \is_array($value) ? $value : [];
    }

    /**
     * Stores the circuit breaker state of the tracker file refresh.
     *
     * @param array $state
     * @return void
     */
    public function saveTrackerSync(array $state): void
    {
        $this->writeFlag(self::FLAG_TRACKER_SYNC, $state);
    }

    /**
     * Forgets the tracker file state and its circuit breaker.
     *
     * @return void
     */
    public function forgetLocalScript(): void
    {
        $this->saveLocalScript([]);
        $this->saveTagSettings([]);
        $this->removeFlag(self::FLAG_TRACKER_SYNC);
    }

    /**
     * Returns the module version that last ran the tracker refresh, empty before 1.8.0.
     *
     * @return string
     */
    public function getModuleVersion(): string
    {
        $version = $this->readFlag(self::FLAG_MODULE_VERSION);

        return \is_string($version) ? $version : '';
    }

    /**
     * Records the module version that runs the tracker refresh.
     *
     * @param string $version
     * @return void
     */
    public function saveModuleVersion(string $version): void
    {
        $this->writeFlag(self::FLAG_MODULE_VERSION, $version);
    }

    /**
     * Returns the collection schedule and circuit breaker, read from the flag table on every call.
     *
     * @return array
     */
    public function getCollectState(): array
    {
        $value = $this->flagManager->getFlagData(self::FLAG_COLLECT);

        return \is_array($value) ? $value : [];
    }

    /**
     * Stores the collection schedule and circuit breaker.
     *
     * @param array $state
     * @return void
     */
    public function saveCollectState(array $state): void
    {
        $this->writeFlag(self::FLAG_COLLECT, $state);
    }

    /**
     * Returns the rows counted so far per entity by the collection, to report the last sync.
     *
     * @return array
     */
    public function getCollectRows(): array
    {
        $value = $this->flagManager->getFlagData(self::FLAG_COLLECT_ROWS);

        return \is_array($value) ? $value : [];
    }

    /**
     * Stores the rows counted so far per entity by the collection.
     *
     * @param array $rows
     * @return void
     */
    public function saveCollectRows(array $rows): void
    {
        $this->writeFlag(self::FLAG_COLLECT_ROWS, $rows);
    }

    /**
     * Returns the connection code read from the flag table, bypassing the one minute cache.
     *
     * @return string
     */
    public function freshConnectionCode(): string
    {
        $value = $this->flagManager->getFlagData(self::FLAG_CONNECTION_CODE);

        return \is_string($value) && (bool) $this->flagManager->getFlagData(self::FLAG_REGISTERED) ? $value : '';
    }

    /**
     * Returns how long the full page cache keeps a page, which bounds how long an old tag stays served.
     *
     * @return int
     */
    public function getPageCacheTtl(): int
    {
        $ttl = (int) $this->scopeConfig->getValue(self::XML_PATH_PAGE_CACHE_TTL);

        return $ttl > 0 ? $ttl : self::DEFAULT_PAGE_CACHE_TTL_SECONDS;
    }

    /**
     * Records that pulling the plugin configuration failed.
     *
     * @return void
     */
    public function markPluginConfigFetchFailed(): void
    {
        $this->writeFlag(self::FLAG_PLUGIN_CONFIG_FAILED_AT, time());
    }

    /**
     * Overrides the API base URL, or clears the override.
     *
     * @param string|null $apiBase
     * @return void
     */
    public function setApiBaseOverride(?string $apiBase): void
    {
        if (null === $apiBase || '' === trim($apiBase)) {
            $this->removeFlag(self::FLAG_API_BASE_OVERRIDE);

            return;
        }
        $this->writeFlag(self::FLAG_API_BASE_OVERRIDE, rtrim(trim($apiBase), '/'));
    }

    /**
     * Asks the next export to resend every product.
     *
     * @return void
     */
    public function markAllProductsForRefresh(): void
    {
        if ($this->isRegistered()) {
            $this->writeFlag(self::FLAG_REFRESH_ALL_PRODUCTS, time());
        }
    }

    /**
     * Tells whether every product must be resent.
     *
     * @return bool
     */
    public function shouldRefreshAllProducts(): bool
    {
        return (bool) $this->readFlag(self::FLAG_REFRESH_ALL_PRODUCTS);
    }

    /**
     * Clears the request to resend every product.
     *
     * @return void
     */
    public function clearAllProductsRefresh(): void
    {
        $this->removeFlag(self::FLAG_REFRESH_ALL_PRODUCTS);
    }

    /**
     * Clears the request to resend every product only when it was made before the given time.
     *
     * A request made later, or stored without its time, is kept for the next export.
     *
     * @param int $before
     * @return bool
     */
    public function clearAllProductsRefreshRequestedBefore(int $before): bool
    {
        $requestedAt = $this->flagManager->getFlagData(self::FLAG_REFRESH_ALL_PRODUCTS);
        if (null === $requestedAt) {
            unset($this->flags[self::FLAG_REFRESH_ALL_PRODUCTS]);

            return true;
        }
        if (!\is_int($requestedAt) || $requestedAt <= 0 || $requestedAt >= $before) {
            return false;
        }
        $this->removeFlag(self::FLAG_REFRESH_ALL_PRODUCTS);

        return true;
    }

    /**
     * Returns when the webhook queue was last purged, 0 when never.
     *
     * @return int
     */
    public function getQueuePurgedAt(): int
    {
        return (int) $this->readFlag(self::FLAG_QUEUE_PURGED_AT);
    }

    /**
     * Records that the webhook queue has just been purged.
     *
     * @return void
     */
    public function markQueuePurged(): void
    {
        $this->writeFlag(self::FLAG_QUEUE_PURGED_AT, time());
    }

    /**
     * Returns the store view chosen at pairing, 0 when none.
     *
     * @return int
     */
    public function getConfiguredStoreId(): int
    {
        return (int) $this->readFlag(self::FLAG_STORE_ID);
    }

    /**
     * Reads the module owned entries straight from the flag table, so a concurrent write is not lost.
     *
     * @return array
     */
    private function readStoredReserved(): array
    {
        try {
            $data = $this->flagManager->getFlagData(self::FLAG_PLUGIN_CONFIG);
        } catch (\Throwable) {
            $data = $this->readFlag(self::FLAG_PLUGIN_CONFIG);
        }

        return \is_array($data) ? array_intersect_key($data, array_flip(self::RESERVED_KEYS)) : [];
    }

    /**
     * Reads a flag at most once a minute, the flag table has no cache of its own.
     *
     * Long lived processes (queue consumers, application server) see a pairing or a disconnection
     * within a minute.
     *
     * @param string $code
     * @return mixed
     */
    private function readFlag(string $code): mixed
    {
        $now = time();
        if (!\array_key_exists($code, $this->flags)
            || $now - ($this->flagsReadAt[$code] ?? 0) >= self::FLAG_CACHE_TTL_SECONDS
        ) {
            $this->flags[$code] = $this->flagManager->getFlagData($code);
            $this->flagsReadAt[$code] = $now;
        }

        return $this->flags[$code];
    }

    /**
     * Writes a flag and keeps the request cache in step.
     *
     * @param string $code
     * @param mixed $value
     * @return void
     */
    private function writeFlag(string $code, mixed $value): void
    {
        unset($this->flags[$code]);
        $this->flagManager->saveFlag($code, $value);
        $this->flags[$code] = $value;
        $this->flagsReadAt[$code] = time();
    }

    /**
     * Deletes a flag and keeps the request cache in step.
     *
     * @param string $code
     * @return void
     */
    private function removeFlag(string $code): void
    {
        unset($this->flags[$code]);
        $this->flagManager->deleteFlag($code);
        $this->flags[$code] = null;
        $this->flagsReadAt[$code] = time();
    }
}
