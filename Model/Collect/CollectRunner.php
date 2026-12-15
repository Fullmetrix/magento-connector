<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model\Collect;

use Fullmetrix\Connector\Model\Config;
use Fullmetrix\Connector\Model\StoreSettingsProvider;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Lock\LockManagerInterface;

/**
 * One collection pass: claim, execute, push, until Fullmetrix has nothing more to ask or the time is up.
 */
class CollectRunner
{
    public const SRC_CRON = 'cron';
    public const SRC_CLI = 'cli';

    public const OUTCOME_DISCONNECTED = 'disconnected';
    public const OUTCOME_PAUSED = 'paused';
    public const OUTCOME_NOT_DUE = 'not_due';
    public const OUTCOME_LOCKED = 'locked';
    public const OUTCOME_DONE = 'done';
    public const OUTCOME_FAILED = 'failed';

    public const BUDGET_MS = 50000;

    private const LOCK_NAME = 'fullmetrix_collect';
    private const MIN_RUN_MS = 1500;
    private const RESERVED_MS = 1000;
    private const MIN_POLL_SECONDS = 30;
    private const MAX_POLL_SECONDS = 3600;
    private const ACTIVE_POLL_SECONDS = 60;
    private const FAILED_RETRY_SECONDS = 60;
    private const FAILURES_BEFORE_PAUSE = 3;
    private const PAUSE_SECONDS = 300;
    private const PUSH_RETRY_DELAY_MS = 2000;
    private const DUE_SLACK_SECONDS = 5;
    private const GZIP_LEVEL = 5;

