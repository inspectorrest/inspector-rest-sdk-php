<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

use InspectorRest\Sender;
use InspectorRest\SendResult;

/** A `Sender` that records every call and answers from a script (200 when the script is empty). */
final class FakeSender implements Sender
{
    /** @var list<array{url: string, headers: array<string, string>, body: string, connectTimeoutMs: int, timeoutMs: int}> */
    public array $calls = [];

    /** @var list<SendResult|callable|\Throwable> */
    private array $script = [];

    /** @param SendResult|callable|\Throwable ...$script */
    public function __construct(...$script)
    {
        $this->script = array_values($script);
    }

    /** @param SendResult|callable|\Throwable ...$responses */
    public function queue(...$responses): self
    {
        foreach ($responses as $response) {
            $this->script[] = $response;
        }

        return $this;
    }

    public function send(string $url, array $headers, string $body, int $connectTimeoutMs, int $timeoutMs): SendResult
    {
        $this->calls[] = compact('url', 'headers', 'body', 'connectTimeoutMs', 'timeoutMs');
        $next = array_shift($this->script) ?? new SendResult(200, '{"accepted":1,"rejected":[]}');

        if ($next instanceof \Throwable) {
            throw $next;
        }
        if (is_callable($next)) {
            return $next($url, $headers, $body);
        }

        return $next;
    }

    /** @return list<array{envelope: array<string, mixed>, json: string, parts: array<string, array{type: string, data: string}>, contentType: string, encoding: ?string}> */
    public function batches(): array
    {
        return array_map([Wire::class, 'decode'], $this->calls);
    }

    /** @return list<array<string, mixed>> all records of all batches, in send order */
    public function records(): array
    {
        $records = [];
        foreach ($this->batches() as $batch) {
            foreach ($batch['envelope']['records'] as $record) {
                $records[] = $record;
            }
        }

        return $records;
    }

    public static function ok(): SendResult
    {
        return new SendResult(200, '{"accepted":1,"rejected":[]}');
    }

    public static function quota(string $retryAfter = '60'): SendResult
    {
        return new SendResult(429, '{"error":{"code":"quota_exceeded","message":"limit"}}', $retryAfter);
    }

    public static function suspended(): SendResult
    {
        return new SendResult(403, '{"error":{"code":"organization_suspended","message":"suspended"}}');
    }

    public static function down(): SendResult
    {
        return SendResult::failure('Failed to connect');
    }
}
