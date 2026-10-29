<?php

declare(strict_types=1);

namespace InspectorRest;

/**
 * Sends one ingest request. The default implementation is `CurlSender`; a custom one can be
 * passed as the `sender` option (a PSR-18 client wrapper, a test double, ...).
 *
 * Implementations must not throw: a failed send is reported as `SendResult::failure(...)`.
 */
interface Sender
{
    /**
     * @param array<string, string> $headers request headers (name => value)
     * @param int $connectTimeoutMs upper bound for establishing the connection
     * @param int $timeoutMs upper bound for the whole request
     */
    public function send(string $url, array $headers, string $body, int $connectTimeoutMs, int $timeoutMs): SendResult;
}
