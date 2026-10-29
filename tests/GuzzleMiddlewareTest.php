<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InspectorRest\GuzzleMiddleware;
use InspectorRest\Inspector;
use InspectorRest\SendResult;
use InspectorRest\Tests\Support\SdkTestCase;

final class GuzzleMiddlewareTest extends SdkTestCase
{
    public function testASuccessfulRequestIsOneRecordWithOneAttempt(): void
    {
        $inspector = $this->inspector();
        $client = $this->client($inspector, [new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}')]);

        $client->post('http://api.test/x?y=1', ['body' => '{"a":1}', 'headers' => ['Content-Type' => 'application/json']]);
        $inspector->close();

        $records = $this->sender->records();
        $this->assertCount(1, $records);
        $record = $records[0];
        $this->assertSame('POST', $record['method']);
        $this->assertSame('http://api.test/x?y=1', $record['url']);
        $this->assertSame('ok', $record['outcome']);
        $this->assertFalse($record['in_progress']);
        $this->assertGreaterThan(0, $record['duration_ms']);
        $this->assertCount(1, $record['attempts']);
        $attempt = $record['attempts'][0];
        $this->assertSame(1, $attempt['attempt']);
        $this->assertSame('{"a":1}', $attempt['request']['body']['text']);
        $this->assertSame('application/json', $attempt['request']['headers']['content-type']);
        $this->assertSame(200, $attempt['response']['status']);
        $this->assertSame('{"ok":true}', $attempt['response']['body']['text']);
        $this->assertArrayNotHasKey('error', $attempt);
    }

    public function testHttpErrorStatusesAreReportedAsHttpErrorOnBothPaths(): void
    {
        foreach ([true, false] as $httpErrors) {
            $this->sender->calls = [];
            $inspector = $this->inspector();
            $client = $this->client($inspector, [new Response(500, [], 'boom')]);

            try {
                $client->get('http://api.test/x', ['http_errors' => $httpErrors]);
                $this->assertFalse($httpErrors, 'an exception was expected');
            } catch (\Throwable $e) {
                $this->assertTrue($httpErrors);
                $this->assertInstanceOf(\GuzzleHttp\Exception\ServerException::class, $e, 'the caller still gets Guzzle\'s exception');
            }
            $inspector->close();

            $record = $this->firstRecord();
            $this->assertSame('error', $record['outcome']);
            $error = $record['attempts'][0]['error'];
            $this->assertSame('http', $error['phase']);
            $this->assertSame('HttpError', $error['name']);
            $this->assertSame(500, $error['status']);
            $this->assertSame('boom', $record['attempts'][0]['response']['body']['text']);
        }
    }

    public function testNetworkErrorsHaveNoResponseAndKeepTheCauseChain(): void
    {
        $inspector = $this->inspector();
        $previous = new \RuntimeException('connection refused', 111);
        $client = $this->client($inspector, [new ConnectException('cURL error 7', new Request('GET', 'http://api.test/x'), $previous)]);

        try {
            $client->get('http://api.test/x');
            $this->fail('exception expected');
        } catch (ConnectException) {
        }
        $inspector->close();

        $attempt = $this->firstRecord()['attempts'][0];
        $this->assertArrayNotHasKey('response', $attempt);
        $this->assertSame('network', $attempt['error']['phase']);
        $this->assertSame(ConnectException::class, $attempt['error']['name']);
        $this->assertSame('connection refused', $attempt['error']['cause']['message']);
        $this->assertSame(111, $attempt['error']['cause']['code']);
    }

    public function testRedirectsAreSeparateRequestsWithPushAndOneLogicalRequestWithUnshift(): void
    {
        foreach (['push', 'unshift'] as $method) {
            $this->sender->calls = [];
            $inspector = $this->inspector();
            $stack = HandlerStack::create(new MockHandler([new Response(302, ['Location' => 'http://api.test/b']), new Response(200, [], 'done')]));
            $stack->{$method}(GuzzleMiddleware::create($inspector));
            (new Client(['handler' => $stack]))->get('http://api.test/a');
            $inspector->close();

            $urls = array_column($this->sender->records(), 'url');
            $this->assertSame($method === 'push' ? ['http://api.test/a', 'http://api.test/b'] : ['http://api.test/a'], $urls, $method);
        }
    }

    public function testEveryRequestHasItsOwnIdAndTheCallerGetsTheResponseUnchanged(): void
    {
        $inspector = $this->inspector();
        $client = $this->client($inspector, [new Response(200, ['X-A' => 'b'], 'one'), new Response(201, [], 'two')]);

        $first = $client->get('http://api.test/1');
        $second = $client->get('http://api.test/2');
        $inspector->close();

        $this->assertSame(['one', 'two'], [(string) $first->getBody(), (string) $second->getBody()]);
        $this->assertSame('b', $first->getHeaderLine('X-A'));
        $ids = array_column($this->sender->records(), 'request_id');
        $this->assertCount(2, array_unique($ids));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $ids[0]);
    }

