<?php

declare(strict_types=1);

namespace InspectorRest;

/** Error describing an HTTP status response (4xx/5xx). Recorded under the name `HttpError`, like in the Node SDK. */
final class HttpError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $statusText = '',
        ?string $message = null,
    ) {
        parent::__construct($message ?? trim(sprintf('HTTP %d %s', $status, $statusText)));
    }
}
