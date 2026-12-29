<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 *
 * This file is part of erikwang2013/etcd.
 *
 * SPDX-License-Identifier: MIT
 */

namespace Erikwang2013\Etcd\Transport;

use Erikwang2013\Etcd\Exception\ConnectionException;
use Erikwang2013\Etcd\Exception\AuthException;
use Erikwang2013\Etcd\Exception\EtcdException;
use Erikwang2013\Etcd\Support\KeyValue;
use Erikwang2013\Etcd\Support\WatchHandle;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/** Internal signal: the watch loop was asked to stop via its handle. */
class WatchCanceled extends \RuntimeException
{
}

class HttpTransport implements TransportInterface
{
    /** Pick whatever the runtime has: cURL, then the stream wrapper, then fail with advice. */
    public const DRIVER_AUTO = 'auto';
    public const DRIVER_CURL = 'curl';
    public const DRIVER_STREAM = 'stream';

    private array $endpoints;
    private array $config;
    private ?ClientInterface $httpClient = null;
    private ?RequestFactoryInterface $requestFactory = null;
    private ?StreamFactoryInterface $streamFactory = null;
    /** @var array<string, \CurlHandle> */
    private array $curlHandles = [];
    private string $username = '';
    private string $password = '';
    /**
     * etcd v3 authenticates with a token from /v3/auth/authenticate, sent as a
     * bare `Authorization: <token>`. It does NOT accept HTTP Basic — that only
     * ever worked up to 3.4.
     */
    private ?string $token = null;

