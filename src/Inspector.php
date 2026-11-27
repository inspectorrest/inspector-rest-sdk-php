<?php

declare(strict_types=1);

namespace InspectorRest;

use InspectorRest\Internal\BodyReader;
use InspectorRest\Internal\Config;
use InspectorRest\Internal\Key;
use InspectorRest\Internal\Log;
use InspectorRest\Internal\Rec;
use InspectorRest\Internal\UrlFilter;

/**
 * Records the HTTP requests of an application and ships them to inspector.rest.
 *
 * An adapter (`GuzzleMiddleware`, or your own code) reports the lifecycle of a request through
 * `onRequest`, `onResponse`, `onBody`, `onRetry`, `onError` and `onSettled`. The events of one
 * request (matched by `request_id`) are merged into one record with all of its attempts.
 * Every method is safe to call from application code: nothing the SDK does can throw into it.
 *
 * Nothing is sent while the application runs. In PHP-FPM the records go out in one batch after
 * `fastcgi_finish_request()` has flushed the response; in CLI workers they go out by time and
 * size from inside these calls and when the script ends. Ingest being down costs a request at
 * most the connect timeout (200 ms, after the response) and the circuit breaker stops later
 * attempts; with APCu that state is shared by all workers.
 *
 * Config (all optional except `server_key`; names match the Node SDK):
 *
 * - `server_key`: ingest key `irk_<org-slug>_<secret>`. The API origin is derived from it
 *   (`https://<org-slug>.api.inspector.rest`). Without a usable key the SDK does nothing.
 * - `server_url`: API origin override for local development.
 * - `service`: service name stored with every batch.
 * - `labels`: labels added to every request.
 * - `capture_body`: `always` (default), `on_error` or `never`. Nothing is read from a body stream
 *   unless the body is going to be recorded.
 * - `max_body_bytes`: cut text bodies at this many bytes (on a character boundary).
 * - `capture_binary` (false), `max_binary_bytes` (10 MiB): upload binary bodies as multipart parts.
 * - `sample_rate` (1): fraction of requests recorded.
 * - `include_hosts`, `exclude_hosts`, `include_paths`, `exclude_paths`: `*` wildcard patterns.
 * - `redact_headers`, `redact_fields`: names whose values become `[redacted]`.
 * - `redact_hook`: `function (array &$record): mixed`, return `false` to drop the record.
 * - `error_details`: `function (mixed $error): mixed`, extra data stored as `details`.
 * - `batch_bytes` (1 MiB), `flush_interval_ms` (1000), `max_queue_bytes` (16 MiB, also limited to a
 *   quarter of the free memory), `timeout_ms` (3000), `connect_timeout_ms` (200),
 *   `close_timeout_ms` (5000), `in_progress_after_ms` (2000), `compression` (`auto`, `zstd`, `gzip`,
 *   `none`), `failure_threshold` (3), `circuit_open_ms` (30000).
 * - `auto_flush` (true): register the shutdown flush and, in CLI workers, flush by time and size.
 *   With `false` only `flush()` and `close()` send.
 * - `long_running`: force (`true`) or disable (`false`) the CLI-worker behavior; detected from the SAPI by default.
 * - `sender`: a `Sender` replacing the curl transport.
 * - `store`: a `Store` for the state that outlives one request (circuit breaker, quota pause, invalid
 *   key, dropped counters); `ApcuStore` when APCu is available, else `MemoryStore`.
 * - For testing: `finish_request` (`function (): void` called instead of `fastcgi_finish_request()`)
 *   and `clock` (`function (): float`, the current time in seconds).
 *
 * Labels merge per key, later sources win: runtime identity (`server_host`, `app_package`,
 * `app_commit`) < `labels` < `Labels::with(...)` context < labels of the request.
 */
final class Inspector
{
    /** A request that never settles is forgotten after this long. */
    private const ABANDON_MS = 11 * 60 * 1000;

