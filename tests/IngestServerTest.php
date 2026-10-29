<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use GuzzleHttp\Psr7\Response;
use InspectorRest\CurlSender;
use InspectorRest\Inspector;
use InspectorRest\MemoryStore;
use InspectorRest\Tests\Support\FakeIngest;
use InspectorRest\Tests\Support\Schema;
use InspectorRest\Tests\Support\SdkTestCase;
use InspectorRest\Tests\Support\TimingSender;

/** The real curl transport against a real HTTP server, and against servers that are gone or stuck. */
final class IngestServerTest extends SdkTestCase
{
    private ?FakeIngest $ingest = null;

    protected function tearDown(): void
    {
        $this->ingest?->stop();
        $this->ingest = null;
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function realInspector(string $url, array $extra = []): Inspector
    {
        return new Inspector($extra + [
            'server_key' => 'irk_acme_secret',
            'server_url' => $url,
            'store' => new MemoryStore(),
            'auto_flush' => false,
            'long_running' => false,
        ]);
    }

    public function testDeliversCompressedBatchesToARealServer(): void
    {
        $this->ingest = FakeIngest::start();
        $inspector = $this->realInspector($this->ingest->url, ['service' => 'e2e']);
        $client = $this->client($inspector, [new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}')]);
        $client->post('https://api.test/items', ['body' => '{"a":1}']);
        $inspector->close();

        $requests = $this->ingest->requests();
        $this->assertCount(1, $requests);
        $this->assertSame('POST', $requests[0]['method']);
        $this->assertSame('/api/ingest', $requests[0]['path']);
        $this->assertSame('irk_acme_secret', $requests[0]['headers']['x-inspector-key']);
        $this->assertContains($requests[0]['headers']['content-encoding'], ['zstd', 'gzip']);
        $this->assertSame('application/json', $requests[0]['headers']['accept']);

        $batch = $this->ingest->batches()[0];
        $this->assertSame([], Schema::errors($batch['json'], true));
        $this->assertSame('e2e', $batch['envelope']['service']);
        $this->assertSame('https://api.test/items', $batch['envelope']['records'][0]['url']);
    }

    public function testMultipartBatchesTravelOverTheWire(): void
    {
        $this->ingest = FakeIngest::start();
        $inspector = $this->realInspector($this->ingest->url, ['capture_binary' => true, 'compression' => 'gzip']);
        $bytes = random_bytes(2048);
        $client = $this->client($inspector, [new Response(200, ['Content-Type' => 'image/png'], $bytes)]);
        $client->get('https://api.test/img');
        $inspector->close();

        $batch = $this->ingest->batches()[0];
        $this->assertSame('gzip', $batch['encoding']);
        $this->assertSame($bytes, $batch['parts']['b1']['data']);
        $this->assertSame([], Schema::errors($batch['json'], true));
    }

    public function testQuotaAnswerOverTheWirePausesCapturing(): void
    {
        $this->ingest = FakeIngest::start([['status' => 429, 'body' => '{"error":{"code":"quota_exceeded"}}', 'headers' => ['Retry-After' => '60']]]);
        $store = new MemoryStore();
        $first = $this->realInspector($this->ingest->url, ['store' => $store]);
        $this->lifecycle($first, 'a');
        $first->close();

        $second = $this->realInspector($this->ingest->url, ['store' => $store]);
        $this->lifecycle($second, 'b');
        $second->close();

        $this->assertCount(1, $this->ingest->requests());
    }

    public function testAnUnreachableServerCostsAtMostTheConnectTimeoutAndOnlyOnce(): void
    {
        $sender = new TimingSender();
        $store = new MemoryStore();
        // Nothing listens here: the connection is refused at once. A second case below uses an address that never answers.
        $url = 'http://127.0.0.1:' . FakeIngest::closedPort();

        $wallStart = microtime(true);
        for ($i = 0; $i < 3; $i++) {
            $inspector = $this->realInspector($url, ['sender' => $sender, 'store' => $store, 'failure_threshold' => 1]);
            $client = $this->client($inspector, [new Response(200, [], 'ok')]);
            $client->get('https://api.test/' . $i);
            $inspector->close();
        }
        $wall = microtime(true) - $wallStart;

        $this->assertCount(1, $sender->sends, 'after the first failure the circuit keeps further attempts away');
        $this->assertLessThan(0.2 + 0.3, $sender->sends[0]['seconds']);
        $this->assertLessThan(1.0, $wall);
    }

    public function testAServerThatNeverAnswersIsGivenUpOnAtTheConnectTimeout(): void
    {
        // TEST-NET-1 style black hole: SYN packets are dropped, or the network is unreachable at once.
        $sender = new TimingSender();
        $started = microtime(true);
        $result = $sender->send('http://10.255.255.1/api/ingest', [], '{}', 200, 3000);
        $elapsed = microtime(true) - $started;

        $this->assertSame(0, $result->status);
        $this->assertLessThan(0.2 + 0.4, $elapsed, 'bounded by the connect timeout, not by the 3 s total timeout');
    }

    public function testRequestsDoNotWaitForIngestEvenWhenItIsDown(): void
    {
        $sender = new TimingSender();
        $inspector = $this->realInspector('http://10.255.255.1', ['sender' => $sender]);
        $client = $this->client($inspector, array_fill(0, 200, new Response(200, [], 'ok')));

        $started = microtime(true);
        for ($i = 0; $i < 200; $i++) {
            $client->get('https://api.test/' . $i);
        }
        $requestPath = microtime(true) - $started;

        $this->assertCount(0, $sender->sends, 'nothing is sent while requests run');
        $this->assertLessThan(0.5, $requestPath, '200 requests with the inspector attached stay fast: ' . round($requestPath * 1000) . ' ms');

        $closeStarted = microtime(true);
        $inspector->close();
        $this->assertLessThan(0.2 + 0.4, microtime(true) - $closeStarted);
        $this->assertCount(1, $sender->sends);
    }

    public function testAServerThatAcceptsButNeverRepliesIsCutOffByTheTimeout(): void
    {
        $this->ingest = FakeIngest::start([['status' => 200, 'delay_ms' => 4000]]);
        $sender = new TimingSender();
        $inspector = $this->realInspector($this->ingest->url, ['sender' => $sender, 'timeout_ms' => 300]);
        $this->lifecycle($inspector, 'a');

        $started = microtime(true);
        $inspector->close();
        $elapsed = microtime(true) - $started;

        $this->assertLessThan(0.3 + 0.5, $elapsed);
        $this->assertSame(0, $sender->sends[0]['status']);
    }

    public function testCurlSenderReusesItsHandleAcrossSends(): void
    {
        $this->ingest = FakeIngest::start();
        $sender = new CurlSender();
        $first = $sender->send($this->ingest->url . '/api/ingest', ['content-type' => 'application/json'], '{}', 200, 2000);
        $second = $sender->send($this->ingest->url . '/api/ingest', ['content-type' => 'application/json'], '{}', 200, 2000);

        $this->assertSame([200, 200], [$first->status, $second->status]);
        $this->assertSame('{"accepted":1,"rejected":[]}', $second->body);
    }

    public function testRetryAfterHeaderIsReturned(): void
    {
        $this->ingest = FakeIngest::start([['status' => 503, 'headers' => ['Retry-After' => '17'], 'body' => '{"error":{"code":"disk_full"}}']]);
        $result = (new CurlSender())->send($this->ingest->url . '/api/ingest', [], '{}', 200, 2000);

        $this->assertSame(503, $result->status);
        $this->assertSame('17', $result->retryAfter);
    }
}
