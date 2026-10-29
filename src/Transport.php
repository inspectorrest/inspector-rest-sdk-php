<?php

declare(strict_types=1);

namespace InspectorRest;

use InspectorRest\Internal\Batch;
use InspectorRest\Internal\Config;
use InspectorRest\Internal\Memory;
use InspectorRest\Internal\Rec;
use InspectorRest\Internal\Sdk;
use InspectorRest\Internal\Serialized;
use InspectorRest\Internal\Serializer;

/**
 * Queue, batching and delivery of finished records to `POST {origin}/api/ingest`.
 *
 * A PHP process usually lives for one request, so nothing is sent while the request runs:
 * the records wait in memory and go out in one batch after the response has been flushed
 * (see `Inspector`). Whatever has to outlive a process lives in the `Store` (APCu when
 * available): the circuit breaker, the quota pause, a disabled key and the dropped counters.
 * Without APCu each process starts from a clean state.
 *
 * No send ever waits longer than the connect timeout when the server is unreachable, and
 * after a failure the circuit breaker keeps later sends and later captures away.
 *
 * @internal Only `newRequestId()` is public API.
 */
final class Transport
{
    public const ACTIVE = 'active';
    public const QUOTA_EXCEEDED = 'quota_exceeded';
    public const DISABLED = 'disabled';
    public const CLOSED = 'closed';

    private const QUOTA_RETRY_SECONDS = 60.0;
    private const MIN_BATCH_BYTES = 65536;
    private const MAX_BACKOFF_SECONDS = 30.0;

    private static ?string $instanceId = null;
    private static int $instancePid = 0;
    private static int $seq = 0;

    private readonly Store $store;
    private readonly Sender $sender;
    private readonly string $url;
    private readonly string $prefix;
    private readonly Serializer $serializer;
    private readonly bool $longRunning;
    private readonly int $maxQueueBytes;

    /** @var \SplQueue<Rec> */
    private \SplQueue $queue;
    private int $queueBytes = 0;
    /** @var list<Batch> */
    private array $retryList = [];

    private string $status = self::ACTIVE;
    private ?string $codec;
    private int $batchBytes;
    private bool $closing = false;
    private bool $probePending = false;
    private bool $probeClaimed = false;
    private float $gateCheckedAt = 0.0;
    private bool $captureOpen = true;
    private bool $circuitRefusal = false;
    private float $lastFlushAt;
    private float $nextSendAt = 0.0;
    private int $consecutiveFailures = 0;
    private int $lastDropReported = 0;

    private int $sentRecords = 0;
    private int $sentBatches = 0;
    private int $rejectedRecords = 0;
    private int $sendFailures = 0;
    private int $captured = 0;

    /**
     * @param \Closure(Rec): void $onDequeue a record left the queue (sent, evicted or discarded)
     * @param \Closure(): void $onCaptureStopped capturing stopped (quota, invalid key): forget running requests
     * @param \Closure(): array<string, string> $identity runtime identity labels
     */
    public function __construct(
        private readonly Config $config,
        string $origin,
        \Closure $identity,
        private readonly \Closure $onDequeue,
        private readonly \Closure $onCaptureStopped,
    ) {
        $this->url = $origin . Sdk::INGEST_PATH;
        $this->prefix = 'inspector_rest:' . substr(sha1($origin . '|' . $config->serverKey), 0, 16) . ':';
        $this->store = $config->store ?? (ApcuStore::available() ? new ApcuStore() : MemoryStore::shared());
        $this->sender = $config->sender ?? new CurlSender();
        $this->serializer = new Serializer($config, $identity);
        $this->longRunning = $config->longRunning ?? in_array(PHP_SAPI, ['cli', 'phpdbg', 'embed'], true);
        $this->maxQueueBytes = Memory::queueBound($config->maxQueueBytes);
        $this->batchBytes = $config->batchBytes;
        $this->queue = new \SplQueue();
        $this->codec = $this->initialCodec($config->compression);
        $this->lastFlushAt = $this->now();
    }

