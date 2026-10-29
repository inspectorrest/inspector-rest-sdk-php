<?php

declare(strict_types=1);

namespace InspectorRest;

/** Outcome of one ingest request. `status` is 0 when no HTTP response was received. */
final class SendResult
{
    public function __construct(
        public readonly int $status,
        public readonly string $body = '',
        public readonly ?string $retryAfter = null,
        public readonly ?string $error = null,
    ) {
    }

    public static function failure(string $error): self
    {
        return new self(0, '', null, $error);
    }
}
