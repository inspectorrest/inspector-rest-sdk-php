<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use InspectorRest\GuzzleMiddleware;
use InspectorRest\Inspector;
use InspectorRest\Labels;
use InspectorRest\RuntimeIdentity;

final class InspectorTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    /** @param array<int, Response|\Throwable> $responses */
    private function inspector(array $config = []): Inspector
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200), new Response(200)]));
        $stack->push(Middleware::history($history));
        $this->sent = &$history;

        return new Inspector($config + [
            'server_url' => 'http://inspector.test',
            'server_key' => 'k',
            'service' => 'svc',
            'batch_size' => 1000,
            'http_client' => new Client(['handler' => $stack]),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function flushedEvents(Inspector $inspector): array
    {
        $inspector->flush();
        $events = [];
        foreach ($this->sent as $entry) {
            $events = array_merge($events, json_decode((string) $entry['request']->getBody(), true)['events']);
        }

        return $events;
    }

    private function clientFor(Inspector $inspector, array $responses, array $mwOptions = []): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleMiddleware::create($inspector, $mwOptions));

        return new Client(['handler' => $stack]);
    }

    public function testSuccessfulRequestEmitsLifecycleEventsWithLabels(): void
    {
        $inspector = $this->inspector();
        $client = $this->clientFor($inspector, [new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}')], ['labels' => ['svc' => 'a']]);

        Labels::with(['op' => 'get'], fn () => $client->post('http://api.test/x?y=1', ['body' => '{"a":1}', 'inspector_labels' => ['call' => 'c']]));

        $events = $this->flushedEvents($inspector);
        $this->assertSame(['request', 'response', 'body', 'settled'], array_column($events, 'type'));
        $this->assertCount(1, array_unique(array_column($events, 'request_id')));
        $this->assertSame('POST', $events[0]['method']);
        $this->assertSame('http://api.test/x?y=1', $events[0]['url']);
        $this->assertSame('{"a":1}', $events[0]['body']);
        $this->assertSame(200, $events[1]['status']);
        $this->assertSame('{"ok":true}', $events[2]['body']);
        $this->assertSame('ok', $events[3]['outcome']);
        foreach ($events as $event) {
            $this->assertSame('a', $event['labels']['svc']);
            $this->assertSame('get', $event['labels']['op']);
            $this->assertSame('c', $event['labels']['call']);
            $this->assertArrayHasKey('server_host', $event['labels']);
        }
    }

    public function testHttpErrorEmitsResponseErrorAndSettled(): void
    {
        $inspector = $this->inspector();
        $client = $this->clientFor($inspector, [new Response(500, [], 'boom')]);

        try {
            $client->get('http://api.test/x');
            $this->fail('exception bekleniyordu');
        } catch (\Throwable) {
        }

        $events = $this->flushedEvents($inspector);
        $this->assertSame(['request', 'response', 'body', 'error', 'settled'], array_column($events, 'type'));
        $this->assertSame(500, $events[1]['status']);
        $this->assertSame('boom', $events[2]['body']);
        $this->assertSame('http', $events[3]['phase']);
        $this->assertSame('error', $events[4]['outcome']);
    }

    public function testNetworkErrorEmitsErrorAndSettled(): void
    {
        $inspector = $this->inspector();
        $client = $this->clientFor($inspector, [new \GuzzleHttp\Exception\ConnectException('down', new \GuzzleHttp\Psr7\Request('GET', 'http://api.test/x'))]);

        try {
            $client->get('http://api.test/x');
            $this->fail('exception bekleniyordu');
        } catch (\Throwable) {
        }

        $events = $this->flushedEvents($inspector);
        $this->assertSame(['request', 'error', 'settled'], array_column($events, 'type'));
        $this->assertSame('network', $events[1]['phase']);
    }

    public function testResponseBodyRemainsReadableForTheCaller(): void
    {
        $inspector = $this->inspector();
        $client = $this->clientFor($inspector, [new Response(200, [], 'payload')]);

        $this->assertSame('payload', (string) $client->get('http://api.test/x')->getBody());
    }

    public function testMaxBodyBytesTruncates(): void
    {
        $inspector = $this->inspector(['max_body_bytes' => 5]);
        $client = $this->clientFor($inspector, [new Response(200, [], str_repeat('x', 50))]);
        $client->get('http://api.test/x');

        $events = $this->flushedEvents($inspector);
        $this->assertSame('xxxxx', $events[2]['body']);
        $this->assertTrue($events[2]['body_truncated']);
    }

    public function testTransportPostsToIngestWithKey(): void
    {
        $inspector = $this->inspector();
        $this->clientFor($inspector, [new Response(200)])->get('http://api.test/x');
        $inspector->flush();

        $request = $this->sent[0]['request'];
        $this->assertSame('http://inspector.test/api/ingest', (string) $request->getUri());
        $this->assertSame('k', $request->getHeaderLine('x-inspector-key'));
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('svc', $body['service']);
        $this->assertSame(0, $body['dropped']);
    }

    public function testErrorDetailsHookAddsDetailsAndSwallowsFailures(): void
    {
        $inspector = $this->inspector(['error_details' => fn (\Throwable $e) => ['m' => $e->getMessage()]]);
        $inspector->onError(['request_id' => 'r1', 'phase' => 'domain', 'error' => new \RuntimeException('e')]);

        $events = $this->flushedEvents($inspector);
        $this->assertSame(['m' => 'e'], $events[0]['error']['details']);
    }

    public function testLabelsNormalizeAndNest(): void
    {
        $this->assertSame(['a' => '1', 'c' => 'true'], Labels::normalize(['a' => 1, 'b' => '', 'n' => null, 'c' => true]));

        Labels::with(['a' => 'outer', 'b' => 'outer'], function () {
            Labels::with(['a' => 'inner'], function () {
                $this->assertSame(['a' => 'inner', 'b' => 'outer'], Labels::current());
            });
            $this->assertSame(['a' => 'outer', 'b' => 'outer'], Labels::current());
        });
        $this->assertSame([], Labels::current());
    }

    public function testRuntimeIdentityResolvesPackageAndGitCommit(): void
    {
        $tmp = sys_get_temp_dir() . '/inspector-sdk-' . bin2hex(random_bytes(4));
        mkdir($tmp . '/.git/refs/heads', 0777, true);
        mkdir($tmp . '/src', 0777, true);
        $root = realpath($tmp);
        file_put_contents($root . '/composer.json', '{"name":"acme/app"}');
        file_put_contents($root . '/.git/HEAD', "ref: refs/heads/main\n");
        $sha = str_repeat('ab', 20);
        file_put_contents($root . '/.git/refs/heads/main', $sha . "\n");

        $this->assertSame($root, RuntimeIdentity::findPackageRoot($root . '/src'));
        $this->assertSame('acme/app', RuntimeIdentity::readPackageName($root));
        $this->assertSame($sha, RuntimeIdentity::readGitCommit($root));

        $caller = RuntimeIdentity::findCallerFile([
            ['file' => dirname(__DIR__, 2) . '/php/src/Inspector.php'],
            ['file' => $root . '/src/app.php'],
        ]);
        $this->assertSame($root . '/src/app.php', $caller);
    }

    public function testPermanent4xxDropsBatchAndReportsDropped(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(400), new Response(200)]));
        $stack->push(Middleware::history($history));
        $inspector = new Inspector([
            'server_url' => 'http://inspector.test',
            'server_key' => 'k',
            'batch_size' => 1000,
            'http_client' => new Client(['handler' => $stack]),
        ]);

        $logFile = tempnam(sys_get_temp_dir(), 'inspector-log');
        $previous = ini_set('error_log', $logFile);

        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->onSettled(['request_id' => 'b', 'outcome' => 'ok']);
        $inspector->flush();
        $inspector->onSettled(['request_id' => 'c', 'outcome' => 'ok']);
        $inspector->flush();

        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($logFile);

        $this->assertCount(2, $history);
        $second = json_decode((string) $history[1]['request']->getBody(), true);
        $this->assertSame(['c'], array_column($second['events'], 'request_id'));
        $this->assertSame(2, $second['dropped']);
    }

    public function testDefaultServerUrlIsUsedWhenOmitted(): void
    {
        foreach ([[], ['server_url' => ''], ['server_url' => null]] as $urlConfig) {
            $history = [];
            $stack = HandlerStack::create(new MockHandler([new Response(200)]));
            $stack->push(Middleware::history($history));
            $inspector = new Inspector($urlConfig + [
                'server_key' => 'irk_test',
                'batch_size' => 1000,
                'http_client' => new Client(['handler' => $stack]),
            ]);

            $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
            $inspector->flush();

            $this->assertCount(1, $history);
            $this->assertSame('https://api.inspector.rest/api/ingest', (string) $history[0]['request']->getUri());
            $this->assertSame('irk_test', $history[0]['request']->getHeaderLine('x-inspector-key'));
        }
    }

    public function testExplicitServerUrlOverridesDefault(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($history));
        $inspector = new Inspector([
            'server_url' => 'http://localhost:4000',
            'server_key' => 'irk_test',
            'http_client' => new Client(['handler' => $stack]),
        ]);

        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->flush();

        $this->assertSame('http://localhost:4000/api/ingest', (string) $history[0]['request']->getUri());
    }

    public function testMissingServerKeyDisablesSendingAndWarnsOnce(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'inspector-log');
        $previous = ini_set('error_log', $logFile);

        $history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200)]));
        $stack->push(Middleware::history($history));

        foreach ([[], ['server_key' => '']] as $keyConfig) {
            $inspector = new Inspector($keyConfig + [
                'batch_size' => 1,
                'http_client' => new Client(['handler' => $stack]),
            ]);
            $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
            $inspector->flush();
            $inspector->close();
        }

        $log = (string) file_get_contents($logFile);
        ini_set('error_log', $previous === false ? '' : $previous);
        unlink($logFile);

        $this->assertCount(0, $history);
        $this->assertSame(2, substr_count($log, 'server_key verilmedi'));
    }
}
