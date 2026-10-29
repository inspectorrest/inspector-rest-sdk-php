<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\Tests\Support\SdkTestCase;

final class RedactionTest extends SdkTestCase
{
    public function testNothingIsRedactedByDefault(): void
    {
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a', [
            'request_headers' => ['Authorization' => 'Bearer secret', 'content-type' => 'application/json'],
            'request_body' => '{"password":"hunter2"}',
            'url' => 'https://x.test/a?token=abc',
        ]);
        $inspector->close();

        $record = $this->firstRecord();
        $this->assertSame('Bearer secret', $record['attempts'][0]['request']['headers']['authorization']);
        $this->assertSame('{"password":"hunter2"}', $record['attempts'][0]['request']['body']['text']);
    }

    public function testHeadersAreRedactedCaseInsensitively(): void
    {
        $inspector = $this->inspector(['redact_headers' => ['Authorization', 'X-Api-Key']]);
        $this->lifecycle($inspector, 'a', [
            'request_headers' => ['AUTHORIZATION' => 'Bearer secret', 'x-api-key' => 'k', 'accept' => '*/*'],
            'response_headers' => ['Set-Cookie' => ['a=1'], 'X-API-KEY' => 'echoed'],
        ]);
        $inspector->close();

        $attempt = $this->firstRecord()['attempts'][0];
        $this->assertSame(['authorization' => '[redacted]', 'x-api-key' => '[redacted]', 'accept' => '*/*'], $attempt['request']['headers']);
        $this->assertSame('[redacted]', $attempt['response']['headers']['x-api-key']);
        $this->assertSame(['a=1'], $attempt['response']['headers']['set-cookie']);
    }

    public function testJsonFieldsAreRedactedAtAnyDepthAndStructureIsPreserved(): void
    {
        $inspector = $this->inspector(['redact_fields' => ['Password', 'token']]);
        $this->lifecycle($inspector, 'a', [
            'request_body' => '{"user":"u","Password":"p","nested":{"token":"t","keep":[{"password":"x"},1,{}]},"empty":{},"n":1.0}',
            'response_body' => '{"access_token":"visible","token":"hidden"}',
        ]);
        $inspector->close();

        $attempt = $this->firstRecord()['attempts'][0];
        $this->assertSame(
            '{"user":"u","Password":"[redacted]","nested":{"token":"[redacted]","keep":[{"password":"[redacted]"},1,{}]},"empty":{},"n":1.0}',
            $attempt['request']['body']['text'],
        );
        $this->assertSame('{"access_token":"visible","token":"[redacted]"}', $attempt['response']['body']['text']);
        $this->assertSame(strlen('{"user":"u","Password":"p","nested":{"token":"t","keep":[{"password":"x"},1,{}]},"empty":{},"n":1.0}'), $attempt['request']['body']['size'], 'size is the original size');
    }

    public function testFormBodiesAndQueryStringsAreRedacted(): void
    {
        $inspector = $this->inspector(['redact_fields' => ['password', 'api_key']]);
        $this->lifecycle($inspector, 'a', [
            'url' => 'https://x.test/a?api_key=abc&q=1&Password=z#frag',
            'request_headers' => ['content-type' => 'application/x-www-form-urlencoded'],
            'request_body' => 'user=u&password=p%40ss&x=1',
        ]);
        $inspector->close();

        $record = $this->firstRecord();
        $this->assertSame('https://x.test/a?api_key=[redacted]&q=1&Password=[redacted]#frag', $record['url']);
        $this->assertSame('user=u&password=[redacted]&x=1', $record['attempts'][0]['request']['body']['text']);
    }

    public function testBrokenJsonFallsBackToTextualRedaction(): void
    {
        $inspector = $this->inspector(['redact_fields' => ['password']]);
        $this->lifecycle($inspector, 'a', ['request_body' => '{"password": "p\\"q", "a": 1,']);
        $inspector->close();

        $this->assertSame('{"password": "[redacted]", "a": 1,', $this->firstRecord()['attempts'][0]['request']['body']['text']);
    }

    public function testRedactionHappensBeforeTruncation(): void
    {
        $inspector = $this->inspector(['redact_fields' => ['secret'], 'max_body_bytes' => 25]);
        $this->lifecycle($inspector, 'a', ['request_body' => '{"secret":"' . str_repeat('s', 500) . '","a":"b"}']);
        $inspector->close();

        $body = $this->firstRecord()['attempts'][0]['request']['body'];
        $this->assertSame('{"secret":"[redacted]","a', $body['text']);
        $this->assertTrue($body['truncated']);
    }

    public function testRedactHookCanMutateAndDropRecords(): void
    {
        $inspector = $this->inspector(['redact_hook' => function (array &$record): mixed {
            if (str_contains($record['url'], 'drop')) {
                return false;
            }
            $record['url'] = 'https://hidden.test/';
            $record['labels']['seen'] = 'hook';

            return null;
        }]);
        $this->lifecycle($inspector, 'keep', ['url' => 'https://x.test/a']);
        $this->lifecycle($inspector, 'drop', ['url' => 'https://x.test/drop']);
        $inspector->onSettled(['request_id' => 'none']); // unknown id: ignored
        $inspector->close();

        $records = $this->sender->records();
        $this->assertCount(1, $records);
        $this->assertSame('https://hidden.test/', $records[0]['url']);
        $this->assertSame('hook', $records[0]['labels']['seen']);
    }

    public function testAThrowingRedactHookDropsOnlyThatRecord(): void
    {
        $calls = 0;
        $inspector = $this->inspector(['redact_hook' => function (array &$record) use (&$calls): void {
            if (++$calls === 1) {
                throw new \RuntimeException('hook failed');
            }
        }]);
        $this->lifecycle($inspector, 'a');
        $this->lifecycle($inspector, 'b');
        $inspector->close();

        $this->assertSame(['b'], array_column($this->sender->records(), 'request_id'));
        $this->assertStringContainsString('redact_hook threw', $this->log());
    }
}
