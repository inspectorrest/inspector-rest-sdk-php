<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\Tests\Support\FakeIngest;
use InspectorRest\Tests\Support\FakeSender;
use InspectorRest\Tests\Support\SdkTestCase;

/** Sending happens after the response has been handed to the client (`fastcgi_finish_request()`). */
final class FinishRequestTest extends SdkTestCase
{
    public function testTheResponseIsFinishedBeforeAnythingIsSent(): void
    {
        $events = [];
        $sender = new FakeSender(function () use (&$events): \InspectorRest\SendResult {
            $events[] = 'send';

            return FakeSender::ok();
        });
        $inspector = $this->inspector([
            'sender' => $sender,
            'finish_request' => function () use (&$events): void {
                $events[] = 'finish';
            },
        ]);

        $this->lifecycle($inspector, 'a');
        $events[] = 'request handled';
        $inspector->onShutdown(); // what register_shutdown_function runs

        $this->assertSame(['request handled', 'finish', 'send'], $events);
    }

    public function testFinishIsCalledOnceEvenWithSeveralBatches(): void
    {
        $finishes = 0;
        $inspector = $this->inspector(['batch_bytes' => 1500, 'finish_request' => function () use (&$finishes): void {
            $finishes++;
        }]);
        for ($i = 0; $i < 6; $i++) {
            $this->lifecycle($inspector, 'r' . $i, ['response_body' => str_repeat('x', 1000)]);
        }
        $inspector->onShutdown();
        $inspector->onShutdown();

        $this->assertSame(1, $finishes);
        $this->assertGreaterThan(1, count($this->sender->calls));
    }

    public function testTheResponseIsNotTouchedWhenThereIsNothingToSend(): void
    {
        $finishes = 0;
        $inspector = $this->inspector(['finish_request' => function () use (&$finishes): void {
            $finishes++;
        }]);
        $inspector->onShutdown();

        $this->assertSame(0, $finishes);
        $this->assertCount(0, $this->sender->calls);
    }

    public function testAFailingFinishStillSendsTheBatch(): void
    {
        $inspector = $this->inspector(['finish_request' => static function (): void {
            throw new \RuntimeException('no fastcgi');
        }]);
        $this->lifecycle($inspector, 'a');
        $inspector->onShutdown();

        $this->assertCount(1, $this->sender->calls);
    }

    public function testRegisteredShutdownFlushRunsInASeparateProcessAfterFinish(): void
    {
        $ingest = FakeIngest::start();
        try {
            $lines = $this->runChild($ingest->url, 'request');
            $times = [];
            foreach ($lines as $line) {
                [$event, $time] = explode(' ', $line);
                $times[$event] = (float) $time;
            }

            $this->assertSame(['RESPONSE_SENT', 'FINISH'], array_map(static fn (string $l): string => explode(' ', $l)[0], $lines), 'finish comes after the response was produced');
            $requests = $ingest->requests();
            $this->assertCount(1, $requests);
            $this->assertGreaterThan($times['FINISH'], $requests[0]['received_at'], 'ingest received the batch after fastcgi_finish_request()');
            $this->assertSame('/api/ingest', $requests[0]['path']);
        } finally {
            $ingest->stop();
        }
    }

    public function testAnIdleRequestNeverFinishesEarlyOrSends(): void
    {
        $ingest = FakeIngest::start();
        try {
            $lines = $this->runChild($ingest->url, 'idle');

            $this->assertCount(1, $lines);
            $this->assertStringStartsWith('RESPONSE_SENT', $lines[0]);
            $this->assertCount(0, $ingest->requests());
        } finally {
            $ingest->stop();
        }
    }

    public function testADeadIngestDoesNotDelayTheFinishedResponse(): void
    {
        $url = 'http://127.0.0.1:' . FakeIngest::closedPort();
        $started = microtime(true);
        $lines = $this->runChild($url, 'request');
        $total = microtime(true) - $started;

        $this->assertCount(2, $lines);
        $finish = (float) explode(' ', $lines[1])[1];
        $sent = (float) explode(' ', $lines[0])[1];
        $this->assertLessThan(0.05, $finish - $sent, 'finish follows the response immediately');
        $this->assertLessThan(1.5, $total);
    }

    /** @return list<string> */
    private function runChild(string $url, string $scenario): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=1', __DIR__ . '/Support/fpm_child.php', $url, $scenario],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $this->assertSame(0, $code, $err);
        // (Some local PHP builds print extension loading problems of their own on stderr.)
        $this->assertSame('', trim((string) preg_replace('/^.*Failed loading.*$/m', '', $err)));

        return array_values(array_filter(explode("\n", $out)));
    }
}
