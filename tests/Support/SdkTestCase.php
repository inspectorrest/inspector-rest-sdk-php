<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use InspectorRest\GuzzleMiddleware;
use InspectorRest\Inspector;
use InspectorRest\MemoryStore;
use PHPUnit\Framework\TestCase;

abstract class SdkTestCase extends TestCase
{
    protected FakeSender $sender;
    protected MemoryStore $store;
    /** Fake clock (seconds). */
    protected float $now = 1790000000.0;
    private string $errorLog = '';
    private string|false $previousErrorLog = '';

    protected function setUp(): void
    {
        $this->sender = new FakeSender();
        $this->store = new MemoryStore(fn (): float => $this->now);
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'inspector-log');
        $this->previousErrorLog = ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->errorLog);
    }

    /** What the SDK logged with `error_log` so far. */
    protected function log(): string
    {
        return (string) file_get_contents($this->errorLog);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function config(array $extra = []): array
    {
        return $extra + [
            'server_key' => 'irk_acme_secret',
            'sender' => $this->sender,
            'store' => $this->store,
            'clock' => fn (): float => $this->now,
            'auto_flush' => false,
            'long_running' => false,
            'compression' => 'gzip',
        ];
    }

    /** @param array<string, mixed> $extra */
    protected function inspector(array $extra = []): Inspector
    {
        return new Inspector($this->config($extra));
    }

    /**
     * Runs one successful request through the lifecycle events.
     *
     * @param array<string, mixed> $options status, labels, request_body, response_body, request_headers, response_headers, fail, attempts
     */
    protected function lifecycle(Inspector $inspector, string $id, array $options = []): void
    {
        $labels = $options['labels'] ?? [];
        $inspector->onRequest([
            'request_id' => $id, 'labels' => $labels, 'attempt' => 1, 'method' => $options['method'] ?? 'POST', 'url' => $options['url'] ?? 'https://api.example.com/v1/items?limit=10',
            'headers' => $options['request_headers'] ?? ['Content-Type' => 'application/json'], 'body' => $options['request_body'] ?? null,
        ]);
        $inspector->onResponse([
            'request_id' => $id, 'attempt' => 1, 'status' => $options['status'] ?? 200,
            'headers' => $options['response_headers'] ?? ['content-type' => 'application/json'], 'duration_ms' => 12.5,
        ]);
        $inspector->onBody([
            'request_id' => $id, 'attempt' => 1, 'bytes' => is_string($options['response_body'] ?? null) ? strlen($options['response_body']) : null,
            'parse_ok' => true, 'read_ms' => 0.5, 'raw_body' => $options['response_body'] ?? null,
        ]);
        if (($options['fail'] ?? false) === true) {
            $inspector->onError(['request_id' => $id, 'attempt' => 1, 'phase' => 'http', 'error' => new \RuntimeException('boom')]);
        }
        $inspector->onSettled([
            'request_id' => $id, 'method' => 'POST', 'url' => 'https://api.example.com/v1/items?limit=10', 'attempts' => 1,
            'outcome' => ($options['fail'] ?? false) === true ? 'error' : 'ok', 'duration_ms' => 30.0,
        ]);
    }

    /**
     * @param list<mixed> $responses
     * @param array<string, mixed> $middlewareOptions
     */
    protected function client(Inspector $inspector, array $responses, array $middlewareOptions = []): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleMiddleware::create($inspector, $middlewareOptions));

        return new Client(['handler' => $stack]);
    }

    /** @return array<string, mixed> the first record posted */
    protected function firstRecord(): array
    {
        $records = $this->sender->records();
        $this->assertNotEmpty($records, 'nothing was sent');

        return $records[0];
    }
}
