<?php

declare(strict_types=1);

namespace Fullmetrix\Connector\Model\Collect;

use Fullmetrix\Connector\Model\Config;
use Fullmetrix\Connector\Model\HttpClient;
use Fullmetrix\Connector\Model\Signature;

/**
 * Sends the signed claim and push calls of a collection and only returns answers signed for their nonce.
 */
class CollectClient
{
    public const KIND_CLAIM = 'claim';
    public const KIND_PUSH = 'push';

    private const CONNECT_TIMEOUT_MS = 5000;
    private const CLAIM_TIMEOUT_MS = 15000;
    private const PUSH_TIMEOUT_MS = 30000;
    private const EXTRA_TIMEOUT_MS = 10000;
    private const RETRYABLE_STATUSES = [0, 429];

    /**
     * @param Config $config
     * @param Signature $signature
     * @param HttpClient $httpClient
     */
    public function __construct(
        private readonly Config $config,
        private readonly Signature $signature,
        private readonly HttpClient $httpClient,
    ) {
    }

    /**
     * Asks Fullmetrix what to collect.
     *
     * @param array $payload
     * @param int $leftMs
     * @return array{ok: bool, retryable: bool, reply: array|null}
     */
    public function claim(array $payload, int $leftMs): array
    {
        $body = (string) json_encode($payload, \JSON_UNESCAPED_SLASHES);

        return $this->send(
            '/collect/claim',
            'fm_op=collect.claim',
            $body,
            'application/json',
            min(self::CLAIM_TIMEOUT_MS, $leftMs + self::EXTRA_TIMEOUT_MS),
            self::KIND_CLAIM
        );
    }

    /**
     * Deposits one result.
     *
     * @param array $params Push parameters, in the order they are sent.
     * @param string $body Bytes exactly as sent.
     * @param int $leftMs
     * @return array{ok: bool, retryable: bool, reply: array|null}
     */
    public function push(array $params, string $body, int $leftMs): array
    {
        $query = 'fm_op=collect.push';
        foreach ($params as $name => $value) {
            $query .= '&' . rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }

        return $this->send(
            '/collect/push',
            $query,
            $body,
            'application/octet-stream',
            min(self::PUSH_TIMEOUT_MS, $leftMs + self::EXTRA_TIMEOUT_MS),
            self::KIND_PUSH
        );
    }

    /**
     * Signs, sends and checks one call.
     *
     * @param string $path
     * @param string $query
     * @param string $body
     * @param string $contentType
     * @param int $timeoutMs
     * @param string $kind
     * @return array{ok: bool, retryable: bool, reply: array|null}
     */
    private function send(
        string $path,
        string $query,
        string $body,
        string $contentType,
        int $timeoutMs,
        string $kind
    ): array {
        $secret = $this->config->getConnectionSecret();
        $nonce = bin2hex(random_bytes(16));
        $timestamp = $this->signature->nowMs();
        $response = $this->httpClient->postSigned(
            $this->config->getApiBase() . $path . '?' . $query,
            $body,
            [
                'Content-Type: ' . $contentType,
                'X-Fullmetrix-Plugin-Version: ' . Config::VERSION,
                Signature::HEADER_VERSION . ': 2',
                Signature::HEADER_CODE . ': ' . $this->config->getConnectionCode(),
                Signature::HEADER_TIMESTAMP . ': ' . $timestamp,
                Signature::HEADER_NONCE . ': ' . $nonce,
                Signature::HEADER_SIGNATURE . ': '
                    . $this->signature->signRequest($secret, 'POST', $query, $timestamp, $nonce, $body),
            ],
            self::CONNECT_TIMEOUT_MS,
            max(1000, $timeoutMs)
        );
        $status = (int) $response['status'];
        if (200 !== $status) {
            $retryable = \in_array($status, self::RETRYABLE_STATUSES, true) || $status >= 500;

            return ['ok' => false, 'retryable' => $retryable, 'reply' => null];
        }
        $headers = $response['headers'];
        $verified = $this->signature->verifyResponse(
            $secret,
            $nonce,
            (string) ($headers[strtolower(Signature::HEADER_TIMESTAMP)] ?? ''),
            (string) ($headers[strtolower(Signature::HEADER_BODY_SIGNATURE)] ?? ''),
            $response['body']
        );
        $reply = $verified ? $this->parseReply($response['body'], $kind) : null;

        return null === $reply
            ? ['ok' => false, 'retryable' => true, 'reply' => null]
            : ['ok' => true, 'retryable' => false, 'reply' => $reply];
    }

    /**
     * Reads a signed answer, null when it does not follow the protocol.
     *
     * @param string $body
     * @param string $kind
     * @return array|null
     */
    private function parseReply(string $body, string $kind): ?array
    {
        $decoded = json_decode($body, true);
        if (!\is_array($decoded) || 1 !== ($decoded['v'] ?? null) || $kind !== ($decoded['kind'] ?? null)
            || !\is_int($decoded['poll_after_s'] ?? null)
        ) {
            return null;
        }
        $request = $decoded['request'] ?? null;
        if (null !== $request && !$this->isRequest($request)) {
            return null;
        }

        return [
            'accepted' => (bool) ($decoded['accepted'] ?? true),
            'request' => $request,
            'poll_after_s' => $decoded['poll_after_s'],
        ];
    }

    /**
     * Tells whether a value has the shape of a collection request.
     *
     * @param mixed $request
     * @return bool
     */
    private function isRequest(mixed $request): bool
    {
        return \is_array($request)
            && \is_string($request['id'] ?? null) && '' !== $request['id']
            && \is_string($request['op'] ?? null)
            && \is_array($request['query'] ?? null)
            && (null === ($request['body'] ?? null) || \is_string($request['body']))
            && \is_int($request['max_bytes'] ?? null)
            && \is_int($request['batch'] ?? null)
            && \is_int($request['budget_ms'] ?? null);
    }
}