    /** UUID v4 for a request id. */
    public static function newRequestId(): string
    {
        return self::uuid();
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isLongRunning(): bool
    {
        return $this->longRunning;
    }

    public function probePending(): bool
    {
        return $this->probePending;
    }

    public function hasWork(): bool
    {
        return $this->status === self::ACTIVE && (!$this->queue->isEmpty() || $this->retryList !== []);
    }

    // ---- capture gate ----------------------------------------------------------------

    /**
     * Whether a new request should be recorded. Looks at the shared state (disabled key,
     * quota pause, open circuit) at most once a second. While the circuit is open in a
     * request-bound process, requests are not recorded and counted as dropped instead.
     */
    public function canCapture(): bool
    {
        if ($this->status === self::CLOSED || $this->status === self::DISABLED) {
            return false;
        }

        $now = $this->now();
        if ($this->gateCheckedAt === 0.0 || $now - $this->gateCheckedAt >= 1.0 || $this->status === self::QUOTA_EXCEEDED) {
            $this->gateCheckedAt = $now;
            $this->refreshGate($now);
        }

        if ($this->circuitRefusal) {
            $this->addDropped(1, 0, 0);
        }

        return $this->captureOpen;
    }

    private function refreshGate(float $now): void
    {
        $this->circuitRefusal = false;

        if ($this->store->get($this->prefix . 'disabled') !== null) {
            $this->status = self::DISABLED;
            $this->captureOpen = false;
            $this->forgetQueued();

            return;
        }

        $pausedUntil = $this->store->get($this->prefix . 'pause');
        if (is_numeric($pausedUntil)) {
            $this->status = self::QUOTA_EXCEEDED;
            $this->captureOpen = false;
            if ($now >= (float) $pausedUntil && !$this->probePending) {
                // Only one process of the pool probes; the others wait for its result.
                if ($this->probeClaimed || $this->store->add($this->prefix . 'probe', 1, 20)) {
                    $this->probeClaimed = true;
                    $this->probePending = true;
                }
            }

            return;
        }

        if ($this->status === self::QUOTA_EXCEEDED) {
            $this->status = self::ACTIVE;
        }

        if (!$this->longRunning && $this->circuitOpen($now)) {
            $this->captureOpen = false;
            $this->circuitRefusal = true;

            return;
        }

        $this->captureOpen = true;
    }

    // ---- queue ------------------------------------------------------------------------

    public function enqueue(Rec $rec): void
    {
        if ($this->status !== self::ACTIVE) {
            ($this->onDequeue)($rec);

            return;
        }

        $rec->queuedSize = $rec->measure();
        $this->queue->enqueue($rec);
        $this->queueBytes += $rec->queuedSize;
        $this->captured++;

        while ($this->heldBytes() > $this->maxQueueBytes && $this->evictOldest()) {
            // evicting
        }
    }

    public function addDropped(int $records, int $textBodies, int $binaryBodies): void
    {
        try {
            foreach (['records' => $records, 'text_bodies' => $textBodies, 'binary_bodies' => $binaryBodies] as $field => $count) {
                if ($count > 0) {
                    $this->store->increment($this->prefix . 'dropped_' . $field, $count, 3600);
                }
            }
        } catch (\Throwable) {
            // counters are best effort
        }
    }

    private function heldBytes(): int
    {
        $bytes = $this->queueBytes;
        foreach ($this->retryList as $batch) {
            $bytes += $batch->bytes();
        }

        return $bytes;
    }

    private function evictOldest(): bool
    {
        $old = array_shift($this->retryList);
        if ($old !== null) {
            $this->addDropped($old->recordCount() + $old->dropped['records'], $old->dropped['text_bodies'], $old->dropped['binary_bodies']);

            return true;
        }
        if ($this->queue->isEmpty()) {
            return false;
        }
        $rec = $this->queue->dequeue();
        $this->queueBytes -= $rec->queuedSize;
        ($this->onDequeue)($rec);
        if (!$rec->inProgress) {
            $this->addDropped(1, 0, 0);
        }

        return true;
    }

    /** Drops everything that waits (queue and re-send list), counting the records. */
    private function discardAll(bool $count): void
    {
        $records = 0;
        $text = 0;
        $binary = 0;
        foreach ($this->retryList as $batch) {
            $records += $batch->recordCount() + $batch->dropped['records'];
            $text += $batch->dropped['text_bodies'];
            $binary += $batch->dropped['binary_bodies'];
        }
        $this->retryList = [];
        while (!$this->queue->isEmpty()) {
            $rec = $this->queue->dequeue();
            ($this->onDequeue)($rec);
            if (!$rec->inProgress && !$rec->superseded) {
                $records++;
            }
        }
        $this->queueBytes = 0;
        if ($count) {
            $this->addDropped($records, $text, $binary);
        }
    }

    /** Empties the queue without counting (capture stopped: quota, invalid key). */
    private function forgetQueued(): void
    {
        $this->discardAll(false);
        ($this->onCaptureStopped)();
    }

    // ---- when to send -------------------------------------------------------------------

    /**
     * Long-running processes (CLI workers) send by time and size from inside the event
     * calls; request-bound processes only when the queue grows large (a safety valve) and
     * otherwise after the response.
     */
    public function flushIfDue(): void
    {
        if ($this->status !== self::ACTIVE || ($this->queue->isEmpty() && $this->retryList === [])) {
            return;
        }

        $now = $this->now();
        if ($now < $this->nextSendAt) {
            return;
        }

        if ($this->longRunning) {
            $due = $this->queueBytes >= $this->batchBytes
                || $now - $this->lastFlushAt >= $this->config->flushIntervalMs / 1000
                || ($this->retryList !== [] && $this->retryList[0]->readyAt <= $now);
        } else {
            $due = $this->queueBytes >= intdiv($this->maxQueueBytes, 2);
        }

        if ($due) {
            $this->flush();
        }
    }

    /** Sends what is queued, honoring the back-off and the circuit; bounded by `close_timeout_ms`. */
    public function flush(): void
    {
        $this->run(false);
    }

    /** Final delivery attempt (back-off ignored once), then stops. */
    public function close(): void
    {
        if ($this->status === self::CLOSED) {
            return;
        }
        $this->closing = true;
        $this->probeIfDue();
        $this->run(true);
        $this->discardAll(true);
        $this->status = self::CLOSED;
    }

    private function run(bool $force): void
    {
        if ($this->status !== self::ACTIVE) {
            return;
        }

        $deadline = $this->now() + $this->config->closeTimeoutMs / 1000;
        $this->lastFlushAt = $this->now();

        while ($this->status === self::ACTIVE && $this->now() < $deadline) {
            if ($this->circuitOpen($this->now())) {
                if (!$this->longRunning || $this->closing) {
                    $this->discardAll(true);
                }
                break;
            }

            $batch = $this->takeRetry($force) ?? $this->buildBatch();
            if ($batch === null) {
                break;
            }
            if ($this->deliver($batch, $deadline) && (!$this->longRunning || $this->closing)) {
                // The server is unreachable and this process cannot wait for it: no further attempts.
                $this->discardAll(true);
                break;
            }
            if (!$force && $this->now() < $this->nextSendAt) {
                break;
            }
        }
    }

    private function takeRetry(bool $force): ?Batch
    {
        $first = $this->retryList[0] ?? null;
        if ($first === null) {
            return null;
        }
        if (!$force && $first->readyAt > $this->now()) {
            return null;
        }

        return array_shift($this->retryList);
    }

    // ---- batches ------------------------------------------------------------------------

    private function buildBatch(): ?Batch
    {
        if ($this->queue->isEmpty()) {
            return null;
        }

        $entries = [];
        $bytes = 0;
        $dropped = $this->takeDropped();

        while (!$this->queue->isEmpty() && $bytes < $this->batchBytes) {
            $rec = $this->queue->dequeue();
            $this->queueBytes -= $rec->queuedSize;
            ($this->onDequeue)($rec);
            if ($rec->superseded) {
                continue;
            }

            try {
                $out = $this->serializer->serialize($rec);
            } catch (\Throwable $e) {
                $this->warn('serialize', 'a record was skipped, serialization failed: ' . $e->getMessage());
                $dropped['records']++;
                continue;
            }
            if ($out === null) {
                continue;
            }

            $dropped['text_bodies'] += $out->droppedText;
            $dropped['binary_bodies'] += $out->droppedBinary;
            $entries[] = $out;
            $bytes += $out->bytes();
        }

        if ($entries === [] && array_sum($dropped) === 0) {
            return null;
        }
        if ($entries === []) {
            // Only counters to report: they travel with the next batch that carries records.
            $this->returnDropped($dropped);

            return null;
        }

        return $this->newBatch($entries, $dropped);
    }

    /**
     * @param list<Serialized> $entries
     * @param array{records: int, text_bodies: int, binary_bodies: int} $dropped
     */
    private function newBatch(array $entries, array $dropped): Batch
    {
        [$instanceId, $seq] = self::nextSeq();

        return new Batch($seq, $instanceId . ':' . $seq, $dropped, $entries);
    }

    /** @return array{records: int, text_bodies: int, binary_bodies: int} */
    private function takeDropped(): array
    {
        $out = ['records' => 0, 'text_bodies' => 0, 'binary_bodies' => 0];
        try {
            foreach (array_keys($out) as $field) {
                $key = $this->prefix . 'dropped_' . $field;
                $value = $this->store->get($key);
                if (is_int($value) && $value > 0) {
                    $this->store->increment($key, -$value, 3600);
                    $out[$field] = $value;
                }
            }
        } catch (\Throwable) {
            // counters are best effort
        }

        return $out;
    }

    /** @param array{records: int, text_bodies: int, binary_bodies: int} $dropped */
    private function returnDropped(array $dropped): void
    {
        $this->addDropped($dropped['records'], $dropped['text_bodies'], $dropped['binary_bodies']);
    }

    /**
     * Sends one batch and applies the answer. Returns true when the send failed in a way
     * that a later attempt could fix (unreachable, timeout, 5xx).
     */
    private function deliver(Batch $batch, float $deadline): bool
    {
        $result = $this->transmit($batch, $deadline);
        $kind = $result['kind'];

        switch ($kind) {
            case 'ok':
                $this->onSuccess($batch, $result['body'] ?? '');

                return false;
            case 'unauthorized':
                $this->disable('the ingest key was rejected (401): inspector disabled. Check `server_key`.');

                return false;
            case 'quota':
                $this->enterPause($result['delay'] ?? self::QUOTA_RETRY_SECONDS, $result['code'] ?? Sdk::QUOTA_EXCEEDED_CODE);

                return false;
            case 'split':
                $this->onTooLarge($batch);

                return false;
            case 'encoding':
                $this->codec = function_exists('gzencode') ? 'gzip' : null;
                array_unshift($this->retryList, $batch);

                return false;
            case 'drop':
                $this->addDropped($batch->recordCount() + $batch->dropped['records'], $batch->dropped['text_bodies'], $batch->dropped['binary_bodies']);
                $this->warn('drop', sprintf('batch of %d records dropped (HTTP %d): %s', $batch->recordCount(), $result['status'] ?? 0, $result['detail'] ?? ''));

                return false;
            default:
                $this->onFailure($batch, $result);

                return true;
        }
    }

    /** @return array{kind: string, status?: int, delay?: float, detail?: string, body?: string, code?: string} */
    private function transmit(Batch $batch, float $deadline): array
    {
        try {
            [$body, $contentType] = $this->assemble($batch);
            [$payload, $codec] = $this->compress($body);
            unset($body);

            $headers = [
                Sdk::KEY_HEADER => $this->config->serverKey,
                'content-type' => $contentType,
                'accept' => 'application/json',
                'user-agent' => Sdk::NAME . '/' . Sdk::VERSION,
            ];
            if ($codec !== null) {
                $headers['content-encoding'] = $codec;
            }

            $remainingMs = max(1, (int) (($deadline - $this->now()) * 1000));
            $timeoutMs = min($this->config->timeoutMs, $remainingMs);
            $response = $this->sender->send($this->url, $headers, $payload, min($this->config->connectTimeoutMs, $timeoutMs), $timeoutMs);
        } catch (\Throwable $e) {
            return ['kind' => 'retry', 'detail' => $e->getMessage()];
        }

        return $this->classify($response);
    }

    /** @return array{kind: string, status?: int, delay?: float, detail?: string, body?: string, code?: string} */
    private function classify(SendResult $response): array
    {
        $status = $response->status;
        $delay = self::parseRetryAfter($response->retryAfter);

        if ($status === 0) {
            return ['kind' => 'retry', 'detail' => $response->error ?? 'no response'];
        }
        if ($status >= 200 && $status < 300) {
            return ['kind' => 'ok', 'status' => $status, 'body' => $response->body];
        }
        if ($status === 401) {
            return ['kind' => 'unauthorized', 'status' => $status];
        }
        if ($status === 413) {
            return ['kind' => 'split', 'status' => $status];
        }
        if ($status === 415 && $this->codec === 'zstd') {
            return ['kind' => 'encoding', 'status' => $status];
        }

        $code = self::errorCode($response->body);
        if ($status === 429 && $code === Sdk::QUOTA_EXCEEDED_CODE) {
            return ['kind' => 'quota', 'status' => $status, 'delay' => $delay ?? self::QUOTA_RETRY_SECONDS, 'code' => $code];
        }
        if ($status === 403 && $code === Sdk::SUSPENDED_CODE) {
            return ['kind' => 'quota', 'status' => $status, 'delay' => $delay ?? self::QUOTA_RETRY_SECONDS, 'code' => $code];
        }
        if ($status === 429 || $status === 408 || $status >= 500) {
            return ['kind' => 'retry', 'status' => $status, 'detail' => 'HTTP ' . $status] + ($delay === null ? [] : ['delay' => $delay]);
        }

        return ['kind' => 'drop', 'status' => $status, 'detail' => substr($response->body, 0, 200)];
    }

    private function onSuccess(Batch $batch, string $body): void
    {
        $this->sentBatches++;
        $this->sentRecords += $batch->recordCount();
        $this->consecutiveFailures = 0;
        $this->nextSendAt = 0.0;
        $this->recordSuccess();

        if (strlen($body) > 2) {
            $decoded = json_decode($body, true);
            $rejected = is_array($decoded) && is_array($decoded['rejected'] ?? null) ? count($decoded['rejected']) : 0;
            if ($rejected > 0) {
                $this->rejectedRecords += $rejected;
                $first = $decoded['rejected'][0]['reason'] ?? null;
                $this->warn('rejected', sprintf('%d record(s) rejected by the server%s', $rejected, is_string($first) ? ' (first: ' . $first . ')' : ''));
            }
        }
    }

    private function onTooLarge(Batch $batch): void
    {
        $count = $batch->recordCount();
        $this->batchBytes = max(self::MIN_BATCH_BYTES, intdiv($batch->bytes(), 2));
        if ($count < 2) {
            $this->addDropped($count + $batch->dropped['records'], $batch->dropped['text_bodies'], $batch->dropped['binary_bodies']);
            $this->warn('413', sprintf('a single record of %d bytes was rejected as too large and cannot be split further; dropped', $batch->bytes()));

            return;
        }

        $half = intdiv($count + 1, 2);
        $left = $this->newBatch(array_slice($batch->entries, 0, $half), $batch->dropped);
        $right = $this->newBatch(array_slice($batch->entries, $half), ['records' => 0, 'text_bodies' => 0, 'binary_bodies' => 0]);
        array_unshift($this->retryList, $left, $right);
    }

    /** @param array{kind: string, status?: int, delay?: float, detail?: string} $result */
    private function onFailure(Batch $batch, array $result): void
    {
        $this->sendFailures++;
        $this->recordFailure($result['delay'] ?? null, $result['detail'] ?? 'unreachable');

        if ($this->closing || !$this->longRunning) {
            // This process ends with the request: nothing can wait for the server to come back.
            $this->addDropped($batch->recordCount() + $batch->dropped['records'], $batch->dropped['text_bodies'], $batch->dropped['binary_bodies']);

            return;
        }

        $this->consecutiveFailures++;
        $batch->failures++;
        $backoff = min(self::MAX_BACKOFF_SECONDS, 0.5 * 2 ** min(10, $this->consecutiveFailures - 1)) * (0.5 + mt_rand() / mt_getrandmax() * 0.5);
        $delay = max($result['delay'] ?? 0.0, $backoff);
        if ($this->circuitOpen($this->now())) {
            $delay = max($delay, $this->config->circuitOpenMs / 1000);
        }
        $this->nextSendAt = $this->now() + $delay;
        $batch->readyAt = $this->nextSendAt;

        $at = count($this->retryList);
        while ($at > 0 && $this->retryList[$at - 1]->seq > $batch->seq) {
            $at--;
        }
        array_splice($this->retryList, $at, 0, [$batch]);
        while ($this->heldBytes() > $this->maxQueueBytes && $this->evictOldest()) {
            // evicting
        }
    }

    // ---- wire encoding --------------------------------------------------------------------

    /** @return array{0: string, 1: string} [body, content type] */
    private function assemble(Batch $batch): array
    {
        $head = '{"v":1,"sdk":' . json_encode(['name' => Sdk::NAME, 'version' => Sdk::VERSION, 'runtime' => 'php/' . PHP_VERSION])
            . ',"sent_at":' . (int) round($this->now() * 1000)
            . ',"service":' . json_encode($this->config->service, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            . ',"instance_id":' . json_encode(strstr($batch->batchId, ':', true) ?: $batch->batchId)
            . ',"seq":' . $batch->seq
            . ',"batch_id":' . json_encode($batch->batchId)
            . ',"dropped":' . json_encode($batch->dropped)
            . ',"records":[';

        // One implode: the pieces are the record strings already held, so the joined body is the only extra copy.
        $json = [$head];
        $parts = [];
        foreach ($batch->entries as $i => $entry) {
            if ($i > 0) {
                $json[] = ',';
            }
            $json[] = $entry->json;
            foreach ($entry->parts as $part) {
                $parts[] = $part;
            }
        }
        $json[] = ']}';

        if ($parts === []) {
            return [implode('', $json), 'application/json'];
        }

        $boundary = '----inspector' . bin2hex(random_bytes(12));
        $pieces = ['--' . $boundary . "\r\ncontent-disposition: form-data; name=\"" . Sdk::BATCH_PART_NAME . "\"\r\ncontent-type: application/json\r\n\r\n"];
        foreach ($json as $piece) {
            $pieces[] = $piece;
        }
        foreach ($parts as $part) {
            $pieces[] = "\r\n--" . $boundary . "\r\ncontent-disposition: form-data; name=\"" . $part->name . "\"\r\ncontent-type: " . $part->contentType . "\r\n\r\n";
            $pieces[] = $part->data;
        }
        $pieces[] = "\r\n--" . $boundary . "--\r\n";

        return [implode('', $pieces), 'multipart/form-data; boundary=' . $boundary];
    }

    /** @return array{0: string, 1: string|null} [payload, content-encoding] */
    private function compress(string $body): array
    {
        if ($this->codec === 'zstd' && function_exists('zstd_compress')) {
            $out = zstd_compress($body, 3);
            if (is_string($out)) {
                return [$out, 'zstd'];
            }
        }
        if ($this->codec !== null && function_exists('gzencode')) {
            $out = gzencode($body, 1);
            if (is_string($out)) {
                return [$out, 'gzip'];
            }
        }

        return [$body, null];
    }

    private function initialCodec(string $preference): ?string
    {
        if ($preference === 'none') {
            return null;
        }
        if (($preference === 'auto' || $preference === 'zstd') && function_exists('zstd_compress')) {
            return 'zstd';
        }

        return function_exists('gzencode') ? 'gzip' : null;
    }

    // ---- shared state: circuit breaker, pause, disabled -------------------------------------

    private function circuitOpen(float $now): bool
    {
        $until = $this->store->get($this->prefix . 'open');

        return is_numeric($until) && $now < (float) $until;
    }

    private function recordFailure(?float $retryAfter, string $detail): void
    {
        $ttl = (int) ceil($this->config->circuitOpenMs / 1000) * 2 + 60;

        if ($retryAfter !== null && $retryAfter > 0) {
            // The server said when to come back: honor it for every process.
            $this->openCircuit(min($retryAfter, 300.0));

            return;
        }

        $failures = $this->store->increment($this->prefix . 'fail', 1, $ttl);
        if ($failures >= $this->config->failureThreshold) {
            $this->openCircuit($this->config->circuitOpenMs / 1000);
            // Half-open afterwards: a single further failure opens the circuit again.
            $this->store->set($this->prefix . 'fail', max(0, $this->config->failureThreshold - 1), $ttl);
            $this->warn('down', sprintf('ingest unreachable (%s); not trying for %ds, requests are not affected', $detail, (int) round($this->config->circuitOpenMs / 1000)));
        }
    }

    private function openCircuit(float $seconds): void
    {
        $until = $this->now() + $seconds;
        $current = $this->store->get($this->prefix . 'open');
        if (is_numeric($current) && (float) $current > $until) {
            return;
        }
        $this->store->set($this->prefix . 'open', $until, (int) ceil($seconds) + 5);
    }

    private function recordSuccess(): void
    {
        $this->store->delete($this->prefix . 'fail');
        $this->store->delete($this->prefix . 'open');
    }

    private function enterPause(float $seconds, string $code): void
    {
        $seconds = max(1.0, $seconds);
        $this->status = self::QUOTA_EXCEEDED;
        $this->captureOpen = false;
        $this->probePending = false;
        $this->probeClaimed = false;
        $this->store->set($this->prefix . 'pause', $this->now() + $seconds, (int) ceil($seconds) + 120);
        $this->store->delete($this->prefix . 'probe');
        $this->forgetQueued();
        $this->warn('quota', $code === Sdk::SUSPENDED_CODE
            ? 'the organization is suspended: capturing paused, probing for it to lift'
            : 'monthly request limit reached: capturing paused, probing for the limit to lift');
    }

    private function disable(string $reason): void
    {
        if ($this->status === self::DISABLED) {
            return;
        }
        $this->status = self::DISABLED;
        $this->captureOpen = false;
        $this->store->set($this->prefix . 'disabled', 1, 3600);
        $this->forgetQueued();
        $this->warn('disabled', $reason);
    }

    /**
     * Sends an empty batch after the pause: the server answers 200 once recording is allowed again.
     * Runs after the response in request-bound processes (see `close()`), at once in long-running ones.
     */
    public function probeIfDue(): void
    {
        if (!$this->probePending || ($this->status !== self::QUOTA_EXCEEDED)) {
            return;
        }
        $this->probePending = false;

        $batch = $this->newBatch([], ['records' => 0, 'text_bodies' => 0, 'binary_bodies' => 0]);
        $result = $this->transmit($batch, $this->now() + $this->config->closeTimeoutMs / 1000);
        $this->probeClaimed = false;

        if ($result['kind'] === 'ok') {
            $this->store->delete($this->prefix . 'pause');
            $this->store->delete($this->prefix . 'probe');
            $this->status = self::ACTIVE;
            $this->captureOpen = true;
            $this->gateCheckedAt = 0.0;
            $this->warn('resumed', 'request limit lifted: capturing resumed');
        } elseif ($result['kind'] === 'unauthorized') {
            $this->disable('the ingest key was rejected (401): inspector disabled. Check `server_key`.');
        } else {
            $this->enterPause($result['kind'] === 'quota' ? ($result['delay'] ?? self::QUOTA_RETRY_SECONDS) : self::QUOTA_RETRY_SECONDS, $result['code'] ?? Sdk::QUOTA_EXCEEDED_CODE);
        }
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** @return array<string, int|string> */
    public function stats(): array
    {
        return [
            'state' => $this->status,
            'captured' => $this->captured,
            'sent_records' => $this->sentRecords,
            'sent_batches' => $this->sentBatches,
            'rejected_records' => $this->rejectedRecords,
            'send_failures' => $this->sendFailures,
            'queued_records' => count($this->queue),
            'held_bytes' => $this->heldBytes(),
        ];
    }

    private function now(): float
    {
        return $this->config->clock === null ? microtime(true) : (float) ($this->config->clock)();
    }

    /** Logs a problem at most once a minute (per pool when the store is shared). */
    private function warn(string $key, string $message): void
    {
        try {
            if ($this->store->add($this->prefix . 'warn:' . $key, 1, 60)) {
                error_log('[inspector] ' . $message);
            }
        } catch (\Throwable) {
            // logging must never fail a request
        }
    }

    private static function parseRetryAfter(?string $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }
        $time = strtotime($value);

        return $time === false ? null : max(0.0, (float) ($time - time()));
    }

    private static function errorCode(string $body): ?string
    {
        if ($body === '' || $body[0] !== '{') {
            return null;
        }
        $decoded = json_decode($body, true);
        $code = is_array($decoded) && is_array($decoded['error'] ?? null) ? ($decoded['error']['code'] ?? null) : null;

        return is_string($code) ? $code : null;
    }

    /** @return array{0: string, 1: int} [instance id, next batch number] of this process */
    private static function nextSeq(): array
    {
        $pid = getmypid();
        if (self::$instanceId === null || self::$instancePid !== $pid) {
            // A forked child must not continue the parent's batch numbers.
            self::$instanceId = self::uuid();
            self::$instancePid = (int) $pid;
            self::$seq = 0;
        }

        return [self::$instanceId, ++self::$seq];
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
