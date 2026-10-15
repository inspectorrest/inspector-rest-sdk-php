<?php

declare(strict_types=1);

namespace InspectorRest;

/**
 * Bir inspector sunucusuna (bkz. @inspector-rest/api) event gönderen örnek. Node
 * tarafındaki `create_inspector` ile aynı config anahtarlarını ve event şemasını kullanır.
 *
 * Config: server_url (varsayılan `https://api.inspector.rest`), server_key (ortamın ingest
 * key'i; yoksa gönderim kapalıdır), service, labels, capture_body (true),
 * max_body_bytes, error_details (callable(Throwable): mixed), batch_size, max_queue,
 * timeout, failure_threshold, circuit_open_seconds.
 *
 * Label'lar key bazında birleşir; sonraki, önceki key'i ezer: runtime identity <
 * `labels` config'i < `Labels::with(...)` bağlamı < event'in `labels`'ı.
 */
final class Inspector
{
    private readonly Transport $transport;

    /** @var array<string, string> */
    private readonly array $runtimeIdentity;

    /** @var array<string, mixed> */
    private readonly array $baseLabels;

    private readonly bool $captureBody;

    private readonly ?int $maxBodyBytes;

    /** @var callable|null */
    private $errorDetails;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $this->runtimeIdentity = RuntimeIdentity::get(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        $this->baseLabels = $config['labels'] ?? [];
        $this->captureBody = (bool) ($config['capture_body'] ?? true);
        $this->maxBodyBytes = isset($config['max_body_bytes']) ? (int) $config['max_body_bytes'] : null;
        $this->errorDetails = $config['error_details'] ?? null;
        $this->transport = new Transport($config);
    }

    /** @param array<string, mixed> $p */
    public function onRequest(array $p): void
    {
        $this->emit('request', $p, [
            'attempt' => $p['attempt'] ?? 1,
            'method' => $p['method'] ?? null,
            'url' => $p['url'] ?? null,
            'headers' => (object) ($p['headers'] ?? []),
            'proxy_url' => $p['proxy_url'] ?? null,
        ] + $this->capturedBody($p['body'] ?? null));
    }

    /** @param array<string, mixed> $p */
    public function onResponse(array $p): void
    {
        $this->emit('response', $p, [
            'attempt' => $p['attempt'] ?? 1,
            'status' => $p['status'] ?? null,
            'headers' => (object) ($p['headers'] ?? []),
            'duration_ms' => $p['duration_ms'] ?? null,
        ]);
    }

    /** @param array<string, mixed> $p */
    public function onBody(array $p): void
    {
        $this->emit('body', $p, [
            'attempt' => $p['attempt'] ?? 1,
            'bytes' => $p['bytes'] ?? null,
            'parse_ok' => $p['parse_ok'] ?? null,
            'read_ms' => $p['read_ms'] ?? null,
        ] + $this->capturedBody($p['raw_body'] ?? null));
    }

    /** @param array<string, mixed> $p */
    public function onError(array $p): void
    {
        $this->emit('error', $p, [
            'attempt' => $p['attempt'] ?? 1,
            'phase' => $p['phase'] ?? null,
            'error' => $this->withDetails(ErrorSerializer::serialize($p['error'] ?? null), $p['error'] ?? null),
        ]);
    }

    /** @param array<string, mixed> $p */
    public function onSettled(array $p): void
    {
        $error = $p['error'] ?? null;

        $this->emit('settled', $p, [
            'method' => $p['method'] ?? null,
            'url' => $p['url'] ?? null,
            'attempts' => $p['attempts'] ?? 1,
            'outcome' => $p['outcome'] ?? 'ok',
            'duration_ms' => $p['duration_ms'] ?? null,
            'error' => $error !== null ? $this->withDetails(ErrorSerializer::serialize($error), $error) : null,
        ]);
    }

    public function flush(): void
    {
        $this->transport->flush();
    }

    public function close(): void
    {
        $this->transport->close();
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $extra
     */
    private function emit(string $type, array $payload, array $extra): void
    {
        $this->transport->push([
            'type' => $type,
            'ts' => (int) (microtime(true) * 1000),
            'request_id' => $payload['request_id'] ?? null,
            'labels' => (object) Labels::normalize(array_merge($this->runtimeIdentity, $this->baseLabels, Labels::current(), $payload['labels'] ?? [])),
        ] + array_filter($extra, static fn ($v) => $v !== null));
    }

    /** @return array<string, mixed> */
    private function capturedBody(mixed $value): array
    {
        if (!$this->captureBody || !is_string($value)) {
            return [];
        }

        if ($this->maxBodyBytes !== null && strlen($value) > $this->maxBodyBytes) {
            return ['body' => mb_strcut($value, 0, $this->maxBodyBytes, 'UTF-8'), 'body_truncated' => true];
        }

        return ['body' => $value];
    }

    /**
     * @param array<string, mixed>|null $serialized
     * @return array<string, mixed>|null
     */
    private function withDetails(?array $serialized, mixed $raw): ?array
    {
        if ($serialized === null || !is_callable($this->errorDetails)) {
            return $serialized;
        }

        try {
            $details = ($this->errorDetails)($raw);
        } catch (\Throwable $e) {
            error_log('[inspector] error_details hata fırlattı, atlanıyor: ' . $e->getMessage());

            return $serialized;
        }

        return $details === null ? $serialized : $serialized + ['details' => $details];
    }
}
