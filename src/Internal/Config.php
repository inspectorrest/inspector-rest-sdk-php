<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

use InspectorRest\Sender;
use InspectorRest\Store;

/** @internal Resolved `Inspector` configuration. */
final class Config
{
    public const MIB = 1048576;

    public readonly string $serverKey;
    public readonly ?string $serverUrl;
    public readonly ?string $service;
    /** @var array<string, mixed> */
    public readonly array $labels;
    /** 'always' | 'on_error' | 'never' */
    public readonly string $captureBody;
    public readonly ?int $maxBodyBytes;
    public readonly bool $captureBinary;
    public readonly int $maxBinaryBytes;
    public readonly float $sampleRate;
    /** @var list<string> */
    public readonly array $includeHosts;
    /** @var list<string> */
    public readonly array $excludeHosts;
    /** @var list<string> */
    public readonly array $includePaths;
    /** @var list<string> */
    public readonly array $excludePaths;
    /** @var array<string, true> lower-case header names */
    public readonly array $redactHeaders;
    /** @var array<string, true> lower-case field names */
    public readonly array $redactFields;
    /** @var (callable(array<string, mixed>): mixed)|null */
    public readonly mixed $redactHook;
    /** @var (callable(mixed): mixed)|null */
    public readonly mixed $errorDetails;
    public readonly int $batchBytes;
    public readonly int $flushIntervalMs;
    public readonly int $maxQueueBytes;
    public readonly int $timeoutMs;
    public readonly int $connectTimeoutMs;
    public readonly int $closeTimeoutMs;
    public readonly int $inProgressAfterMs;
    /** 'auto' | 'zstd' | 'gzip' | 'none' */
    public readonly string $compression;
    public readonly int $failureThreshold;
    public readonly int $circuitOpenMs;
    public readonly bool $autoFlush;
    public readonly ?bool $longRunning;

    public readonly ?Sender $sender;
    public readonly ?Store $store;
    /** @var (callable(): void)|null */
    public readonly mixed $finishRequest;
    /** @var (callable(): float)|null */
    public readonly mixed $clock;

    /** @param array<string, mixed> $input */
    public function __construct(array $input)
    {
        $key = $input['server_key'] ?? '';
        $this->serverKey = is_string($key) ? $key : '';
        $url = $input['server_url'] ?? null;
        $this->serverUrl = is_string($url) && $url !== '' ? $url : null;
        $service = $input['service'] ?? null;
        $this->service = is_string($service) && $service !== '' ? $service : null;
        $labels = $input['labels'] ?? [];
        $this->labels = is_array($labels) ? $labels : [];

        $rule = $input['capture_body'] ?? 'always';
        $this->captureBody = $rule === 'on_error' || $rule === 'never' ? $rule : 'always';
        $max = $input['max_body_bytes'] ?? null;
        $this->maxBodyBytes = is_numeric($max) && $max >= 0 ? (int) $max : null;
        $this->captureBinary = ($input['capture_binary'] ?? false) === true;
        $this->maxBinaryBytes = self::positiveInt($input['max_binary_bytes'] ?? null, 10 * self::MIB);
        $sample = $input['sample_rate'] ?? null;
        $this->sampleRate = is_numeric($sample) ? min(1.0, max(0.0, (float) $sample)) : 1.0;

        $this->includeHosts = self::list($input['include_hosts'] ?? null);
        $this->excludeHosts = self::list($input['exclude_hosts'] ?? null);
        $this->includePaths = self::list($input['include_paths'] ?? null);
        $this->excludePaths = self::list($input['exclude_paths'] ?? null);
        $this->redactHeaders = array_fill_keys(array_map('strtolower', self::list($input['redact_headers'] ?? null)), true);
        $this->redactFields = array_fill_keys(array_map('strtolower', self::list($input['redact_fields'] ?? null)), true);
        $this->redactHook = is_callable($input['redact_hook'] ?? null) ? $input['redact_hook'] : null;
        $this->errorDetails = is_callable($input['error_details'] ?? null) ? $input['error_details'] : null;

        $this->batchBytes = self::positiveInt($input['batch_bytes'] ?? null, self::MIB);
        $this->flushIntervalMs = self::positiveInt($input['flush_interval_ms'] ?? null, 1000);
        $this->maxQueueBytes = self::positiveInt($input['max_queue_bytes'] ?? null, 16 * self::MIB);
        $this->timeoutMs = self::positiveInt($input['timeout_ms'] ?? null, 3000);
        $this->connectTimeoutMs = self::positiveInt($input['connect_timeout_ms'] ?? null, 200);
        $this->closeTimeoutMs = self::positiveInt($input['close_timeout_ms'] ?? null, 5000);
        $this->inProgressAfterMs = self::positiveInt($input['in_progress_after_ms'] ?? null, 2000);
        $compression = $input['compression'] ?? 'auto';
        $this->compression = in_array($compression, ['zstd', 'gzip', 'none'], true) ? $compression : 'auto';
        $this->failureThreshold = self::positiveInt($input['failure_threshold'] ?? null, 3);
        $this->circuitOpenMs = self::positiveInt($input['circuit_open_ms'] ?? null, 30000);
        $this->autoFlush = ($input['auto_flush'] ?? true) !== false;
        $this->longRunning = isset($input['long_running']) ? (bool) $input['long_running'] : null;

        $this->sender = ($input['sender'] ?? null) instanceof Sender ? $input['sender'] : null;
        $this->store = ($input['store'] ?? null) instanceof Store ? $input['store'] : null;
        $this->finishRequest = is_callable($input['finish_request'] ?? null) ? $input['finish_request'] : null;
        $this->clock = is_callable($input['clock'] ?? null) ? $input['clock'] : null;
    }

    private static function positiveInt(mixed $value, int $fallback): int
    {
        return is_numeric($value) && $value > 0 ? (int) $value : $fallback;
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn ($v): bool => is_string($v) && $v !== ''));
    }
}
