<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal One attempt of a request while it is being recorded. */
final class Attempt
{
    public bool $hasReq = false;
    /** @var array<string, mixed>|null */
    public ?array $reqHeaders = null;
    public ?string $proxyUrl = null;
    /** string | BodySource | Captured | null */
    public mixed $reqBody = null;

    public bool $hasRes = false;
    public ?int $status = null;
    /** @var array<string, mixed>|null */
    public ?array $resHeaders = null;
    public ?float $resDurationMs = null;

    public bool $hasBody = false;
    public ?int $bodyBytes = null;
    public ?bool $parseOk = null;
    public ?float $readMs = null;
    /** string | BodySource | Captured | null */
    public mixed $resBody = null;

    /** @var array<string, mixed>|null */
    public ?array $retry = null;

    public bool $hasErr = false;
    public ?string $errPhase = null;
    public mixed $err = null;

    public function __construct(
        public readonly int $n,
        /** Monotonic ms at the first event of the attempt. */
        public readonly float $t,
    ) {
    }
}