    /**
     * @param Config $config
     * @param CollectClient $client
     * @param RequestExecutor $executor
     * @param CollectEnvironment $environment
     * @param LockManagerInterface $lockManager
     * @param StoreSettingsProvider $storeSettings
     * @param ProductMetadataInterface $productMetadata
     * @param Clock $clock
     */
    public function __construct(
        private readonly Config $config,
        private readonly CollectClient $client,
        private readonly RequestExecutor $executor,
        private readonly CollectEnvironment $environment,
        private readonly LockManagerInterface $lockManager,
        private readonly StoreSettingsProvider $storeSettings,
        private readonly ProductMetadataInterface $productMetadata,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Runs a pass when one is due, or right away when forced from the console.
     *
     * @param string $src
     * @param bool $force
     * @return string One of the OUTCOME_* constants.
     */
    public function run(string $src, bool $force = false): string
    {
        if (!$this->config->isRegistered()) {
            return self::OUTCOME_DISCONNECTED;
        }
        $start = $this->clock->now();
        $now = (int) $start;
        $state = $this->config->getCollectState();
        if (Config::VERSION !== ($state['version'] ?? null)) {
            $state = ['version' => Config::VERSION, 'boost_until' => $now + Config::COLLECT_BOOST_SECONDS];
            $this->config->saveCollectState($state);
        }
        if (!$force && (int) ($state['paused_until'] ?? 0) > $now) {
            return self::OUTCOME_PAUSED;
        }
        if (!$force && (int) ($state['next_at'] ?? 0) > $now + self::DUE_SLACK_SECONDS) {
            return self::OUTCOME_NOT_DUE;
        }
        if (!$this->lockManager->lock(self::LOCK_NAME, 0)) {
            return self::OUTCOME_LOCKED;
        }
        try {
            $code = $this->config->getConnectionCode();
            try {
                $result = $this->pass($src, $start, $code);
            } catch (\Throwable) {
                $result = ['outcome' => self::OUTCOME_FAILED, 'poll' => self::ACTIVE_POLL_SECONDS, 'pending' => true];
            }
            if (self::OUTCOME_DISCONNECTED === $result['outcome'] || $this->config->freshConnectionCode() !== $code) {
                return self::OUTCOME_DISCONNECTED;
            }
            $this->config->saveCollectState($this->schedule($state, $result, (int) $this->clock->now()));

            return $result['outcome'];
        } finally {
            $this->lockManager->unlock(self::LOCK_NAME);
        }
    }

    /**
     * Claims, then executes and pushes each request the answers carry.
     *
     * @param string $src
     * @param float $start
     * @param string $code
     * @return array{outcome: string, poll: int, pending: bool}
     */
    private function pass(string $src, float $start, string $code): array
    {
        $deadline = $start + self::BUDGET_MS / 1000;
        $pass = bin2hex(random_bytes(16));
        $claim = $this->client->claim([
            'v' => 1,
            'pass' => $pass,
            'src' => $src,
            'left_ms' => $this->leftMs($deadline),
            'module_version' => Config::VERSION,
            'platform_version' => (string) $this->productMetadata->getVersion(),
            'php_version' => \PHP_VERSION,
            'site_url' => $this->storeSettings->getSiteUrl(),
        ], $this->leftMs($deadline));
        if (!$claim['ok']) {
            return ['outcome' => self::OUTCOME_FAILED, 'poll' => self::ACTIVE_POLL_SECONDS, 'pending' => false];
        }
        $request = $claim['reply']['request'];
        $poll = $claim['reply']['poll_after_s'];
        while (null !== $request) {
            $leftMs = $this->leftMs($deadline);
            if ($leftMs < self::MIN_RUN_MS) {
                return ['outcome' => self::OUTCOME_DONE, 'poll' => $poll, 'pending' => true];
            }
            $request['budget_ms'] = max(1, min((int) $request['budget_ms'], $leftMs - self::RESERVED_MS));
            if ($this->config->freshConnectionCode() !== $code) {
                return ['outcome' => self::OUTCOME_DISCONNECTED, 'poll' => $poll, 'pending' => false];
            }
            $result = $this->environment->run(fn (): array => $this->executor->execute($request));
            if ($this->config->freshConnectionCode() !== $code) {
                return ['outcome' => self::OUTCOME_DISCONNECTED, 'poll' => $poll, 'pending' => false];
            }
            $push = $this->push($request, $result, $pass, $src, $deadline);
            if (!$push['ok']) {
                return ['outcome' => self::OUTCOME_FAILED, 'poll' => self::ACTIVE_POLL_SECONDS, 'pending' => true];
            }
            $request = $push['reply']['request'];
            $poll = $push['reply']['poll_after_s'];
        }

        return ['outcome' => self::OUTCOME_DONE, 'poll' => $poll, 'pending' => false];
    }

    /**
     * Pushes a result, and the same page once more after a short wait when the API cannot be reached.
     *
     * @param array $request
     * @param array $result
     * @param string $pass
     * @param string $src
     * @param float $deadline
     * @return array{ok: bool, retryable: bool, reply: array|null}
     */
    private function push(array $request, array $result, string $pass, string $src, float $deadline): array
    {
        $body = $result['body'];
        $encoding = 'none';
        if (\function_exists('gzencode')) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $compressed = gzencode($body, self::GZIP_LEVEL);
            if (\is_string($compressed)) {
                $body = $compressed;
                $encoding = 'gzip';
            }
        }
        $attempt = function () use ($request, $result, $pass, $src, $deadline, $body, $encoding): array {
            $leftMs = $this->leftMs($deadline);

            return $this->client->push([
                'rid' => (string) $request['id'],
                'pass' => $pass,
                'src' => $src,
                'left_ms' => $leftMs,
                'status' => $result['status'],
                'enc' => $encoding,
                'count' => $result['count'],
                'more' => $result['more'] ? '1' : '0',
                'cursor' => $result['cursor'],
            ], $body, $leftMs);
        };
        $push = $attempt();
        if ($push['ok'] || !$push['retryable']) {
            return $push;
        }
        $this->clock->sleep(self::PUSH_RETRY_DELAY_MS);

        return $attempt();
    }

    /**
     * Computes when the next pass is due and keeps the circuit breaker of the collection.
     *
     * @param array $state
     * @param array $result
     * @param int $now
     * @return array
     */
    private function schedule(array $state, array $result, int $now): array
    {
        $boosted = (int) ($state['boost_until'] ?? 0) > $now;
        $next = [
            'version' => Config::VERSION,
            'boost_until' => $boosted ? (int) $state['boost_until'] : 0,
        ];
        if (self::OUTCOME_FAILED === $result['outcome']) {
            $failures = (int) ($state['failures'] ?? 0) + 1;
            $next['next_at'] = $now + self::FAILED_RETRY_SECONDS;
            if ($failures >= self::FAILURES_BEFORE_PAUSE) {
                $next['paused_until'] = $now + self::PAUSE_SECONDS;
                $failures = 0;
            }
            $next['failures'] = $failures;

            return $next;
        }
        $poll = max(self::MIN_POLL_SECONDS, min(self::MAX_POLL_SECONDS, (int) $result['poll']));
        $soon = $boosted || $result['pending'] || $poll <= self::ACTIVE_POLL_SECONDS;
        $next['next_at'] = $soon ? 0 : $now + $poll;
        $next['failures'] = 0;

        return $next;
    }

    /**
     * Returns the time left in this pass.
     *
     * @param float $deadline
     * @return int
     */
    private function leftMs(float $deadline): int
    {
        return max(0, (int) floor(($deadline - $this->clock->now()) * 1000));
    }
}
