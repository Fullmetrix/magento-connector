<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model;

use Psr\Log\LoggerInterface;

/**
 * Reads entities in key order and turns them into NDJSON lines, without touching the HTTP response.
 */
class StreamExporter
{
    public const LINE_TYPES = [
        'orders' => 'order',
        'customers' => 'customer',
        'products' => 'product',
        'categories' => 'category',
        'coupons' => 'coupon',
        'refunds' => 'refund',
    ];
    public const JSON_FLAGS = \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES;
    public const STREAM_BATCH = 1000;
    public const MAX_PAGE_BATCH = 200;

    private const MAX_CONSECUTIVE_FAILURES = 3;

    /**
     * @param EntityPaginator $paginator
     * @param EntitySerializer $serializer
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly EntityPaginator $paginator,
        private readonly EntitySerializer $serializer,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Writes the rows of every entity of the public stream, with its per entity and fatal lines.
     *
     * Returns the row count of each finished entity and whether a query failed for good.
     *
     * @param array $entities
     * @param string|null $since
     * @param int $fromId
     * @param callable $write Receives each line as an array.
     * @return array
     */
    public function stream(array $entities, ?string $since, int $fromId, callable $write): array
    {
        $totalCount = 0;
        $counts = [];
        foreach ($entities as $entity) {
            $count = 0;
            $lastCursor = $fromId;
            $failures = 0;
            while (true) {
                try {
                    $rows = $this->paginator->streamKeyset(
                        $entity,
                        self::STREAM_BATCH,
                        $since,
                        $this->prefetcher($entity),
                        $lastCursor
                    );
                    foreach ($rows as $row) {
                        $payload = $this->serializer->serialize($entity, $row);
                        if (null === $payload) {
                            continue;
                        }
                        $cursor = $this->paginator->cursorValue($entity, $row);
                        $write(['type' => $this->lineType($entity), '_cursor' => $cursor, 'data' => $payload]);
                        $lastCursor = $cursor ?? $lastCursor;
                        $failures = 0;
                        ++$count;
                    }
                    break;
                } catch (\Throwable $e) {
                    $this->logger->critical($e);
                    if (++$failures >= self::MAX_CONSECUTIVE_FAILURES) {
                        $write([
                            'type' => 'fatal',
                            'entity' => $entity,
                            'reason' => 'query_failed',
                            'last_id' => (int) $lastCursor,
                            'sent' => $count,
                        ]);

                        return ['failed' => true, 'counts' => $counts, 'total' => $totalCount];
                    }
                    $this->pauseAfterFailure($failures);
                }
            }
            $write(['type' => 'entity_complete', 'entity' => $entity, 'count' => $count]);
            $counts[$entity] = $count;
            $totalCount += $count;
        }

        return ['failed' => false, 'counts' => $counts, 'total' => $totalCount];
    }

    /**
     * Reads one bounded page of an entity, after the key from_id, and returns its lines with where to resume.
     *
     * Each key is one group. The page stops after a whole group once max_bytes or budget_ms is reached,
     * never before the first group. A row that cannot be serialized or encoded is left out, and the cursor
     * still moves past it. Any failure is thrown: the caller answers 500, never a page declared complete.
     *
     * @param string $entity
     * @param string|null $since
     * @param int $fromId
     * @param int $batch
     * @param int $maxBytes
     * @param int $budgetMs
     * @return array{body: string, count: int, more: bool, cursor: string}
     */
    public function page(string $entity, ?string $since, int $fromId, int $batch, int $maxBytes, int $budgetMs): array
    {
        $started = microtime(true);
        $batch = max(1, min(self::MAX_PAGE_BATCH, $batch));
        $body = '';
        $count = 0;
        $cursor = null;
        $more = false;
        try {
            $rows = $this->paginator->streamKeyset($entity, $batch, $since, $this->prefetcher($entity), $fromId);
            foreach ($rows as $row) {
                $key = $this->paginator->cursorValue($entity, $row);
                if (null === $key) {
                    throw new \UnexpectedValueException('row_without_key');
                }
                $line = $this->encodeRow($entity, $row, $key);
                if (null !== $line) {
                    $body .= $line;
                    ++$count;
                }
                $cursor = $key;
                if (\strlen($body) >= $maxBytes || (microtime(true) - $started) * 1000 >= $budgetMs) {
                    $more = true;
                    break;
                }
            }
        } finally {
            $this->serializer->releaseLoadedEntities();
        }

        return [
            'body' => $body,
            'count' => $count,
            'more' => $more,
            'cursor' => (string) ($cursor ?? $fromId),
        ];
    }

    /**
     * Encodes one entity row exactly as the public stream writes it, null when it cannot be read.
     *
     * @param string $entity
     * @param object $row
     * @param int $key
     * @return string|null
     */
    private function encodeRow(string $entity, object $row, int $key): ?string
    {
        $payload = $this->serializer->serialize($entity, $row);
        if (null === $payload) {
            return null;
        }
        $encoded = json_encode(
            ['type' => $this->lineType($entity), '_cursor' => $key, 'data' => $payload],
            self::JSON_FLAGS
        );

        return false === $encoded ? null : $encoded . "\n";
    }

    /**
     * Returns the callback that frees the previous batch and preloads the related rows of the next one.
     *
     * @param string $entity
     * @return callable
     */
    private function prefetcher(string $entity): callable
    {
        return function (array $ids) use ($entity): void {
            $this->serializer->releaseLoadedEntities();
            $this->serializer->prefetchRelated($entity, $ids);
        };
    }

    /**
     * Returns the NDJSON line type of an entity.
     *
     * @param string $entity
     * @return string
     */
    private function lineType(string $entity): string
    {
        return self::LINE_TYPES[$entity] ?? $entity;
    }

    /**
     * Waits before reading the same page again.
     *
     * @param int $failures
     * @return void
     */
    protected function pauseAfterFailure(int $failures): void
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        sleep(2 * $failures);
    }
}
