<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model\Collect;

use Fullmetrix\Connector\Model\Config;
use Fullmetrix\Connector\Model\ConnectorCommandHandler;
use Fullmetrix\Connector\Model\EntityPaginator;
use Fullmetrix\Connector\Model\StreamExporter;
use Psr\Log\LoggerInterface;

/**
 * Executes one collection request from a closed list and returns what to push.
 */
class RequestExecutor
{
    public const ALLOWED_COMMANDS = ['sync.products.acknowledge'];

    private const STREAM_PREFIX = 'stream/';
    private const DEFAULT_UPDATED_LIMIT = 200000;

    /**
     * @param StreamExporter $exporter
     * @param EntityPaginator $paginator
     * @param ConnectorCommandHandler $commandHandler
     * @param LoggerInterface $logger
     * @param Config $config
     */
    public function __construct(
        private readonly StreamExporter $exporter,
        private readonly EntityPaginator $paginator,
        private readonly ConnectorCommandHandler $commandHandler,
        private readonly LoggerInterface $logger,
        private readonly Config $config,
    ) {
    }

    /**
     * Runs the request, never throws: a failure becomes a 500 with a short message.
     *
     * @param array $request
     * @return array{status: int, body: string, count: int, more: bool, cursor: string}
     */
    public function execute(array $request): array
    {
        try {
            return $this->dispatch($request);
        } catch (\Throwable $e) {
            $this->logger->critical($e);

            return $this->json(['success' => false, 'error' => $this->shortError($e)], 500);
        }
    }

    /**
     * Routes the request to its handler.
     *
     * @param array $request
     * @return array
     */
    private function dispatch(array $request): array
    {
        $op = (string) $request['op'];
        $query = $request['query'];
        if ('counts' === $op) {
            return $this->json(['success' => true, 'counts' => $this->paginator->countAll()], 200);
        }
        if ('updated' === $op) {
            return $this->updated($query);
        }
        if ('command' === $op) {
            return $this->command((string) ($request['body'] ?? ''));
        }
        if (str_starts_with($op, self::STREAM_PREFIX)) {
            return $this->streamPage(substr($op, \strlen(self::STREAM_PREFIX)), $query, $request);
        }

        return $this->json(['success' => false, 'error' => 'unknown_op'], 400);
    }

    /**
     * Lists the recently updated rows, as the updated route does.
     *
     * @param array $query
     * @return array
     */
    private function updated(array $query): array
    {
        $type = (string) ($query['type'] ?? 'orders');
        if (!$this->paginator->isSupported($type)) {
            return $this->json(['success' => false, 'error' => 'unknown_entity'], 400);
        }
        $items = $this->paginator->recentlyUpdated(
            $type,
            max(0, (int) ($query['days'] ?? 30)),
            max(0, (int) ($query['hours'] ?? 0)),
            max(1, (int) ($query['limit'] ?? self::DEFAULT_UPDATED_LIMIT)),
            max(0, (int) ($query['offset'] ?? 0))
        );

        return $this->json(['success' => true, 'type' => $type, 'count' => \count($items), 'items' => $items], 200);
    }

    /**
     * Runs the only command allowed during a collection.
     *
     * @param string $body
     * @return array
     */
    private function command(string $body): array
    {
        $decoded = json_decode($body, true);
        $action = \is_array($decoded) ? (string) ($decoded['action'] ?? '') : '';
        if (!\in_array($action, self::ALLOWED_COMMANDS, true)) {
            return $this->json(['success' => false, 'error' => 'command_refused'], 400);
        }
        $payload = \is_array($decoded['payload'] ?? null) ? $decoded['payload'] : [];
        $result = $this->commandHandler->handle($action, [
            'requested_before' => (string) ($payload['requested_before'] ?? ''),
        ]);

        return $this->json($result, !empty($result['success']) ? 200 : 400);
    }

    /**
     * Reads one page of an entity stream.
     *
     * @param string $entity
     * @param array $query
     * @param array $request
     * @return array
     */
    private function streamPage(string $entity, array $query, array $request): array
    {
        if (!$this->paginator->isSupported($entity)) {
            return $this->json(['success' => false, 'error' => 'unknown_entity'], 400);
        }
        $since = (string) ($query['since'] ?? '');
        $since = 'incremental' === (string) ($query['sync_type'] ?? 'full') && '' !== $since ? $since : null;
        $fromId = max(0, (int) ($query['from_id'] ?? 0));
        if (0 === $fromId) {
            $this->config->markSyncStarted(null === $since ? 'bulk' : 'incremental');
        }
        $page = $this->exporter->page(
            $entity,
            $since,
            $fromId,
            (int) $request['batch'],
            max(1, (int) $request['max_bytes']),
            max(1, (int) $request['budget_ms'])
        );
        $this->recordProgress($entity, $fromId, $page);

        return [
            'status' => 200,
            'body' => $page['body'],
            'count' => $page['count'],
            'more' => $page['more'],
            'cursor' => $page['cursor'],
        ];
    }

    /**
     * Counts the rows sent for an entity and reports the last sync once its last page is read.
     *
     * A page asked again from the same position replaces its previous count, so a retried page is not
     * counted twice.
     *
     * @param string $entity
     * @param int $fromId
     * @param array $page
     * @return void
     */
    private function recordProgress(string $entity, int $fromId, array $page): void
    {
        $all = $this->config->getCollectRows();
        $known = \is_array($all[$entity] ?? null) ? $all[$entity] : null;
        if (0 === $fromId || null === $known) {
            $known = ['from' => $fromId, 'cursor' => $fromId, 'rows' => 0, 'last' => 0];
        }
        if ($fromId === (int) $known['cursor']) {
            $known = ['from' => $fromId, 'rows' => (int) $known['rows'], 'last' => 0];
        } elseif ($fromId === (int) $known['from']) {
            $known['rows'] = (int) $known['rows'] - (int) $known['last'];
        } else {
            return;
        }
        $known['cursor'] = (int) $page['cursor'];
        $known['last'] = (int) $page['count'];
        $known['rows'] += (int) $page['count'];
        $all[$entity] = $known;
        $this->config->saveCollectRows($all);
        if (!$page['more']) {
            $this->config->markSyncCompleted([$entity => $known['rows']]);
        }
    }

    /**
     * Builds a JSON answer with no stream position, never declared complete when it is an error.
     *
     * @param array $data
     * @param int $status
     * @return array
     */
    private function json(array $data, int $status): array
    {
        return [
            'status' => $status,
            'body' => (string) json_encode($data, \JSON_PARTIAL_OUTPUT_ON_ERROR),
            'count' => 0,
            'more' => 200 !== $status,
            'cursor' => '',
        ];
    }

    /**
     * Returns a failure label without path, value or secret.
     *
     * @param \Throwable $e
     * @return string
     */
    private function shortError(\Throwable $e): string
    {
        if (1 === preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $e->getMessage(), $match)) {
            return 'sql_error ' . $match[1];
        }
        $class = get_class($e);
        $slash = strrpos($class, '\\');

        return 'export_failed ' . (false === $slash ? $class : substr($class, $slash + 1));
    }
}
