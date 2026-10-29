<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

use InspectorRest\CurlSender;
use InspectorRest\Sender;
use InspectorRest\SendResult;

/** Wraps a real sender and records when each send started and how long it took. */
final class TimingSender implements Sender
{
    /** @var list<array{started: float, seconds: float, status: int, error: ?string}> */
    public array $sends = [];

    public function __construct(private readonly Sender $inner = new CurlSender())
    {
    }

    public function send(string $url, array $headers, string $body, int $connectTimeoutMs, int $timeoutMs): SendResult
    {
        $started = microtime(true);
        $result = $this->inner->send($url, $headers, $body, $connectTimeoutMs, $timeoutMs);
        $this->sends[] = ['started' => $started, 'seconds' => microtime(true) - $started, 'status' => $result->status, 'error' => $result->error];

        return $result;
    }
}
