<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

use InspectorRest\BodySource;
use Psr\Http\Message\StreamInterface;

/**
 * @internal In-memory record of one request. The lifecycle events of an adapter are merged
 * into it and it is sent as one record with all of its attempts.
 */
final class Rec
{
    public const BASE_SIZE = 768;

    /** @var list<Attempt> ascending by attempt number */
    public array $attempts = [];

    public int $size = self::BASE_SIZE;

    /** Request start, epoch milliseconds. */
    public float $startedWall;

    /** Monotonic ms at the request start. */
    public float $t0;

    /** @var array<string, mixed> labels of the payloads, later ones win */
    public array $lab = [];

    public ?string $outcome = null;
    public ?float $durationMs = null;
    public mixed $settledError = null;
    public bool $settled = false;
    public ?float $tSettled = null;

    /** Request-level error (no attempt), e.g. a `domain` error. */
    public bool $hasErr = false;
    public ?string $errPhase = null;
    public mixed $err = null;

    public bool $inProgress = false;
    public bool $progressSent = false;
    public ?Rec $snapshotQueued = null;
    public bool $superseded = false;
    /** Size accounted by the queue when the record was enqueued. */
    public int $queuedSize = 0;

    /** @param array<string, mixed> $ctx labels of the `Labels::with` context at the request start */
    public function __construct(
        public readonly string $id,
        public string $method,
        public string $url,
        public readonly array $ctx,
    ) {
        $this->t0 = hrtime(true) / 1e6;
        $this->startedWall = round(microtime(true) * 1000, 3);
    }

    public function elapsedMs(): float
    {
        return hrtime(true) / 1e6 - $this->t0;
    }

    /** @param array<string, mixed> $labels */
    public function addLabels(array $labels): void
    {
        if ($labels !== []) {
            $this->lab = array_merge($this->lab, $labels);
        }
    }

    public function att(int $n): Attempt
    {
        for ($i = count($this->attempts) - 1; $i >= 0; $i--) {
            if ($this->attempts[$i]->n === $n) {
                return $this->attempts[$i];
            }
        }
        $created = new Attempt($n, hrtime(true) / 1e6);
        $at = count($this->attempts);
        while ($at > 0 && $this->attempts[$at - 1]->n > $n) {
            $at--;
        }
        array_splice($this->attempts, $at, 0, [$created]);

        return $created;
    }

    /** @param array<string, mixed> $p */
    public function onRequest(array $p, bool $keepBody): void
    {
        $this->addLabels(self::labels($p));
        $a = $this->att(self::attemptNo($p['attempt'] ?? 1));
        $a->hasReq = true;
        $a->reqHeaders = is_array($p['headers'] ?? null) ? $p['headers'] : [];
        if (isset($p['proxy_url']) && is_string($p['proxy_url'])) {
            $a->proxyUrl = $p['proxy_url'];
        }
        if ($keepBody) {
            $a->reqBody = self::body($p['body'] ?? null);
        }
    }

    /** @param array<string, mixed> $p */
    public function onResponse(array $p): void
    {
        $this->addLabels(self::labels($p));
        $a = $this->att(self::attemptNo($p['attempt'] ?? 1));
        $a->hasRes = true;
        $a->status = self::int($p['status'] ?? null);
        $a->resHeaders = is_array($p['headers'] ?? null) ? $p['headers'] : [];
        $a->resDurationMs = self::float($p['duration_ms'] ?? null);
    }

    /** @param array<string, mixed> $p */
    public function onBody(array $p, bool $keepBody): void
    {
        $this->addLabels(self::labels($p));
        $a = $this->att(self::attemptNo($p['attempt'] ?? 1));
        $a->hasBody = true;
        $bytes = self::int($p['bytes'] ?? null);
        if ($bytes !== null) {
            $a->bodyBytes = $bytes;
        }
        if (is_bool($p['parse_ok'] ?? null)) {
            $a->parseOk = $p['parse_ok'];
        }
        $a->readMs = self::float($p['read_ms'] ?? null);
        if ($keepBody) {
            $a->resBody = self::body($p['raw_body'] ?? null);
        }
    }

