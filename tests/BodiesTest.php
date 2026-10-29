<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use GuzzleHttp\Psr7\Response;
use InspectorRest\BodySource;
use InspectorRest\Tests\Support\SdkTestCase;
use InspectorRest\Tests\Support\SpyStream;

final class BodiesTest extends SdkTestCase
{
    public function testTextBodiesAreCapturedCompletelyByDefault(): void
    {
        $body = str_repeat('0123456789', 50000); // 500 KB
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a', ['request_body' => $body, 'response_body' => $body]);
        $inspector->close();

        $record = $this->firstRecord();
        $this->assertSame($body, $record['attempts'][0]['request']['body']['text']);
        $this->assertSame(500000, $record['attempts'][0]['response']['body']['size']);
        $this->assertArrayNotHasKey('truncated', $record['attempts'][0]['response']['body']);
    }

    public function testMaxBodyBytesCutsOnACharacterBoundaryAndKeepsTheOriginalSize(): void
    {
        $inspector = $this->inspector(['max_body_bytes' => 5]);
        $this->lifecycle($inspector, 'a', ['response_body' => 'aaaé€bbb']); // a a a é(2) €(3) b b b
        $inspector->close();

        $body = $this->firstRecord()['attempts'][0]['response']['body'];
        $this->assertSame('aaaé', $body['text']); // the 5th byte would split the euro sign
        $this->assertTrue($body['truncated']);
        $this->assertSame(strlen('aaaé€bbb'), $body['size']);
    }