    public function __construct(array $endpoints, array $config = [])
    {
        // Accept "host:port", "http://host:2379" and "[::1]:2379" alike; the
        // scheme comes from config['scheme'], so a scheme in here used to end up
        // as "http://https://host:2379" and fail DNS.
        $scheme = strtolower((string) ($config['scheme'] ?? 'http'));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new ConnectionException("Unsupported etcd URL scheme '{$scheme}': expected http or https.");
        }
        $config['scheme'] = $scheme;
        $this->endpoints = array_values(array_filter(array_map(
            static fn(string $e): string => preg_replace('#^[a-z][a-z0-9+.\-]*://#i', '', trim($e)),
            $endpoints
        ), static fn(string $e): bool => $e !== ''));
        if ($this->endpoints === []) {
            throw new ConnectionException('No etcd endpoints configured');
        }
        foreach ($this->endpoints as $endpoint) {
            // Whitespace or control bytes would corrupt the request URL (and an
            // embedded CRLF is header injection with extra steps).
            if (preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
                throw new ConnectionException('Invalid etcd endpoint: ' . json_encode($endpoint));
            }
        }
        $this->config = $config;
        if (!empty($config['auth']['user'] ?? null)) {
            $this->username = (string) $config['auth']['user'];
            $this->password = (string) ($config['auth']['password'] ?? '');
            if ($scheme !== 'https') {
                throw new ConnectionException('Refusing to send etcd credentials over plaintext HTTP. Set scheme=https (ETCD_SCHEME=https) or leave auth empty.');
            }
        }
    }

    public function setHttpClient(ClientInterface $client, RequestFactoryInterface $requestFactory, StreamFactoryInterface $streamFactory): void
    {
        $this->httpClient = $client;
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
    }

    private function getHttpClient(): ClientInterface
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }
        throw new ConnectionException('No PSR-18 HTTP client configured. Call setHttpClient() or use a framework adapter.');
    }

    private function getRequestFactory(): RequestFactoryInterface
    {
        if ($this->requestFactory !== null) {
            return $this->requestFactory;
        }
        throw new ConnectionException('No PSR-17 request factory configured.');
    }

    private function getStreamFactory(): StreamFactoryInterface
    {
        if ($this->streamFactory !== null) {
            return $this->streamFactory;
        }
        throw new ConnectionException('No PSR-17 stream factory configured.');
    }

    /**
     * Read-only RPCs. Only these may be retried after a request that might have
     * reached the server: re-sending a compare-and-swap after a 500 or a read
     * timeout can apply it twice, and the retry then observes its own first
     * write and reports the wrong branch (measured: a CAS that won was reported
     * as failed).
     */
    /**
     * Poll interval for non-blocking stream reads. Blocking reads on the http
     * wrapper ignore timeouts while data trickles, so cancel and deadline
     * checks only stay responsive if we poll.
     */
    private const STREAM_POLL_INTERVAL_US = 20000;

    /**
     * Largest NDJSON frame this transport will buffer. etcd's default max
     * request is 1.5 MiB, so a 16 MiB frame is already abnormal; an endless
     * line from a broken or hostile server must not grow the process forever.
     */
    private const MAX_FRAME_BYTES = 16 * 1024 * 1024;

    /**
     * How long a watch keeps retrying while no endpoint answers.
     *
     * A count-based budget is useless here: a refused connection fails
     * instantly, so five attempts with capped backoff gave up after ~3 s —
     * shorter than a leader election, let alone a rolling restart, while the
     * docs promise automatic reconnection.
     */
    private const WATCH_OUTAGE_TOLERANCE_SECONDS = 120.0;

    private const IDEMPOTENT = [
        '/v3/kv/range'          => true,
        '/v3/maintenance/status' => true,
        '/v3/maintenance/hash'  => true,
        '/v3/maintenance/alarm' => true,
        '/v3/cluster/member/list' => true,   // not /memberlist — that route is 404 (measured)
        '/v3/lease/timetolive'  => true,
        '/v3/lease/leases'      => true,
        '/v3/auth/status'       => true,
        '/v3/auth/authenticate' => true,
        '/v3/auth/user/get'     => true,
        '/v3/auth/user/list'    => true,
        '/v3/auth/role/get'     => true,
        '/v3/auth/role/list'    => true,
    ];

    private static function isIdempotent(string $path): bool
    {
        return isset(self::IDEMPOTENT[$path]);
    }

    /**
     * @param ?float $timeout per-call timeout in seconds; null = the configured default
     */
    public function send(string $path, array $body, ?float $timeout = null): array
    {
        // The constructor refuses configured credentials over plaintext, but
        // AuthClient::authenticate() can still post a password here directly.
        if ($path === '/v3/auth/authenticate' && $this->config['scheme'] !== 'https') {
            throw new ConnectionException('Refusing to send etcd credentials over plaintext HTTP. Set scheme=https (ETCD_SCHEME=https).');
        }

        // The gateway unmarshals into a Go struct: an empty PHP array encodes as
        // `[]` and is rejected with "cannot unmarshal array into Go value of
        // type map[string]json.RawMessage". Zero-argument RPCs need `{}`.
        $payload = $body === [] ? new \stdClass() : $body;
        try {
            $bodyJson = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new EtcdException('Unable to encode etcd request as JSON: ' . $e->getMessage(), previous: $e);
        }
        $idempotent = self::isIdempotent($path);

        return $this->withRetry($path, $idempotent, function (string $url) use ($bodyJson, $path, $idempotent, $timeout): array {
            [$status, $responseBody] = $this->httpRequest($url, $bodyJson, $path, $timeout);
            try {
                $decoded = self::unwrapStream($this->decodeResponse($status, $responseBody, $idempotent, $path));
                // An explicit authenticate() reuses whatever token this returns,
                // so AuthClient can expose the token flow without the transport
                // interface growing an HTTP-specific method.
                if ($path === '/v3/auth/authenticate' && is_string($decoded['token'] ?? null)) {
                    $this->token = $decoded['token'];
                }
                return $decoded;
            } catch (\JsonException $e) {
                throw new EtcdException('Invalid JSON response from etcd: ' . substr($responseBody ?? '', 0, 200), previous: $e);
            }
        });
    }

    public function sendRaw(string $path, ?float $timeout = null): string
    {
        $idempotent = self::isIdempotent($path);

        return $this->withRetry($path, $idempotent, function (string $url) use ($path, $idempotent, $timeout): string {
            [$status, $responseBody] = $this->httpRequest($url, '{}', $path, $timeout);
            if ($status >= 300) {
                // 3xx means we asked the wrong address; following it silently
                // returns whatever the redirect target serves (measured: a 404
                // page returned as a successful snapshot).
                $this->throwForStatus($status, $responseBody, $path, $idempotent);
            }
            return self::assembleStream($responseBody);
        });
    }

    /**
     * Streaming RPCs that return bytes (maintenance/snapshot) arrive as NDJSON
     * frames of {"result":{"remaining_bytes":"<n>","blob":"<base64>"}}. Returning
     * that text as-is hands the caller a file `etcdctl snapshot restore` rejects,
     * so the blobs are concatenated into the real payload. The final chunk is
     * the sha256 trailer of the preceding bytes and must be included — stopping
     * when `remaining_bytes` reaches zero (it is omitted on the last two frames)
     * truncates the snapshot.
     *
     * A response that is not a stream of result frames is returned untouched.
     * ponytail: the whole payload is buffered in memory; a multi-GB snapshot
     * wants a streaming API, which the transport interface does not have yet.
     */
    private static function assembleStream(string $body): string
    {
        $trimmed = trim($body);
        if ($trimmed === '' || $trimmed[0] !== '{') {
            return $body;
        }
        $assembled = '';
        foreach (explode("\n", $trimmed) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            self::guardFrameLength(strlen($line));
            $frame = json_decode($line, true);
            if (!is_array($frame) || !isset($frame['result'])) {
                return $body;      // not a stream of frames — hand it back as-is
            }
            $blob = $frame['result']['blob'] ?? null;
            if ($blob === null) {
                continue;          // header-only frame
            }
            $decoded = base64_decode((string) $blob, true);
            if ($decoded === false) {
                throw new EtcdException('Snapshot frame blob is not valid base64.');
            }
            $assembled .= $decoded;
        }
        if ($assembled === '') {
            throw new EtcdException('Snapshot response contained no blob frames.');
        }
        return $assembled;
    }

    /**
     * Streaming RPCs are wrapped one message per line as {"result": {...}} by
     * grpc-gateway's ForwardResponseStream. Unary replies are not wrapped, and
     * no etcd response message has a top-level `result` field, so unwrapping is
     * unambiguous.
     */
    private static function unwrapStream(array $decoded): array
    {
        $result = $decoded['result'] ?? null;
        return is_array($result) ? $result : $decoded;
    }

    /**
     * @param bool $idempotent whether re-sending this request is safe
     */
    private function withRetry(string $path, bool $idempotent, callable $fn): mixed
    {
        $retries = max(0, (int) ($this->config['retry'] ?? 2));
        $lastException = null;
        $lastEndpoint = null;

        for ($i = 0; $i <= $retries; $i++) {
            try {
                // Prefer a different endpoint than the one that just failed.
                $endpoint = $this->pickEndpoint($lastEndpoint);
                $lastEndpoint = $endpoint;
                return $fn($this->endpointUrl($path, $endpoint));
            } catch (AuthException $e) {
                throw $e;
            } catch (ConnectionException $e) {
                // Only retry when the request provably never reached etcd.
                if (!$idempotent && !$e->isRetryable()) {
                    throw $e;
                }
                $lastException = $e;
                if ($i < $retries) {
                    usleep(100000 * ($i + 1));
                }
            } catch (EtcdException $e) {
                if (!$e->isRetryable()) {
                    throw $e;
                }
                $lastException = $e;
                if ($i < $retries) {
                    usleep(100000 * ($i + 1));
                }
            }
        }

        // Preserve the last real failure — collapsing a retryable 5xx into a
        // non-retryable ConnectionException told callers the wrong thing.
        if ($lastException instanceof EtcdException) {
            throw $lastException;
        }
        $last = $lastException ? get_class($lastException) . ': ' . substr($lastException->getMessage(), 0, 120) : 'unknown error';
        throw new ConnectionException("etcd request failed after {$retries} retries ({$last})", previous: $lastException);
    }

    /**
     * Watch a key or prefix until the callback throws (that is how a caller
     * stops the loop).
     *
     * Frames are NDJSON, one `{"result": {...}}` per revision — grpc-gateway's
     * streaming envelope over a chunked response. That framing is exactly why
     * this cannot use stream_select(): PHP's http wrapper attaches a dechunk
     * filter to a chunked response, a filtered stream cannot be cast to a
     * selectable fd, so stream_select() drops it and PHP 8 throws
     * `ValueError: No stream arrays were passed` before the first event. Both
     * drivers below read blocking instead, and the driver chain is honoured —
     * watch used to bypass it and require allow_url_fopen even with curl loaded.
     */
    public function watch(string $key, string $rangeEnd, int $startRevision, callable $onEvent, array $options = []): void
    {
        $createRequest = ['key' => base64_encode($key)];
        if ($rangeEnd !== '') {
            $createRequest['range_end'] = base64_encode($rangeEnd);
        }
        if ($startRevision > 0) {
            $createRequest['start_revision'] = $startRevision;
        }
        if (!empty($options['prevKv'])) {
            $createRequest['prev_kv'] = true;
        }
        if (!empty($options['progressNotify'])) {
            $createRequest['progress_notify'] = true;
        }

        $lastRevision = $startRevision;
        $backoffMs = 100;
        $giveUpAt = null;
        $reauthTried = false;

        while (true) {
            $url = $this->endpointUrl('/v3/watch', $this->pickEndpoint());
            $payload = json_encode(['create_request' => $createRequest], JSON_THROW_ON_ERROR);
            $auth = $this->authHeader();
            $deliveredBefore = $lastRevision;

            if (self::isCanceled($options)) {
                return;
            }

            try {
                if ($this->driver() === self::DRIVER_CURL) {
                    $this->watchCurl($url, $payload, $auth, $onEvent, $options, $lastRevision);
                } else {
                    $this->watchStream($url, $payload, $auth, $onEvent, $options, $lastRevision);
                }
                $giveUpAt = null;   // connected: the outage window resets
                $reauthTried = false;
            } catch (WatchCanceled) {
                return;     // a handle-driven stop is a normal return
            } catch (ConnectionException $e) {
                // Must be caught before EtcdException: ConnectionException
                // extends it, so the general arm below would swallow this one
                // and silently turn the reconnect loop into "throw and stop".
                $giveUpAt ??= microtime(true) + self::WATCH_OUTAGE_TOLERANCE_SECONDS;
                $reauthTried = false;
                if (microtime(true) >= $giveUpAt) {
                    throw $e;
                }
            } catch (AuthException $e) {
                if (!$reauthTried && $this->username !== '' && $e->getCode() === 401) {
                    $reauthTried = true;
                    $this->token = null;
                    continue;
                }
                throw $e;
            } catch (EtcdException $e) {
                // Auth failures, cancellations and compactions will not fix
                // themselves; a connection failure might.
                throw $e;
            }

            // start_revision is inclusive, so resuming at the last revision we
            // already delivered replays it. Resume one past it.
            if ($lastRevision > 0) {
                $createRequest['start_revision'] = $lastRevision + 1;
            }

            // Only back off when the reconnect delivered nothing; a long-lived
            // stream that keeps producing events reconnects immediately.
            if ($lastRevision === $deliveredBefore) {
                usleep($backoffMs * 1000);
                $backoffMs = min($backoffMs * 2, 2000);
            } else {
                $backoffMs = 100;   // events flowed: reset the reconnect backoff
            }
        }
    }

    /**
     * Watch over cURL: chunked responses, native streaming, no extension of the
     * stream wrapper involved.
     */
    private function watchCurl(string $url, string $payload, string $auth, callable $onEvent, array $options, int &$lastRevision): void
    {
        $headers = ['Content-Type: application/json'];
        if ($auth !== '') {
            $headers[] = $auth;
        }

        $buffer = '';
        $status = 0;
        $errorBody = '';
        // An exception thrown inside a curl write callback does not propagate
        // out of curl_exec() — the transfer simply keeps running, so a watch
        // could never be stopped. Capture it, abort the transfer by returning a
        // short count, and rethrow once curl_exec() returns.
        $pending = null;

        $connectTimeoutMs = max(1, (int) round((float) ($this->config['timeout'] ?? 5.0) * 1000));
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_TIMEOUT        => 0,        // a watch is long-lived by design
            CURLOPT_BUFFERSIZE     => 65536,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$status): int {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                    $status = (int) $m[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => function ($handle, string $chunk) use (&$buffer, &$errorBody, &$status, $onEvent, $options, &$lastRevision, &$pending): int {
                if ($pending !== null) {
                    return 0;
                }
                if ($status !== 200) {
                    // Keep a bounded copy for the error message; an error body
                    // is not NDJSON and must not be parsed as watch frames.
                    if (strlen($errorBody) < 8192) {
                        $errorBody .= substr($chunk, 0, 8192 - strlen($errorBody));
                    }
                    return strlen($chunk);
                }
                $buffer .= $chunk;
                try {
                    $this->consumeLines($buffer, $options, $onEvent, $lastRevision);
                } catch (\Throwable $e) {
                    $pending = $e;
                    return 0;   // short write aborts the transfer
                }
                return strlen($chunk);
            },
            // Without this the write callback only runs when data arrives, so a
            // quiet key could never be cancelled: curl_exec() just sits there.
            // The progress callback fires on a timer during the transfer and a
            // non-zero return aborts it.
            CURLOPT_NOPROGRESS       => false,
            CURLOPT_XFERINFOFUNCTION => function ($handle, $dlTotal, $dlNow, $ulTotal, $ulNow) use ($options, &$pending): int {
                if ($pending === null && self::isCanceled($options)) {
                    $pending = new WatchCanceled('watch canceled by handle');
                }
                return $pending === null ? 0 : 1;
            },
        ]);
        $this->applyCurlTlsOptions($ch);

        $result = curl_exec($ch);
        if ($pending !== null) {
            throw $pending;
        }
        if ($result === false) {
            throw new ConnectionException('watch stream failed: ' . curl_error($ch), retryable: true);
        }
        if ($status !== 200) {
            // A redirect means we asked the wrong address; following it
            // would replay the watch (and its auth header) somewhere else.
            $this->throwForStatus($status, $errorBody, '/v3/watch', false);
        }
    }

    /**
     * Watch over the stream wrapper. `ignore_errors` is what makes a 401
     * readable here: without it fopen() returns false for any 4xx and the
     * status branch below is dead code, so bad credentials were reported as a
     * connection failure after five pointless retries.
     */
    private function watchStream(string $url, string $payload, string $auth, callable $onEvent, array $options, int &$lastRevision): void
    {
        $headers = "Content-Type: application/json\r\n";
        if ($auth !== '') {
            $headers .= $auth . "\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => $headers,
                'content'         => $payload,
                'ignore_errors'   => true,
                // A redirect means we asked the wrong address; cURL already
                // refuses to follow one, and PHP's wrapper must too.
                'follow_location' => 0,
            ],
            'ssl' => $this->config['options']['ssl'] ?? ['verify_peer' => true],
        ]);

        self::clearResponseHeaders();
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            $reason = error_get_last()['message'] ?? 'unknown error';
            throw new ConnectionException(
                'Failed to open watch stream to ' . $url . ': ' . $reason,
                retryable: self::isConnectFailure($reason)
            );
        }

        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        $status = self::statusFromHeaders($headers);
        if ($status !== 200) {
            $body = (string) @stream_get_contents($stream, 8192);
            fclose($stream);
            // A redirect means we asked the wrong address; following it would
            // replay the watch (and its auth header) somewhere else.
            $this->throwForStatus($status, $body, '/v3/watch', false);
        }

        // Non-blocking reads: the http wrapper only returns a chunked body on
        // timeout or EOF when blocking, so a busy stream would buffer events
        // and a shutdown could wait for the next idle gap on a quiet key.
        stream_set_blocking($stream, false);

        $buffer = '';
        try {
            while (true) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) {
                        break;      // server closed the stream → reconnect
                    }
                    if (self::isCanceled($options)) {
                        throw new WatchCanceled('watch canceled by handle');
                    }
                    if ($chunk === false && !(stream_get_meta_data($stream)['timed_out'] ?? false)) {
                        throw new ConnectionException('watch stream read failed', retryable: true);
                    }
                    usleep(self::STREAM_POLL_INTERVAL_US);
                    continue;
                }
                $buffer .= $chunk;
                $this->consumeLines($buffer, $options, $onEvent, $lastRevision);
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Split complete NDJSON frames out of the buffer and hand each to
     * handleFrame(). Only complete lines are consumed, so a frame split across
     * two reads is reassembled.
     */
    private function consumeLines(string &$buffer, array $options, callable $onEvent, int &$lastRevision): void
    {
        while (($pos = strpos($buffer, "\n")) !== false) {
            self::guardFrameLength($pos);
            $line = trim(substr($buffer, 0, $pos));
            $buffer = substr($buffer, $pos + 1);
            if ($line === '') {
                continue;
            }
            $this->handleFrame($line, $options, $onEvent, $lastRevision);
        }
        // No newline yet: keep the cap on the incomplete frame too.
        self::guardFrameLength(strlen($buffer));
    }

    private static function guardFrameLength(int $bytes): void
    {
        if ($bytes > self::MAX_FRAME_BYTES) {
            throw new EtcdException('etcd frame exceeds ' . self::MAX_FRAME_BYTES . ' bytes; refusing to buffer it.');
        }
    }

    private function handleFrame(string $line, array $options, callable $onEvent, int &$lastRevision): void
    {
        $data = json_decode($line, true);
        if (!is_array($data)) {
            throw new EtcdException('Invalid watch frame: ' . substr($line, 0, 200));
        }
        if (isset($data['error'])) {
            throw new EtcdException('Watch terminated by server: ' . self::describeError($data['error']));
        }

        $result = self::unwrapStream($data);
        if (!empty($result['canceled'])) {
            throw new EtcdException(
                'Watch canceled by server'
                . (isset($result['compact_revision']) ? ' (compaction at revision ' . $result['compact_revision'] . ')' : '')
            );
        }
        if (isset($result['header']['revision'])) {
            // A created frame only reports the server's current revision. When
            // resuming from a start revision, advancing to it here would skip
            // the historical events that have not been replayed yet.
            if (empty($result['created']) || $lastRevision === 0) {
                $lastRevision = (int) $result['header']['revision'];
            }
        }

        $events = [];
        foreach ($result['events'] ?? [] as $event) {
            $events[] = self::normalizeEvent($event);
        }

        // A frame with no events is the "created" / progress notification.
        if ($events !== [] || !empty($options['progressNotify'])) {
            $onEvent($events);
        }

        // Checked after every frame so a cancel takes effect within one event.
        if (self::isCanceled($options)) {
            throw new WatchCanceled('watch canceled by handle');
        }
    }

    /** @param array<string, mixed> $options */
    private static function isCanceled(array $options): bool
    {
        $handle = $options['handle'] ?? null;

        return $handle instanceof WatchHandle && $handle->isCanceled();
    }

    /**
     * Same shape as a KV read: base64 decoded, int64 cast, so
     * `$event['kv']['version'] === 2` behaves like it does after get().
     *
     * @param array<string, mixed> $event
     * @return array{type: string, kv: array, prev_kv: ?array}
     */
    private static function normalizeEvent(array $event): array
    {
        // The gateway emits enum names ("DELETE") and omits PUT entirely (0).
        $rawType = $event['type'] ?? 'PUT';
        $prevKv = isset($event['prev_kv']) ? KeyValue::decode($event['prev_kv']) : null;

        return [
            'type'    => ($rawType === 'DELETE' || $rawType === 1) ? 'DELETE' : 'PUT',
            'kv'      => KeyValue::decode($event['kv'] ?? []),
            'prev_kv' => $prevKv,
        ];
    }

    /** Server errors may be objects; never let "(string) Array" reach the user. */
    private static function describeError(mixed $error): string
    {
        if (is_string($error)) {
            return $error;
        }
        $encoded = json_encode($error);
        return $encoded !== false ? $encoded : var_export($error, true);
    }

    /**
     * Stream a byte-stream RPC, handing each decoded blob to $onBlob as it
     * arrives. cURL, the stream wrapper and PSR-18 all read the body
     * incrementally; a PSR-18 client that buffers internally still works, just
     * without the memory win. A PSR-18 client also owns its own timeout and
     * redirect policy.
     */
    public function sendStream(string $path, callable $onBlob, ?float $timeout = null): void
    {
        $native = $this->httpClient === null;
        for ($attempt = 0; ; $attempt++) {
            $url = $this->endpointUrl($path, $this->pickEndpoint());
            $auth = $this->authHeader();
            $buffer = '';

            try {
                if ($native && $this->driver() === self::DRIVER_CURL) {
                    $headers = ['Content-Type: application/json'];
                    if ($auth !== '') {
                        $headers[] = $auth;
                    }
                    $connectTimeoutMs = max(1, (int) round((float) ($this->config['timeout'] ?? 5.0) * 1000));
                    $ch = curl_init();
                    $pending = null;
                    $status = 0;
                    $errorBody = '';
                    curl_setopt_array($ch, [
                        CURLOPT_URL            => $url,
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => '{}',
                        CURLOPT_HTTPHEADER     => $headers,
                        CURLOPT_FOLLOWLOCATION => false,
                        CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
                        CURLOPT_TIMEOUT_MS     => max(1, (int) round(($timeout ?? (float) ($this->config['timeout'] ?? 5.0)) * 1000)),
                        CURLOPT_BUFFERSIZE     => 65536,
                        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$status): int {
                            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                                $status = (int) $m[1];
                            }
                            return strlen($line);
                        },
                        CURLOPT_WRITEFUNCTION  => function ($handle, string $chunk) use (&$buffer, &$errorBody, &$status, &$pending, $onBlob): int {
                            if ($pending !== null) {
                                return 0;
                            }
                            if ($status !== 200) {
                                if (strlen($errorBody) < 8192) {
                                    $errorBody .= substr($chunk, 0, 8192 - strlen($errorBody));
                                }
                                return strlen($chunk);
                            }
                            $buffer .= $chunk;
                            try {
                                self::drainBlobs($buffer, $onBlob);
                            } catch (\Throwable $e) {
                                $pending = $e;
                                return 0;
                            }
                            return strlen($chunk);
                        },
                    ]);
                    $this->applyCurlTlsOptions($ch);
                    $result = curl_exec($ch);
                    if ($pending !== null) {
                        throw $pending;
                    }
                    if ($result === false) {
                        throw new ConnectionException('stream failed: ' . curl_error($ch), retryable: true);
                    }
                    if ($status !== 200) {
                        $this->throwForStatus($status, $errorBody, $path, false);
                    }
                    self::drainBlobs($buffer, $onBlob, true);
                    return;
                }

                if ($native && $this->driver() === self::DRIVER_STREAM) {
                    $this->streamBlobs($url, $auth, $path, $onBlob, $timeout);
                    return;
                }
            } catch (AuthException $e) {
                if ($attempt === 0 && $this->username !== '' && $e->getCode() === 401) {
                    $this->token = null;
                    continue;
                }
                throw $e;
            }
            break;
        }

        if ($this->httpClient !== null) {
            $this->psrStreamBlobs($url, $path, $onBlob);
            return;
        }

        // Neither native driver is usable and no PSR-18 client is configured;
        // httpRequest() reports the same "no transport available" advice.
        [$status, $body] = $this->httpRequest($url, '{}', $path, $timeout);
        if ($status !== 200) {
            $this->throwForStatus($status, $body, $path, false);
        }
        $buffer = $body;
        self::drainBlobs($buffer, $onBlob, true);
    }

    /**
     * Drain a PSR-18 response body. The response carries a PSR-7 stream, so
     * read it in chunks rather than casting it to a string; a client that
     * buffers internally still works, just without the memory win.
     *
     * @param callable(string):void $onBlob
     */
    private function psrStreamBlobs(string $url, string $path, callable $onBlob): void
    {
        for ($attempt = 0; ; $attempt++) {
            $request = $this->getRequestFactory()->createRequest('POST', $url)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->getStreamFactory()->createStream('{}'));
            $auth = $this->authHeader();
            if ($auth !== '') {
                $request = $request->withHeader('Authorization', substr($auth, strlen('Authorization: ')));
            }

            try {
                $response = $this->getHttpClient()->sendRequest($request);
            } catch (NetworkExceptionInterface $e) {
                throw new ConnectionException('HTTP client network failure: ' . $e->getMessage(), previous: $e, retryable: true);
            } catch (ClientExceptionInterface $e) {
                throw new ConnectionException('HTTP client failure: ' . $e->getMessage(), previous: $e);
            }

            $status = $response->getStatusCode();
            // A cached token can go stale; the request body is '{}', so
            // replaying a snapshot download is safe. Only one retry.
            if ($status === 401 && $attempt === 0 && $this->username !== '') {
                $this->token = null;
                continue;
            }
            if ($status !== 200) {
                $error = $response->getBody();
                $this->throwForStatus($status, $error->eof() ? '' : (string) $error->read(8192), $path, false);
            }

            $body = $response->getBody();
            $buffer = '';
            while (!$body->eof()) {
                $chunk = $body->read(65536);
                if ($chunk === '') {
                    break;   // avoid spinning on a stream with no data and no EOF
                }
                $buffer .= $chunk;
                self::drainBlobs($buffer, $onBlob);
            }
            self::drainBlobs($buffer, $onBlob, true);
            return;
        }
    }

    /**
     * The stream-wrapper version of sendStream(): read the chunked body in
     * slices and hand each frame over as it completes. PHP's http wrapper
     * releases buffered chunked data on the read timeout, so the timeout is a
     * 200 ms tick and the call's own timeout is tracked as a deadline.
     *
     * @param callable(string):void $onBlob
     */
    private function streamBlobs(string $url, string $auth, string $path, callable $onBlob, ?float $timeout): void
    {
        $timeout ??= (float) ($this->config['timeout'] ?? 5.0);
        $headers = "Content-Type: application/json\r\n";
        if ($auth !== '') {
            $headers .= $auth . "\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => $headers,
                'content'         => '{}',
                'timeout'         => $timeout,
                'ignore_errors'   => true,
                // A redirect means we asked the wrong address; cURL already
                // refuses to follow one, and PHP's wrapper must too.
                'follow_location' => 0,
            ],
            'ssl' => $this->config['options']['ssl'] ?? ['verify_peer' => true],
        ]);

        self::clearResponseHeaders();
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            $reason = error_get_last()['message'] ?? 'unknown error';
            throw new ConnectionException(
                'Failed to open snapshot stream to ' . $url . ': ' . $reason,
                retryable: self::isConnectFailure($reason)
            );
        }

        try {
            $headers = function_exists('http_get_last_response_headers')
                ? (http_get_last_response_headers() ?? [])
                : ($http_response_header ?? []);
            $status = self::statusFromHeaders($headers);
            if ($status !== 200) {
                $this->throwForStatus($status, (string) stream_get_contents($stream, 8192), $path, false);
            }

            $deadline = microtime(true) + $timeout;
            stream_set_blocking($stream, false);

            $buffer = '';
            while (true) {
                if (microtime(true) >= $deadline) {
                    throw new ConnectionException('snapshot stream timed out', retryable: true);
                }
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    if ((stream_get_meta_data($stream)['timed_out'] ?? false) && !feof($stream)) {
                        continue;
                    }
                    throw new ConnectionException('snapshot stream read failed', retryable: true);
                }
                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }
                    usleep(self::STREAM_POLL_INTERVAL_US);
                    continue;
                }
                $buffer .= $chunk;
                self::drainBlobs($buffer, $onBlob);
            }
            self::drainBlobs($buffer, $onBlob, true);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Pull complete {"result":{"blob":…}} frames out of $buffer and hand each
     * decoded blob over. Incomplete trailing data stays in the buffer.
     *
     * @param callable(string):void $onBlob
     */
    private static function drainBlobs(string &$buffer, callable $onBlob, bool $flush = false): void
    {
        while (($pos = strpos($buffer, "\n")) !== false) {
            self::guardFrameLength($pos);
            $line = trim(substr($buffer, 0, $pos));
            $buffer = substr($buffer, $pos + 1);
            if ($line !== '') {
                self::emitBlob($line, $onBlob);
            }
        }
        // No newline yet: keep the cap on the incomplete frame too.
        self::guardFrameLength(strlen($buffer));
        if ($flush && trim($buffer) !== '') {
            self::emitBlob(trim($buffer), $onBlob);
            $buffer = '';
        }
    }

    private static function emitBlob(string $line, callable $onBlob): void
    {
        $frame = json_decode($line, true);
        if (!is_array($frame) || !isset($frame['result'])) {
            throw new EtcdException('Expected a stream frame, got: ' . substr($line, 0, 120));
        }
        $blob = $frame['result']['blob'] ?? null;
        if ($blob === null) {
            return;     // header-only frame
        }
        $decoded = base64_decode((string) $blob, true);
        if ($decoded === false) {
            throw new EtcdException('Snapshot frame blob is not valid base64.');
        }
        $onBlob($decoded);
    }

    /**
     * Which native HTTP driver this runtime can use.
     *
     * The two flags are injectable so the choice can be tested without
     * disabling a real extension.
     *
     * @return string self::DRIVER_CURL, self::DRIVER_STREAM, or 'none'
     */
    public static function detectDriver(?bool $hasCurl = null, ?bool $hasStreams = null): string
    {
        $hasCurl ??= \function_exists('curl_init');
        $hasStreams ??= (bool) ini_get('allow_url_fopen');

        if ($hasCurl) {
            return self::DRIVER_CURL;
        }
        if ($hasStreams) {
            return self::DRIVER_STREAM;
        }

        return 'none';
    }

    /**
     * Resolve the configured driver, honouring an explicit `driver` override
     * ('curl' or 'stream') and reporting clearly when it is not available.
     * Public so callers can log which path is in use.
     */
    public function driver(): string
    {
        $preferred = $this->config['driver'] ?? self::DRIVER_AUTO;

        if ($preferred === self::DRIVER_CURL) {
            if (!\function_exists('curl_init')) {
                throw new ConnectionException('Transport driver "curl" requested but ext-curl is not loaded.');
            }
            return self::DRIVER_CURL;
        }
        if ($preferred === self::DRIVER_STREAM) {
            if (!ini_get('allow_url_fopen')) {
                throw new ConnectionException('Transport driver "stream" requested but allow_url_fopen is disabled.');
            }
            return self::DRIVER_STREAM;
        }

        return self::detectDriver();
    }

    /**
     * Exchange credentials for an etcd v3 auth token. etcd does NOT accept HTTP
     * Basic; the token is returned by /v3/auth/authenticate and must be sent
     * bare in the Authorization header (no "Bearer" prefix).
     *
     * @return array{0: int, 1: string} [HTTP status, response body]
     */
    public function authenticate(): string
    {
        if ($this->username === '') {
            throw new AuthException('No credentials configured (auth.user / auth.password).');
        }
        try {
            $payload = json_encode(['name' => $this->username, 'password' => $this->password], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw new AuthException('etcd authentication failed: credentials cannot be encoded as JSON: ' . $e->getMessage(), previous: $e);
        }
        [$status, $body] = $this->performRequest($this->endpointUrl('/v3/auth/authenticate', $this->pickEndpoint()), $payload, '');

        $data = json_decode($body, true);
        $token = is_array($data) ? ($data['token'] ?? '') : '';
        if ($status !== 200 || !is_string($token) || $token === '') {
            $message = is_array($data)
                ? self::describeError($data['message'] ?? $data['error'] ?? "HTTP {$status}")
                : "HTTP {$status}";
            throw new AuthException("etcd authentication failed: {$message}");
        }

        return $this->token = $token;
    }

    private function ensureToken(): string
    {
        return $this->token ?? $this->authenticate();
    }

    /**
     * Bare token, as etcd v3 expects. Never Basic.
     *
     * Credentials configured → authenticate lazily. No credentials but a token
     * was obtained through an explicit authenticate() → attach it, otherwise
     * "authenticate once, then use the client" would silently send nothing.
     */
    private function authHeader(): string
    {
        $token = $this->token ?? ($this->username === '' ? null : $this->ensureToken());
        if ($token !== null && strpbrk($token, "\r\n") !== false) {
            throw new AuthException('etcd returned an auth token containing a line break; refusing to use it as a header.');
        }

        return $token === null ? '' : 'Authorization: ' . $token;
    }

    /**
     * @return array{0: int, 1: string} [HTTP status, response body]
     */
    private function httpRequest(string $url, string $bodyJson, string $path, ?float $timeout = null): array
    {
        [$status, $body] = $this->performRequest($url, $bodyJson, $this->authHeader(), $timeout);

        // A cached token can go stale (etcd restarted, auth revision changed).
        // Re-authenticate once and replay, but never for the auth call itself.
        if ($status === 401 && $this->username !== '' && $path !== '/v3/auth/authenticate') {
            $this->token = null;
            [$status, $body] = $this->performRequest($url, $bodyJson, $this->authHeader(), $timeout);
        }

        return [$status, $body];
    }

    /**
     * One request over whichever driver is active; no retrying, no auth
     * bookkeeping. $authHeader is '' or a complete "Authorization: ..." line.
     *
     * @return array{0: int, 1: string} [HTTP status, response body]
     */
    private function performRequest(string $url, string $bodyJson, string $authHeader, ?float $timeout = null): array
    {
        if ($this->httpClient !== null) {
            $request = $this->getRequestFactory()->createRequest('POST', $url)
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->getStreamFactory()->createStream($bodyJson));
            if ($authHeader !== '') {
                // PSR-18 callers own TLS (options.ssl does not apply here), but
                // the auth header is ours to get right.
                $request = $request->withHeader('Authorization', substr($authHeader, strlen('Authorization: ')));
            }
            try {
                $response = $this->getHttpClient()->sendRequest($request);
            } catch (NetworkExceptionInterface $e) {
                // PSR-18's network-level failure: provably nothing was served.
                throw new ConnectionException('HTTP client network failure: ' . $e->getMessage(), previous: $e, retryable: true);
            } catch (ClientExceptionInterface $e) {
                throw new ConnectionException('HTTP client failure: ' . $e->getMessage(), previous: $e);
            }
            return [$response->getStatusCode(), (string) $response->getBody()];
        }

        return match ($this->driver()) {
            self::DRIVER_CURL   => $this->curlRequest($url, $bodyJson, $authHeader, $timeout),
            self::DRIVER_STREAM => $this->streamRequest($url, $bodyJson, $authHeader, $timeout),
            default             => throw new ConnectionException(
                'No HTTP transport available: load ext-curl, set allow_url_fopen=1, '
                . 'or pass a PSR-18 client to setHttpClient().'
            ),
        };
    }

    /**
     * @return array{0: int, 1: string} [HTTP status, response body]
     */
    private function curlRequest(string $url, string $bodyJson, string $authHeader, ?float $timeout = null): array
    {
        $ch = $this->getCurlHandle($url);
        $headers = ['Content-Type: application/json'];
        if ($authHeader !== '') {
            $headers[] = $authHeader;
        }
        $timeout ??= (float) ($this->config['timeout'] ?? 5.0);
        // Milliseconds, not seconds: CURLOPT_TIMEOUT is an integer number of
        // seconds, so a sub-second timeout was silently truncated to 0, which
        // cURL reads as "no timeout at all" — the opposite of the request.
        $timeoutMs = max(1, (int) round($timeout * 1000));

        curl_setopt_array($ch, [
            CURLOPT_URL               => $url,
            CURLOPT_POSTFIELDS        => $bodyJson,
            CURLOPT_HTTPHEADER        => $headers,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_FOLLOWLOCATION    => false,   // a redirect means we asked the wrong address
            CURLOPT_TIMEOUT_MS        => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
        ]);
        $this->applyCurlTlsOptions($ch);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $errno = curl_errno($ch);
            // Only failures that prove the request never reached etcd may be
            // retried; a timeout may have been applied server-side already.
            $retryable = in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true);
            throw new ConnectionException('cURL error: ' . curl_error($ch), retryable: $retryable);
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $raw];
    }

    /**
     * Map options.ssl onto cURL. Without this the key silently did nothing on
     * the default driver, which pushed private-CA users toward disabling TLS.
     */
    private function applyCurlTlsOptions(\CurlHandle $ch): void
    {
        $ssl = $this->config['options']['ssl'] ?? null;
        if (!is_array($ssl)) {
            return;
        }
        if (array_key_exists('verify_peer', $ssl)) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, (bool) $ssl['verify_peer']);
        }
        if (array_key_exists('verify_peer_name', $ssl)) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $ssl['verify_peer_name'] ? 2 : 0);
        }
        foreach (['cafile' => CURLOPT_CAINFO, 'capath' => CURLOPT_CAPATH,
                  'local_cert' => CURLOPT_SSLCERT, 'local_pk' => CURLOPT_SSLKEY] as $key => $option) {
            if (!empty($ssl[$key])) {
                curl_setopt($ch, $option, $ssl[$key]);
            }
        }
        if (!empty($ssl['passphrase'])) {
            curl_setopt($ch, CURLOPT_KEYPASSWD, $ssl['passphrase']);
        }
    }

    /**
     * Native path for runtimes without ext-curl: PHP's own HTTP stream wrapper.
     * Same contract as curlRequest().
     *
     * @return array{0: int, 1: string} [HTTP status, response body]
     */
    private function streamRequest(string $url, string $bodyJson, string $authHeader, ?float $timeout = null): array
    {
        $headers = "Content-Type: application/json\r\n";
        if ($authHeader !== '') {
            $headers .= $authHeader . "\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => $headers,
                'content'         => $bodyJson,
                'timeout'         => $timeout ?? (float) ($this->config['timeout'] ?? 5.0),
                // 4xx/5xx carry an etcd error message in the body; capture it
                // instead of letting file_get_contents() return false.
                'ignore_errors'   => true,
                // A redirect means we asked the wrong address; cURL already
                // refuses to follow one, and PHP's wrapper must too.
                'follow_location' => 0,
            ],
            'ssl' => $this->config['options']['ssl'] ?? ['verify_peer' => true],
        ]);

        self::clearResponseHeaders();
        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            $reason = error_get_last()['message'] ?? 'unknown error';
            throw new ConnectionException(
                'Stream request to ' . $url . ' failed: ' . $reason,
                retryable: self::isConnectFailure($reason)
            );
        }

        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        return [self::statusFromHeaders($headers), $raw];
    }

    /**
     * $http_response_header is deprecated in PHP 8.5; PHP 8.4+ exposes the
     * same headers through http_get_last_response_headers().
     */
    private static function clearResponseHeaders(): void
    {
        if (function_exists('http_clear_last_response_headers')) {
            http_clear_last_response_headers();
        }
    }

    /**
     * True only for failures that prove nothing was sent: refused/resolve/
     * unreachable. A read timeout or a TLS/cert problem is not in this set.
     */
    private static function isConnectFailure(string $reason): bool
    {
        foreach (['Connection refused', 'getaddrinfo', 'Could not resolve', 'Network is unreachable', 'Failed to connect'] as $needle) {
            if (stripos($reason, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $headers */
    private static function statusFromHeaders(array $headers): int
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m)) {
                $status = (int) $m[1];   // keep the last: 100 Continue precedes the real status
            }
        }
        return $status;
    }

    private function getCurlHandle(string $url): \CurlHandle
    {
        $host = parse_url($url, PHP_URL_HOST) . ':' . (parse_url($url, PHP_URL_PORT) ?? '');
        if (!isset($this->curlHandles[$host])) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_TCP_NODELAY, true);
            $this->curlHandles[$host] = $ch;
        }
        return $this->curlHandles[$host];
    }

    private function decodeResponse(int $status, string $responseBody, bool $idempotent = false, string $path = ''): array
    {
        if ($status !== 200) {
            $this->throwForStatus($status, $responseBody, $path, $idempotent);
        }
        return json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Single place where an HTTP status becomes a typed exception.
     */
    private function throwForStatus(int $status, string $responseBody, string $path, bool $idempotent): never
    {
        $suffix = $path === '' ? '' : ': ' . $path;
        $errData = json_decode($responseBody, true);
        if (!is_array($errData)) {
            $message = "HTTP {$status}: " . substr($responseBody, 0, 200);
        } else {
            // `error` is usually a string but the gateway can nest an object
            // there; interpolating an array produced "Array to string conversion".
            $message = self::describeError($errData['message'] ?? $errData['error'] ?? "HTTP {$status}");
        }

        if ($status === 401 || $status === 403) {
            throw new AuthException("Authentication failed{$suffix}: {$message}", $status);
        }
        if ($status >= 500) {
            // 5xx may have been applied server-side: only replay read-only calls.
            throw new EtcdException("etcd server error{$suffix}: {$message}", retryable: $idempotent);
        }
        if ($status >= 400) {
            throw new EtcdException("etcd error{$suffix}: {$message}");
        }
        // 3xx and anything else unexpected: never treat as success.
        throw new EtcdException("unexpected HTTP {$status}{$suffix}: {$message}");
    }

    private function endpointUrl(string $path, ?string $endpoint = null): string
    {
        $scheme = $this->config['scheme'] ?? 'http';
        $host = $endpoint ?? $this->pickEndpoint();
        return "{$scheme}://{$host}{$path}";
    }

    private static function decodeB64(string $s): string
    {
        $decoded = base64_decode($s, true);
        return $decoded !== false ? $decoded : $s;
    }

    /**
     * Random pick, never repeating the endpoint that just failed when there is
     * an alternative (a memoryless random pick hits a dead node again ~12.5% of
     * the time with 2 nodes and the default 2 retries).
     */
    private function pickEndpoint(?string $avoid = null): string
    {
        if ($avoid !== null && count($this->endpoints) > 1) {
            $candidates = array_values(array_diff($this->endpoints, [$avoid]));
            if ($candidates !== []) {
                return $candidates[array_rand($candidates)];
            }
        }
        return $this->endpoints[array_rand($this->endpoints)];
    }
}