    /** @param array<string, mixed> $p */
    public function onRetry(array $p): void
    {
        $this->addLabels(self::labels($p));
        $a = $this->att(self::attemptNo($p['attempt'] ?? 1));
        $a->retry = [
            'policy' => $p['policy'] ?? null,
            'stage' => self::string($p['stage'] ?? null),
            'delay_ms' => self::float($p['delay_ms'] ?? null),
            'exhausted' => is_bool($p['exhausted'] ?? null) ? $p['exhausted'] : null,
        ];
    }

    /** @param array<string, mixed> $p */
    public function onError(array $p): void
    {
        $this->addLabels(self::labels($p));
        $phase = self::string($p['phase'] ?? null);
        if (!isset($p['attempt']) || $phase === 'domain') {
            $this->hasErr = true;
            $this->errPhase = $phase;
            $this->err = $p['error'] ?? null;

            return;
        }
        $a = $this->att(self::attemptNo($p['attempt']));
        $a->hasErr = true;
        $a->errPhase = $phase;
        $a->err = $p['error'] ?? null;
    }

    /** @param array<string, mixed> $p */
    public function onSettled(array $p): void
    {
        $this->addLabels(self::labels($p));
        $this->outcome = self::string($p['outcome'] ?? null) ?? 'ok';
        $this->durationMs = self::float($p['duration_ms'] ?? null);
        $this->tSettled = hrtime(true) / 1e6;
        $this->settled = true;
        if (($p['error'] ?? null) !== null) {
            $this->settledError = $p['error'];
        }
    }

    /** True when the final result is an error (settled `error` or a request-level error). */
    public function failed(): bool
    {
        return $this->outcome === 'error' || $this->hasErr;
    }

    /** Drops the body references (`on_error` rule for successful requests). */
    public function releaseBodies(): void
    {
        foreach ($this->attempts as $a) {
            $a->reqBody = null;
            $a->resBody = null;
        }
    }

    /** A frozen copy for an "in progress" report; later events do not touch it. */
    public function snapshot(): self
    {
        $copy = new self($this->id, $this->method, $this->url, $this->ctx);
        $copy->t0 = $this->t0;
        $copy->startedWall = $this->startedWall;
        $copy->lab = $this->lab;
        foreach ($this->attempts as $a) {
            $copy->attempts[] = clone $a;
        }
        if ($this->hasErr) {
            $copy->hasErr = true;
            $copy->errPhase = $this->errPhase;
            $copy->err = $this->err;
        }
        $copy->inProgress = true;

        return $copy;
    }

    /** Recomputes the approximate memory held by this record. */
    public function measure(): int
    {
        $size = self::BASE_SIZE + strlen($this->url);
        foreach ($this->attempts as $a) {
            $size += self::bodySize($a->reqBody) + self::bodySize($a->resBody);
            if ($a->hasErr) {
                $size += 256;
            }
        }
        if ($this->hasErr || $this->settledError !== null) {
            $size += 256;
        }

        return $this->size = $size;
    }

    private static function bodySize(mixed $body): int
    {
        return match (true) {
            is_string($body) => strlen($body),
            $body instanceof Captured => $body->approxSize(),
            $body === null => 0,
            default => 64,
        };
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private static function labels(array $p): array
    {
        return is_array($p['labels'] ?? null) ? $p['labels'] : [];
    }

    private static function attemptNo(mixed $value): int
    {
        return (is_int($value) || is_string($value) || (is_float($value) && is_finite($value))) && is_numeric($value) && (int) $value >= 1 ? (int) $value : 1;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && is_numeric($value) && is_finite((float) $value)) || (is_float($value) && is_finite($value)) ? (int) $value : null;
    }

    private static function float(mixed $value): ?float
    {
        return (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : ((is_int($value) || (is_float($value) && is_finite($value))) ? (string) $value : null);
    }

    /** Accepts a string, a `BodySource`, a PSR-7 stream or an array / object (encoded as JSON). */
    private static function body(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) || $value instanceof BodySource) {
            return $value;
        }
        if ($value instanceof StreamInterface) {
            return new BodySource($value);
        }
        if ($value instanceof \Stringable) {
            return (string) $value;
        }
        if (is_array($value) || is_object($value)) {
            $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return is_string($json) ? $json : null;
        }

        return is_int($value) || is_bool($value) || (is_float($value) && is_finite($value)) ? (string) $value : null;
    }
}