    public function testStreamsAreReadUpToTheLimitOnly(): void
    {
        $stream = new SpyStream(str_repeat('x', 100000));
        $inspector = $this->inspector(['max_body_bytes' => 100]);
        $inspector->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onBody(['request_id' => 'a', 'raw_body' => new BodySource($stream), 'bytes' => 100000]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertLessThanOrEqual(101, $stream->bytesRead);
        $body = $this->firstRecord()['attempts'][0]['response']['body'];
        $this->assertSame(str_repeat('x', 100), $body['text']);
        $this->assertSame(100000, $body['size']);
        $this->assertTrue($body['truncated']);
        $this->assertSame(0, $stream->tell(), 'the stream position is restored');
    }

    public function testNothingIsReadWhenBodyCaptureIsNever(): void
    {
        $request = new SpyStream('{"a":1}');
        $response = new SpyStream('{"b":2}');
        $inspector = $this->inspector(['capture_body' => 'never']);
        $inspector->onRequest(['request_id' => 'a', 'method' => 'POST', 'url' => 'https://x.test', 'headers' => [], 'body' => new BodySource($request)]);
        $inspector->onBody(['request_id' => 'a', 'raw_body' => new BodySource($response), 'bytes' => 7]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertSame(0, $request->reads);
        $this->assertSame(0, $response->reads);
        $record = $this->firstRecord();
        $this->assertNull($record['attempts'][0]['request']['body']);
        $this->assertSame(['encoding' => 'none', 'size' => 7, 'content_type' => null], $record['attempts'][0]['response']['body']);
    }

    public function testOnErrorReadsBodiesOnlyForFailedRequests(): void
    {
        $inspector = $this->inspector(['capture_body' => 'on_error']);
        $okRequest = new SpyStream('ok-request');
        $okResponse = new SpyStream('ok-response');
        $badRequest = new SpyStream('bad-request');
        $badResponse = new SpyStream('bad-response');

        foreach ([['ok', $okRequest, $okResponse, 'ok'], ['bad', $badRequest, $badResponse, 'error']] as [$id, $request, $response, $outcome]) {
            $inspector->onRequest(['request_id' => $id, 'method' => 'POST', 'url' => 'https://x.test', 'headers' => [], 'body' => new BodySource($request)]);
            $inspector->onBody(['request_id' => $id, 'raw_body' => new BodySource($response)]);
            $inspector->onSettled(['request_id' => $id, 'outcome' => $outcome]);
        }
        $inspector->close();

        $this->assertSame(0, $okRequest->reads + $okResponse->reads);
        $this->assertGreaterThan(0, $badRequest->reads + $badResponse->reads);
        $records = array_column($this->sender->records(), null, 'request_id');
        $this->assertNull($records['ok']['attempts'][0]['request']['body']);
        $this->assertSame('bad-request', $records['bad']['attempts'][0]['request']['body']['text']);
        $this->assertSame('bad-response', $records['bad']['attempts'][0]['response']['body']['text']);
    }

    public function testStreamsThatCannotBeRewoundAreNotReadAndMarkedAsStream(): void
    {
        $stream = new SpyStream('streaming', seekable: false);
        $inspector = $this->inspector();
        $inspector->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onBody(['request_id' => 'a', 'raw_body' => new BodySource($stream)]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertSame(0, $stream->reads);
        $body = $this->firstRecord()['attempts'][0]['response']['body'];
        $this->assertSame('none', $body['encoding']);
        $this->assertSame('stream', $body['omitted']);
    }

    public function testBinaryBodiesAreMetadataOnlyUnlessCaptureBinaryIsOn(): void
    {
        $stream = new SpyStream("\x89PNG" . str_repeat("\0", 1000));
        $inspector = $this->inspector();
        $inspector->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'a', 'status' => 200, 'headers' => ['Content-Type' => 'image/png']]);
        $inspector->onBody(['request_id' => 'a', 'raw_body' => new BodySource($stream)]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertSame(0, $stream->reads, 'binary content is not read when it is not going to be sent');
        $body = $this->firstRecord()['attempts'][0]['response']['body'];
        $this->assertSame(['encoding' => 'none', 'size' => 1004, 'content_type' => 'image/png', 'binary' => true, 'omitted' => 'binary'], $body);
        $this->assertSame([], $this->sender->batches()[0]['parts']);
        $this->assertSame(0, $this->sender->batches()[0]['envelope']['dropped']['binary_bodies'], 'capture_binary off is not a drop');
    }

    public function testBinaryBodiesTravelAsMultipartPartsWhenEnabled(): void
    {
        $bytes = "\x89PNG\r\n\x1a\n" . random_bytes(256);
        $inspector = $this->inspector(['capture_binary' => true]);
        $this->lifecycle($inspector, 'a', ['response_headers' => ['content-type' => 'image/png'], 'response_body' => $bytes]);
        $this->lifecycle($inspector, 'b', ['request_body' => "\xff\xfe\x00\x01", 'request_headers' => []]);
        $inspector->close();

        $batch = $this->sender->batches()[0];
        $this->assertStringStartsWith('multipart/form-data; boundary=', $batch['contentType']);
        $this->assertSame(['b1', 'b2'], array_keys($batch['parts']));
        $this->assertSame($bytes, $batch['parts']['b1']['data']);
        $this->assertSame('image/png', $batch['parts']['b1']['type']);
        $this->assertSame("\xff\xfe\x00\x01", $batch['parts']['b2']['data'], 'invalid UTF-8 without a content type is binary');
        $this->assertSame('application/octet-stream', $batch['parts']['b2']['type']);

        $body = $batch['envelope']['records'][0]['attempts'][0]['response']['body'];
        $this->assertSame(['encoding' => 'part', 'size' => strlen($bytes), 'content_type' => 'image/png', 'binary' => true, 'part' => 'b1'], $body);
    }

    public function testBinaryBodiesAboveTheLimitAreNotUploadedAndAreCounted(): void
    {
        $stream = new SpyStream('', true, null, 5000); // 5000 bytes of "x" with an image content type
        $inspector = $this->inspector(['capture_binary' => true, 'max_binary_bytes' => 1000]);
        $inspector->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'a', 'status' => 200, 'headers' => ['content-type' => 'image/jpeg']]);
        $inspector->onBody(['request_id' => 'a', 'raw_body' => new BodySource($stream)]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertSame(0, $stream->reads);
        $batch = $this->sender->batches()[0];
        $this->assertSame('too_large', $batch['envelope']['records'][0]['attempts'][0]['response']['body']['omitted']);
        $this->assertSame(1, $batch['envelope']['dropped']['binary_bodies']);
        $this->assertSame([], $batch['parts']);
    }

    public function testStringsAndArraysAreAcceptedAsBodies(): void
    {
        $inspector = $this->inspector();
        $inspector->onRequest(['request_id' => 'a', 'method' => 'POST', 'url' => 'https://x.test', 'headers' => [], 'body' => ['a' => 1, 'é' => 'ü']]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertSame('{"a":1,"é":"ü"}', $this->firstRecord()['attempts'][0]['request']['body']['text']);
    }

    public function testGuzzleMiddlewareLeavesStreamsUntouchedForTheCaller(): void
    {
        $inspector = $this->inspector();
        $client = $this->client($inspector, [new Response(200, [], 'payload')]);

        $response = $client->post('https://api.test/x', ['body' => 'request-body']);
        $this->assertSame('payload', (string) $response->getBody());

        $inspector->close();
        $attempt = $this->firstRecord()['attempts'][0];
        $this->assertSame('request-body', $attempt['request']['body']['text']);
        $this->assertSame('payload', $attempt['response']['body']['text']);
    }
}