    public function testRequestsAreUnaffectedWhenTheInspectorIsInactive(): void
    {
        foreach ([[], ['server_key' => 'not-an-ingest-key']] as $config) {
            $inspector = new Inspector($config + ['auto_flush' => false, 'store' => $this->store]);
            $client = $this->client($inspector, [new Response(200, [], 'fine')]);

            $this->assertSame('fine', (string) $client->get('http://api.test/x')->getBody());
            $inspector->close();
        }
        $this->assertCount(0, $this->sender->calls);
    }

    public function testNothingThrowsEvenWhenSendingFails(): void
    {
        foreach ([new \RuntimeException('sender exploded'), new \Error('fatal-ish'), SendResult::failure('x')] as $failure) {
            $sender = new \InspectorRest\Tests\Support\FakeSender($failure);
            $inspector = new Inspector($this->config(['sender' => $sender]));
            $client = $this->client($inspector, [new Response(200, [], 'fine')]);

            $this->assertSame('fine', (string) $client->get('http://api.test/x')->getBody());
            $inspector->close();
            $this->assertCount(1, $sender->calls);
        }
    }

    public function testGarbageEventsNeverThrow(): void
    {
        $inspector = $this->inspector();
        $weird = [null, 0, 'x', [], [[]], new \stdClass(), fn () => 1, NAN, str_repeat("\xff", 100)];
        foreach ($weird as $value) {
            $inspector->onRequest(['request_id' => $value, 'url' => $value, 'method' => $value, 'headers' => $value, 'body' => $value, 'labels' => $value]);
            $inspector->onRequest(['request_id' => 'g', 'url' => $value, 'method' => $value, 'headers' => $value, 'body' => $value, 'labels' => $value, 'attempt' => $value]);
            $inspector->onResponse(['request_id' => 'g', 'status' => $value, 'headers' => $value, 'duration_ms' => $value, 'attempt' => $value]);
            $inspector->onBody(['request_id' => 'g', 'raw_body' => $value, 'bytes' => $value, 'parse_ok' => $value, 'read_ms' => $value]);
            $inspector->onRetry(['request_id' => 'g', 'policy' => $value, 'delay_ms' => $value]);
            $inspector->onError(['request_id' => 'g', 'error' => $value, 'phase' => $value]);
            $inspector->onSettled(['request_id' => 'g', 'outcome' => $value, 'duration_ms' => $value, 'error' => $value]);
        }
        $inspector->flush();
        $inspector->close();
        $this->assertTrue(true);
    }

    public function testClientExceptionsKeepWorkingWithUnshiftedMiddleware(): void
    {
        $inspector = $this->inspector();
        $stack = HandlerStack::create(new MockHandler([new Response(404, [], 'nope')]));
        $stack->unshift(GuzzleMiddleware::create($inspector));

        try {
            (new Client(['handler' => $stack]))->get('http://api.test/missing');
            $this->fail('exception expected');
        } catch (ClientException $e) {
            $this->assertSame(404, $e->getResponse()->getStatusCode());
        }
        $inspector->close();
        $this->assertSame('HttpError', $this->firstRecord()['attempts'][0]['error']['name']);
    }
}