    /** Requests tracked at the same time. */
    private const MAX_PENDING = 10000;

    private ?Transport $transport = null;
    private ?Config $config = null;
    private ?UrlFilter $filter = null;

    /** @var array<string, Rec> running requests */
    private array $pending = [];

    /** @var array<string, Rec> finished requests that are still queued (late events can still join them) */
    private array $queued = [];

    private bool $keepBodies = true;
    private bool $shutdownRegistered = false;
    private bool $finished = false;
    private bool $closed = false;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        try {
            $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8);
            $cfg = new Config($config);

            if ($cfg->serverKey === '') {
                Log::warn('no_key', 'server_key not provided: nothing will be sent (use the ingest key of an environment, irk_…)', $cfg->store);

                return;
            }
            try {
                $origin = Key::origin($cfg->serverKey, $cfg->serverUrl);
            } catch (\InvalidArgumentException $e) {
                Log::warn('bad_url', $e->getMessage() . ': nothing will be sent', $cfg->store);

                return;
            }
            if ($origin === null) {
                Log::warn('bad_key', 'server_key is not an ingest key (irk_<org-slug>_<secret>): nothing will be sent', $cfg->store);

                return;
            }

            $this->config = $cfg;
            $this->keepBodies = $cfg->captureBody !== 'never';
            $this->filter = UrlFilter::fromConfig($cfg);
            $this->transport = new Transport(
                $cfg,
                $origin,
                static fn (): array => RuntimeIdentity::get($trace),
                function (Rec $rec): void {
                    if (($this->queued[$rec->id] ?? null) === $rec) {
                        unset($this->queued[$rec->id]);
                    }
                },
                function (): void {
                    $this->pending = [];
                    $this->queued = [];
                },
            );
        } catch (\Throwable $e) {
            $this->transport = null;
            $this->swallow($e);
        }
    }

    // ---- lifecycle events --------------------------------------------------------------

    /**
     * A request starts (attempt `attempt`, default 1).
     *
     * Payload: `request_id`, `labels?`, `attempt?`, `method`, `url`, `headers?`, `proxy_url?`,
     * `body?` (string, `BodySource`, PSR-7 stream or array).
     *
     * @param array<string, mixed> $p
     */
    public function onRequest(array $p): void
    {
        $transport = $this->transport;
        if ($transport === null || $this->closed) {
            return;
        }

        try {
            $id = $p['request_id'] ?? null;
            if (!is_string($id) || $id === '') {
                return;
            }

            $rec = $this->find($id);
            if ($rec === null) {
                $url = is_string($p['url'] ?? null) ? $p['url'] : '';
                if ($this->config->sampleRate < 1.0 && mt_rand() / mt_getrandmax() >= $this->config->sampleRate) {
                    return;
                }
                if ($this->filter !== null && !$this->filter->test($url)) {
                    return;
                }
                if (!$transport->canCapture()) {
                    $this->handleClosedGate($transport);

                    return;
                }

                $rec = new Rec($id, is_string($p['method'] ?? null) ? $p['method'] : '', $url, Labels::current());
                $this->remember($rec);
                $this->armShutdown();
            }
            $rec->onRequest($p, $this->keepBodies);
        } catch (\Throwable $e) {
            $this->swallow($e);
        }
    }

    /**
     * The response headers arrived. Payload: `request_id`, `labels?`, `attempt?`, `status`, `headers?`, `duration_ms?`.
     *
     * @param array<string, mixed> $p
     */
    public function onResponse(array $p): void
    {
        $this->event($p, static fn (Rec $rec) => $rec->onResponse($p));
    }

    /**
     * The response body was read. Payload: `request_id`, `labels?`, `attempt?`, `bytes?`,
     * `parse_ok?`, `read_ms?`, `raw_body?` (string, `BodySource`, PSR-7 stream or array).
     *
     * @param array<string, mixed> $p
     */
    public function onBody(array $p): void
    {
        $keep = $this->keepBodies;
        $this->event($p, static fn (Rec $rec) => $rec->onBody($p, $keep));
    }

    /**
     * A retry was decided. Payload: `request_id`, `labels?`, `attempt?`, `policy?`, `stage?`, `delay_ms?`, `exhausted?`.
     *
     * @param array<string, mixed> $p
     */
    public function onRetry(array $p): void
    {
        $this->event($p, static fn (Rec $rec) => $rec->onRetry($p));
    }

    /**
     * An error happened. Payload: `request_id`, `labels?`, `attempt?` (omit it for an error of the
     * request as a whole), `phase?` (`network`, `http`, `parse`, `domain`, ...), `error` (Throwable or message).
     * A `domain` error is request-level and is kept even when it arrives after `onSettled`.
     *
     * @param array<string, mixed> $p
     */
    public function onError(array $p): void
    {
        $this->event($p, static fn (Rec $rec) => $rec->onError($p));
    }

    /**
     * The request is over. Payload: `request_id`, `labels?`, `method?`, `url?`, `attempts?`,
     * `outcome` (`ok` or `error`), `duration_ms?`, `error?`.
     *
     * @param array<string, mixed> $p
     */
    public function onSettled(array $p): void
    {
        $transport = $this->transport;
        if ($transport === null || $this->closed) {
            return;
        }

        try {
            $id = $p['request_id'] ?? null;
            $rec = is_string($id) ? ($this->pending[$id] ?? null) : null;
            if ($rec === null) {
                return;
            }

            $rec->onSettled($p);
            if ($rec->method === '' && is_string($p['method'] ?? null)) {
                $rec->method = $p['method'];
            }
            if ($rec->url === '' && is_string($p['url'] ?? null)) {
                $rec->url = $p['url'];
            }
            unset($this->pending[$rec->id]);

            $this->finalize($rec, $transport);
        } catch (\Throwable $e) {
            $this->swallow($e);
        }
    }

    // ---- delivery ----------------------------------------------------------------------

    /**
     * Sends everything recorded so far, now (requests still running are reported as in progress
     * when they are older than `in_progress_after_ms`). Bounded by `close_timeout_ms`; never throws.
     */
    public function flush(): void
    {
        if ($this->transport === null || $this->closed) {
            return;
        }
        try {
            $this->reportInProgress(false);
            $this->transport->probeIfDue();
            $this->transport->flush();
        } catch (\Throwable $e) {
            $this->swallow($e);
        }
    }

    /**
     * Final delivery attempt (requests still running are reported as in progress), then stops
     * the inspector. Call it when a long-running worker shuts down; PHP-FPM requests do it
     * automatically after the response.
     */
    public function close(): void
    {
        $this->terminate(false);
    }

    /**
     * For long-running loops that record rarely: sends by time when due. The recording calls do
     * this themselves; use it only from a loop that waits a long time between requests.
     */
    public function tick(): void
    {
        if ($this->transport === null || $this->closed || !$this->autoFlush()) {
            return;
        }
        try {
            $this->reportInProgress(false);
            $this->transport->flushIfDue();
        } catch (\Throwable $e) {
            $this->swallow($e);
        }
    }

    /** @return array<string, int|string> counters for diagnostics */
    public function stats(): array
    {
        if ($this->transport === null) {
            return ['state' => Transport::DISABLED, 'pending_requests' => 0];
        }

        return $this->transport->stats() + ['pending_requests' => count($this->pending)];
    }

    /** @internal Registered with `register_shutdown_function`. */
    public function onShutdown(): void
    {
        $error = error_get_last();
        if ($error !== null && str_contains($error['message'], 'Allowed memory size')) {
            // Out of memory: do not allocate more.
            $this->pending = [];
            $this->queued = [];
            $this->closed = true;

            return;
        }
        $this->terminate(true);
    }

    // ---- internals ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $p
     * @param callable(Rec): void $apply
     */
    private function event(array $p, callable $apply): void
    {
        if ($this->transport === null || $this->closed) {
            return;
        }
        try {
            $id = $p['request_id'] ?? null;
            $rec = is_string($id) ? $this->find($id) : null;
            if ($rec !== null) {
                $apply($rec);
            }
        } catch (\Throwable $e) {
            $this->swallow($e);
        }
    }

    private function find(string $id): ?Rec
    {
        return $this->pending[$id] ?? $this->queued[$id] ?? null;
    }

    private function remember(Rec $rec): void
    {
        if (count($this->pending) >= self::MAX_PENDING) {
            unset($this->pending[array_key_first($this->pending)]);
        }
        $this->pending[$rec->id] = $rec;
    }

    private function finalize(Rec $rec, Transport $transport): void
    {
        if ($this->config->captureBody === 'on_error' && !$rec->failed()) {
            $rec->releaseBodies();
        } else {
            BodyReader::materialize($rec, $this->config);
        }

        if ($rec->snapshotQueued !== null) {
            $rec->snapshotQueued->superseded = true;
        }
        $this->queued[$rec->id] = $rec;
        $transport->enqueue($rec);

        if ($this->autoFlush()) {
            $this->reportInProgress(false);
            $transport->flushIfDue();
        }
    }

    /** Reports requests that are still running as "in progress" (all of them when `$all`). */
    private function reportInProgress(bool $all): void
    {
        if ($this->transport === null || $this->pending === []) {
            return;
        }

        foreach ($this->pending as $id => $rec) {
            $age = $rec->elapsedMs();
            if (!$all && $age < $this->config->inProgressAfterMs) {
                break;
            }
            if ($age > self::ABANDON_MS) {
                unset($this->pending[$id]);
                continue;
            }
            if ($rec->progressSent) {
                continue;
            }

            $snapshot = $rec->snapshot();
            if ($this->config->captureBody === 'on_error') {
                $snapshot->releaseBodies();
            } else {
                BodyReader::materialize($snapshot, $this->config);
            }
            $rec->progressSent = true;
            $rec->snapshotQueued = $snapshot;
            $this->transport->enqueue($snapshot);
        }
    }

    private function handleClosedGate(Transport $transport): void
    {
        if (!$transport->probePending()) {
            return;
        }
        if ($transport->isLongRunning() && $this->autoFlush()) {
            $transport->probeIfDue();
        } else {
            $this->armShutdown();
        }
    }

    private function autoFlush(): bool
    {
        return $this->config !== null && $this->config->autoFlush;
    }

    private function armShutdown(): void
    {
        if ($this->shutdownRegistered || !$this->autoFlush()) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function([$this, 'onShutdown']);
    }

    private function terminate(bool $afterResponse): void
    {
        if ($this->closed || $this->transport === null) {
            return;
        }

        try {
            $transport = $this->transport;
            if ($afterResponse && ($this->pending !== [] || $transport->hasWork() || $transport->probePending())) {
                try {
                    $this->finishRequest();
                } catch (\Throwable $e) {
                    $this->swallow($e);
                }
            }
            $this->reportInProgress(true);
            $transport->close();
        } catch (\Throwable $e) {
            $this->swallow($e);
        }

        $this->closed = true;
        $this->pending = [];
        $this->queued = [];
    }

    /** Hands the response to the client so sending does not delay it (PHP-FPM, LiteSpeed, or `finish_request`). */
    private function finishRequest(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;

        $custom = $this->config->finishRequest;
        if ($custom !== null) {
            $custom();

            return;
        }
        if ($this->transport !== null && $this->transport->isLongRunning()) {
            return;
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
    }

    /** Errors inside the SDK never reach the application; they are logged at most once a minute. */
    private function swallow(\Throwable $e): void
    {
        Log::warn('internal', 'internal error ignored: ' . $e::class . ': ' . $e->getMessage(), $this->config?->store);
    }
}
