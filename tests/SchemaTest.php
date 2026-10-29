<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use GuzzleHttp\Psr7\Response;
use InspectorRest\Labels;
use InspectorRest\SendResult;
use InspectorRest\Tests\Support\Schema;
use InspectorRest\Tests\Support\SdkTestCase;

/**
 * The wire schema is owned by the Node SDK (`schema/ingest.schema.json`); `tests/schema` is a
 * copy (see scripts/sync-schema.sh). Fixtures and everything this SDK sends are validated against it.
 */
final class SchemaTest extends SdkTestCase
{
    /** @return iterable<string, array{string}> */
    public static function validFixtures(): iterable
    {
        foreach (glob(Schema::path('fixtures/valid/*.json')) ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalidFixtures(): iterable
    {
        foreach (glob(Schema::path('fixtures/invalid/*.json')) ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    /** @dataProvider validFixtures */
    public function testAcceptsValidFixture(string $file): void
    {
        $this->assertSame([], Schema::errors((string) file_get_contents($file)));
        $this->assertSame([], Schema::errors((string) file_get_contents($file), true));
    }

    /** @dataProvider invalidFixtures */
    public function testRejectsInvalidFixture(string $file): void
    {
        $this->assertNotSame([], Schema::errors((string) file_get_contents($file)));
    }

    public function testSchemaCopyMatchesTheNodeSdkWhenItIsCheckedOutNextToThisRepo(): void
    {
        $node = dirname(__DIR__, 2) . '/inspector-rest-sdk-node/schema';
        if (!is_file($node . '/ingest.schema.json')) {
            $this->markTestSkipped('inspector-rest-sdk-node is not checked out next to this repository');
        }

        $this->assertFileEquals($node . '/ingest.schema.json', Schema::path('ingest.schema.json'), 'run scripts/sync-schema.sh');
        foreach (['valid', 'invalid'] as $dir) {
            $names = array_map('basename', glob($node . '/fixtures/' . $dir . '/*.json') ?: []);
            sort($names);
            $copies = array_map('basename', glob(Schema::path('fixtures/' . $dir . '/*.json')) ?: []);
            sort($copies);
            $this->assertSame($names, $copies, 'run scripts/sync-schema.sh');
            foreach ($names as $name) {
                $this->assertFileEquals($node . '/fixtures/' . $dir . '/' . $name, Schema::path('fixtures/' . $dir . '/' . $name));
            }
        }
    }

    /** Every batch shape the SDK can produce validates, also against the strict variant of the schema. */
    public function testWhatTheSdkSendsMatchesTheSchema(): void
    {
        $inspector = $this->inspector([
            'service' => 'svc', 'labels' => ['env' => 'test'], 'capture_binary' => true, 'max_body_bytes' => 2000,
            'redact_headers' => ['authorization'], 'redact_fields' => ['password'],
            'error_details' => fn (mixed $e): array => ['class' => is_object($e) ? $e::class : 'x'],
        ]);

        // a plain request with bodies
        $this->lifecycle($inspector, 'plain', [
            'labels' => ['op' => 'create'],
            'request_headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer x'],
            'request_body' => '{"password":"p","a":1}', 'response_body' => '{"ok":true}',
        ]);

        // failed request with a cause chain and a request-level domain error
        $inspector->onRequest(['request_id' => 'failed', 'method' => 'GET', 'url' => 'https://x.test/a', 'headers' => []]);
        $inspector->onError(['request_id' => 'failed', 'attempt' => 1, 'phase' => 'network', 'error' => new \RuntimeException('outer', 3, new \LogicException('inner', 0, new \InvalidArgumentException('root')))]);
        $inspector->onError(['request_id' => 'failed', 'phase' => 'domain', 'error' => new \DomainException('card declined')]);
        $inspector->onSettled(['request_id' => 'failed', 'outcome' => 'error', 'duration_ms' => 3.0]);

        // retries over several attempts, with retry info
        $inspector->onRequest(['request_id' => 'retry', 'method' => 'GET', 'url' => 'https://x.test/b', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'retry', 'attempt' => 1, 'status' => 503, 'headers' => ['retry-after' => '1']]);
        $inspector->onRetry(['request_id' => 'retry', 'attempt' => 1, 'policy' => ['name' => 'backoff'], 'stage' => 'http', 'delay_ms' => 1000, 'exhausted' => false]);
        $inspector->onRequest(['request_id' => 'retry', 'attempt' => 2, 'method' => 'GET', 'url' => 'https://x.test/b', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'retry', 'attempt' => 2, 'status' => 200, 'headers' => ['set-cookie' => ['a=1', 'b=2']]]);
        $inspector->onSettled(['request_id' => 'retry', 'outcome' => 'ok', 'duration_ms' => 1100.0]);

        // binary bodies as parts, an oversize one, an invalid UTF-8 one and a truncated text body
        $this->lifecycle($inspector, 'binary', ['response_headers' => ['content-type' => 'image/png'], 'response_body' => "\x89PNG\r\n\x1a\n" . str_repeat("\0", 64)]);
        $this->lifecycle($inspector, 'invalid', ['response_headers' => [], 'response_body' => "\xff\xfe\xfd"]);
        $this->lifecycle($inspector, 'long', ['response_body' => str_repeat('é', 5000)]);

        // still running at the final flush
        $inspector->onRequest(['request_id' => 'running', 'method' => 'GET', 'url' => 'https://x.test/slow', 'headers' => []]);

        $inspector->close();
        $this->assertNotEmpty($this->sender->calls);

        foreach ($this->sender->calls as $i => $call) {
            $batch = $this->sender->batches()[$i];
            $this->assertSame([], Schema::errors($batch['json']), 'batch ' . $i);
            $this->assertSame([], Schema::errors($batch['json'], true), 'strict batch ' . $i);
        }

        $records = array_column($this->sender->records(), null, 'request_id');
        $this->assertSame(['plain', 'failed', 'retry', 'binary', 'invalid', 'long', 'running'], array_keys($records));
        $this->assertTrue($records['running']['in_progress']);
        $this->assertNull($records['running']['outcome']);
        $this->assertSame('part', $records['binary']['attempts'][0]['response']['body']['encoding']);
    }

    public function testQuotaProbeIsAValidEmptyBatch(): void
    {
        $this->sender->queue(self::quotaResponse(), $this->sender::ok());
        $inspector = $this->inspector(['service' => 'svc']);
        $this->lifecycle($inspector, 'a');
        $inspector->flush();
        $this->assertSame(1, count($this->sender->calls));

        $this->now += 61;
        $other = $this->inspector();
        $other->onRequest(['request_id' => 'b', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]); // claims the probe
        $other->close();

        $batches = $this->sender->batches();
        $this->assertCount(2, $batches);
        $this->assertSame([], $batches[1]['envelope']['records']);
        $this->assertSame([], Schema::errors($batches[1]['json'], true));
    }

    public function testGuzzleRequestsMatchTheSchema(): void
    {
        $inspector = $this->inspector(['capture_binary' => true]);
        $client = $this->client($inspector, [
            new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
            new Response(500, ['Content-Type' => 'text/plain'], 'boom'),
            new Response(200, ['Content-Type' => 'image/png'], "\x89PNG\0\0"),
        ], ['labels' => ['svc' => 'a']]);

        Labels::with(['tenant' => 'acme'], function () use ($client): void {
            $client->post('https://api.test/items', ['body' => '{"a":1}', 'headers' => ['Content-Type' => 'application/json']]);
            $client->get('https://api.test/x', ['http_errors' => false]);
            $client->get('https://api.test/img');
        });
        $inspector->close();

        foreach ($this->sender->batches() as $batch) {
            $this->assertSame([], Schema::errors($batch['json'], true));
        }
        $this->assertCount(3, $this->sender->records());
    }

    private static function quotaResponse(): SendResult
    {
        return new SendResult(429, '{"error":{"code":"quota_exceeded","message":"limit"}}', '60');
    }
}
