<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\Inspector;
use InspectorRest\Tests\Support\SdkTestCase;

final class WireFormatTest extends SdkTestCase
{
    public function testTheOriginIsDerivedFromTheKeyAndTheKeyTravelsInAHeader(): void
    {
        $inspector = $this->inspector(['server_key' => 'irk_acme-corp_s3cr3t_with_underscores']);
        $this->lifecycle($inspector, 'a');
        $inspector->close();

        $call = $this->sender->calls[0];
        $this->assertSame('https://acme-corp.api.inspector.rest/api/ingest', $call['url']);
        $this->assertSame('irk_acme-corp_s3cr3t_with_underscores', $call['headers']['x-inspector-key']);
        $this->assertSame('application/json', $call['headers']['content-type']);
        $this->assertSame('application/json', $call['headers']['accept']);
        $this->assertStringStartsWith('inspector-rest-sdk-php/', $call['headers']['user-agent']);
    }

    public function testServerUrlOverridesTheOriginForLocalDevelopment(): void
    {
        foreach (['http://localhost:3200', 'http://localhost:3200/some/path?x=1'] as $url) {
            $this->sender->calls = [];
            $inspector = $this->inspector(['server_key' => 'any-key', 'server_url' => $url]);
            $this->lifecycle($inspector, 'a');
            $inspector->close();

            $this->assertSame('http://localhost:3200/api/ingest', $this->sender->calls[0]['url']);
            $this->assertSame('any-key', $this->sender->calls[0]['headers']['x-inspector-key']);
        }
    }

    public function testWithoutAUsableKeyNothingIsSentAndItIsReportedOnce(): void
    {
        foreach ([['server_key' => ''], ['server_key' => null], ['server_key' => 'plain-key'], ['server_key' => 'irk_Bad_Slug_x'], ['server_key' => 'irk_ok_x', 'server_url' => 'ftp://nope']] as $config) {
            $inspector = $this->inspector($config);
            $this->lifecycle($inspector, 'a');
            $inspector->flush();
            $inspector->close();
        }

        $this->assertCount(0, $this->sender->calls);
        $log = $this->log();
        $this->assertSame(1, substr_count($log, 'server_key not provided'), 'warned once per minute');
        $this->assertStringContainsString('is not an ingest key', $log);
        $this->assertStringContainsString('server_url is not a http(s) URL', $log);
    }

    public function testEnvelopeFields(): void
    {
        $this->now = 1790000005.0;
        $inspector = $this->inspector(['service' => 'billing']);
        $this->lifecycle($inspector, 'a');
        $inspector->close();

        $envelope = $this->sender->batches()[0]['envelope'];
        $this->assertSame(1, $envelope['v']);
        $this->assertSame('inspector-rest-sdk-php', $envelope['sdk']['name']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $envelope['sdk']['version']);
        $this->assertSame('php/' . PHP_VERSION, $envelope['sdk']['runtime']);
        $this->assertSame(1790000005000, $envelope['sent_at']);
        $this->assertSame('billing', $envelope['service']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $envelope['instance_id']);
        $this->assertSame($envelope['instance_id'] . ':' . $envelope['seq'], $envelope['batch_id']);
        $this->assertSame(['records' => 0, 'text_bodies' => 0, 'binary_bodies' => 0], $envelope['dropped']);
    }

    public function testServiceIsNullWhenNotConfigured(): void
    {
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a');
        $inspector->close();

        $this->assertNull($this->sender->batches()[0]['envelope']['service']);
    }

    public function testBatchSequenceAndInstanceIdAreProcessWide(): void
    {
        $seqs = [];
        $instances = [];
        foreach ([1, 2, 3] as $i) {
            $inspector = $this->inspector();
            $this->lifecycle($inspector, 'r' . $i);
            $inspector->close();
        }
        foreach ($this->sender->batches() as $batch) {
            $seqs[] = $batch['envelope']['seq'];
            $instances[$batch['envelope']['instance_id']] = true;
        }

        $this->assertCount(1, $instances, 'one instance id per process');
        $this->assertSame([$seqs[0], $seqs[0] + 1, $seqs[0] + 2], $seqs);
    }

    public function testRecordsAreSplitIntoBatchesOfAboutBatchBytes(): void
    {
        $inspector = $this->inspector(['batch_bytes' => 4000]);
        for ($i = 0; $i < 20; $i++) {
            $this->lifecycle($inspector, 'r' . $i, ['response_body' => str_repeat('x', 1500)]);
        }
        $inspector->close();

        $batches = $this->sender->batches();
        $this->assertGreaterThan(3, count($batches));
        $this->assertCount(20, array_unique(array_column($this->sender->records(), 'request_id')));
        foreach ($batches as $batch) {
            $this->assertLessThanOrEqual(3, count($batch['envelope']['records']));
        }
        $this->assertSame(range($batches[0]['envelope']['seq'], $batches[0]['envelope']['seq'] + count($batches) - 1), array_column(array_column($batches, 'envelope'), 'seq'));
    }

    public function testNothingIsSentWhenThereIsNothingToSend(): void
    {
        $inspector = $this->inspector();
        $inspector->flush();
        $inspector->close();

        $this->assertCount(0, $this->sender->calls);
    }

    public function testCompression(): void
    {
        foreach (['gzip' => 'gzip', 'none' => null] as $setting => $expected) {
            $this->sender->calls = [];
            $inspector = $this->inspector(['compression' => $setting]);
            $this->lifecycle($inspector, 'a');
            $inspector->close();

            $batch = $this->sender->batches()[0];
            $this->assertSame($expected, $batch['encoding']);
            $this->assertSame($expected === null, str_starts_with($this->sender->calls[0]['body'], '{'));
            $this->assertSame('a', $batch['envelope']['records'][0]['request_id']);
        }
    }

    public function testZstdIsUsedWhenTheExtensionExists(): void
    {
        if (!function_exists('zstd_compress')) {
            $this->markTestSkipped('ext-zstd is not installed');
        }

        foreach (['auto', 'zstd'] as $setting) {
            $this->sender->calls = [];
            $inspector = $this->inspector(['compression' => $setting]);
            $this->lifecycle($inspector, 'a');
            $inspector->close();

            $this->assertSame('zstd', $this->sender->batches()[0]['encoding']);
        }
    }

    public function testMultipartKeepsPartNamesUniqueAcrossBatches(): void
    {
        $inspector = $this->inspector(['capture_binary' => true, 'batch_bytes' => 300]);
        for ($i = 0; $i < 3; $i++) {
            $this->lifecycle($inspector, 'r' . $i, ['response_headers' => ['content-type' => 'image/png'], 'response_body' => random_bytes(400)]);
        }
        $inspector->close();

        $names = [];
        foreach ($this->sender->batches() as $batch) {
            $this->assertStringStartsWith('multipart/form-data', $batch['contentType']);
            foreach ($batch['envelope']['records'] as $record) {
                $name = $record['attempts'][0]['response']['body']['part'];
                $this->assertArrayHasKey($name, $batch['parts'], 'the descriptor names a part of the same batch');
                $names[] = $name;
            }
        }
        $this->assertCount(3, array_unique($names));
    }

    public function testStartedAtIsEpochMillisecondsWithAFraction(): void
    {
        $before = microtime(true) * 1000;
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a');
        $after = microtime(true) * 1000;
        $inspector->close();

        $startedAt = $this->firstRecord()['started_at'];
        $this->assertGreaterThanOrEqual($before, $startedAt);
        $this->assertLessThanOrEqual($after, $startedAt);
    }

    public function testAttemptsAreAscendingEvenWhenEventsArriveOutOfOrder(): void
    {
        $inspector = $this->inspector();
        $inspector->onRequest(['request_id' => 'a', 'attempt' => 2, 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'a', 'attempt' => 1, 'status' => 503, 'headers' => []]);
        $inspector->onRequest(['request_id' => 'a', 'attempt' => 1, 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'a', 'attempt' => 2, 'status' => 200, 'headers' => []]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->close();

        $attempts = $this->firstRecord()['attempts'];
        $this->assertSame([1, 2], array_column($attempts, 'attempt'));
        $this->assertSame([503, 200], array_column(array_column($attempts, 'response'), 'status'));
    }

    public function testRequestLevelDomainErrorsSurviveALateArrival(): void
    {
        $inspector = $this->inspector();
        $inspector->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $inspector->onResponse(['request_id' => 'a', 'status' => 200, 'headers' => []]);
        $inspector->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $inspector->onError(['request_id' => 'a', 'phase' => 'domain', 'error' => new \DomainException('declined')]);
        $inspector->close();

        $record = $this->firstRecord();
        $this->assertSame('error', $record['outcome']);
        $this->assertSame('domain', $record['error']['phase']);
        $this->assertSame('declined', $record['error']['message']);
        $this->assertArrayNotHasKey('error', $record['attempts'][0]);
    }

    public function testEventsOfUnknownRequestsAreIgnored(): void
    {
        $inspector = $this->inspector();
        $inspector->onResponse(['request_id' => 'ghost', 'status' => 200]);
        $inspector->onSettled(['request_id' => 'ghost', 'outcome' => 'ok']);
        $inspector->close();

        $this->assertCount(0, $this->sender->calls);
    }

    public function testEventsAfterCloseAreIgnored(): void
    {
        $inspector = $this->inspector();
        $inspector->close();
        $this->lifecycle($inspector, 'late');
        $inspector->close();
        $inspector->flush();

        $this->assertCount(0, $this->sender->calls);
        $this->assertInstanceOf(Inspector::class, $inspector);
    }

    public function testSamplingAndFilters(): void
    {
        $none = $this->inspector(['sample_rate' => 0]);
        $this->lifecycle($none, 'sampled-out');
        $none->close();
        $this->assertCount(0, $this->sender->calls);

        $filtered = $this->inspector([
            'include_hosts' => ['*.example.com', 'api.other.test'],
            'exclude_hosts' => ['internal.example.com'],
            'exclude_paths' => ['/health*', '/v1/secret'],
        ]);
        foreach ([
            'https://api.example.com/v1/items?x=1' => true,
            'https://API.example.com:8443/v1/items' => true,
            'https://api.other.test/' => true,
            'https://internal.example.com/v1/items' => false,
            'https://unrelated.test/v1/items' => false,
            'https://api.example.com/healthz?probe=1' => false,
            'https://api.example.com/v1/secret' => false,
        ] as $url => $recorded) {
            $this->lifecycle($filtered, md5($url), ['url' => $url]);
        }
        $filtered->close();

        $this->assertSame(
            ['https://api.example.com/v1/items?x=1', 'https://API.example.com:8443/v1/items', 'https://api.other.test/'],
            array_column($this->sender->records(), 'url'),
        );
    }
}
