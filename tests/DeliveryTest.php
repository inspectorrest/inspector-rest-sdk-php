<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\SendResult;
use InspectorRest\Tests\Support\FakeSender;
use InspectorRest\Tests\Support\SdkTestCase;

/** How the SDK reacts to what ingest answers (status codes, `Retry-After`, quota and suspension) and to ingest being gone. */
final class DeliveryTest extends SdkTestCase
{
    // ---- when things are sent ----------------------------------------------------------

    public function testRequestBoundProcessesSendNothingWhileTheRequestRuns(): void
    {
        $inspector = $this->inspector(['auto_flush' => true, 'batch_bytes' => 100, 'flush_interval_ms' => 1]);
        for ($i = 0; $i < 5; $i++) {
            $this->now += 5;
            $this->lifecycle($inspector, 'r' . $i, ['response_body' => str_repeat('x', 2000)]);
        }
        $this->assertCount(0, $this->sender->calls, 'time and size do not trigger a send in a request-bound process');

        $inspector->close();
        $this->assertSame(5, count($this->sender->records()));
    }

    public function testLongRunningProcessesSendByTime(): void
    {
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => true, 'flush_interval_ms' => 1000]);
        $this->lifecycle($inspector, 'r1');
        $this->assertCount(0, $this->sender->calls);

        $this->now += 1.5;
        $this->lifecycle($inspector, 'r2');
        $this->assertCount(1, $this->sender->calls);
        $this->assertSame(['r1', 'r2'], array_column($this->sender->records(), 'request_id'));

        $this->lifecycle($inspector, 'r3');
        $this->assertCount(1, $this->sender->calls, 'the next flush is due a second later');
        $inspector->close();
        $this->assertCount(2, $this->sender->calls);
    }

    public function testLongRunningProcessesSendBySize(): void
    {
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => true, 'batch_bytes' => 5000]);
        $this->lifecycle($inspector, 'r1', ['response_body' => str_repeat('x', 6000)]);
        $this->assertCount(1, $this->sender->calls);
        $inspector->close();
    }

    public function testWithAutoFlushOffOnlyFlushAndCloseSend(): void
    {
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => false, 'batch_bytes' => 100]);
        $this->now += 100;
        $this->lifecycle($inspector, 'r1', ['response_body' => str_repeat('x', 6000)]);
        $this->assertCount(0, $this->sender->calls);

        $inspector->flush();
        $this->assertCount(1, $this->sender->calls);
        $inspector->close();
    }

    public function testTickSendsWhenDue(): void
    {
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => true]);
        $this->lifecycle($inspector, 'r1');
        $inspector->tick();
        $this->assertCount(0, $this->sender->calls);

        $this->now += 2;
        $inspector->tick();
        $this->assertCount(1, $this->sender->calls);
        $inspector->close();
    }

    // ---- requests that are still running ---------------------------------------------------

    public function testRunningRequestsAreReportedInProgressAndTheFinishedRecordReplacesThem(): void
    {
        $inspector = $this->inspector(['in_progress_after_ms' => 1]);
        $inspector->onRequest(['request_id' => 'slow', 'method' => 'GET', 'url' => 'https://x.test/slow', 'headers' => ['accept' => '*/*']]);
        usleep(5000);
        $inspector->flush();

        $records = $this->sender->records();
        $this->assertCount(1, $records);
        $this->assertTrue($records[0]['in_progress']);
        $this->assertNull($records[0]['outcome']);
        $this->assertNull($records[0]['duration_ms']);

        $inspector->onSettled(['request_id' => 'slow', 'outcome' => 'ok', 'duration_ms' => 20.0]);
        $inspector->close();
        $records = $this->sender->records();
        $this->assertCount(2, $records);
        $this->assertFalse($records[1]['in_progress']);
        $this->assertSame('slow', $records[1]['request_id']);
    }

    public function testAQueuedInProgressRecordIsSupersededByTheFinishedOne(): void
    {
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => true, 'in_progress_after_ms' => 1]);
        $inspector->onRequest(['request_id' => 'slow', 'method' => 'GET', 'url' => 'https://x.test/slow', 'headers' => []]);
        usleep(5000);
        $inspector->tick(); // queues the in-progress snapshot, nothing is due yet
        $this->assertSame(1, $inspector->stats()['queued_records']);

        $inspector->onSettled(['request_id' => 'slow', 'outcome' => 'ok']);
        $inspector->close();

        $records = $this->sender->records();
        $this->assertCount(1, $records);
        $this->assertFalse($records[0]['in_progress']);
    }

    public function testRequestsStillRunningAtCloseAreReportedInProgress(): void
    {
        $inspector = $this->inspector();
        $inspector->onRequest(['request_id' => 'hung', 'method' => 'GET', 'url' => 'https://x.test/hung', 'headers' => []]);
        $inspector->close();

        $record = $this->firstRecord();
        $this->assertTrue($record['in_progress']);
        $this->assertSame('hung', $record['request_id']);
    }

    // ---- ingest answers ---------------------------------------------------------------------

    public function testQuotaExceededStopsCapturingEverywhereAndOneProcessProbesWithAnEmptyBatch(): void
    {
        $this->sender->queue(FakeSender::quota('120'));
        $first = $this->inspector();
        $this->lifecycle($first, 'r1');
        $first->close();
        $this->assertCount(1, $this->sender->calls);
        $this->assertStringContainsString('monthly request limit reached', $this->log());

        // Another worker of the pool (same shared state) records nothing and sends nothing.
        $other = $this->inspector();
        $this->lifecycle($other, 'r2');
        $this->assertSame(0, $other->stats()['captured']);
        $other->close();
        $this->assertCount(1, $this->sender->calls);

        // Before Retry-After is over: still paused, no probe.
        $this->now += 100;
        $early = $this->inspector();
        $this->lifecycle($early, 'r3');
        $early->close();
        $this->assertCount(1, $this->sender->calls);

        // After it: exactly one worker probes, with an empty batch.
        $this->now += 30;
        $a = $this->inspector();
        $b = $this->inspector();
        $this->lifecycle($a, 'r4');
        $this->lifecycle($b, 'r5');
        $a->close();
        $b->close();
        $this->assertCount(2, $this->sender->calls);
        $this->assertSame([], $this->sender->batches()[1]['envelope']['records']);

        // The probe was answered 200: everybody records again.
        $resumed = $this->inspector();
        $this->lifecycle($resumed, 'r6');
        $resumed->close();
        $this->assertCount(3, $this->sender->calls);
        $this->assertSame(['r6'], array_column($this->sender->batches()[2]['envelope']['records'], 'request_id'));
    }

    public function testAProbeThatIsStillRefusedExtendsThePause(): void
    {
        $this->sender->queue(FakeSender::quota('60'), FakeSender::quota('30'));
        $first = $this->inspector();
        $this->lifecycle($first, 'r1');
        $first->close();

        $this->now += 61;
        $probe = $this->inspector();
        $this->lifecycle($probe, 'r2');
        $probe->close();
        $this->assertCount(2, $this->sender->calls);

        $this->now += 10;
        $paused = $this->inspector();
        $this->lifecycle($paused, 'r3');
        $this->assertSame(0, $paused->stats()['captured']);
        $paused->close();
        $this->assertCount(2, $this->sender->calls, 'paused again for the new Retry-After');

        $this->now += 25;
        $next = $this->inspector();
        $this->lifecycle($next, 'r4');
        $next->close();
        $this->assertCount(3, $this->sender->calls, 'probed again once the second pause is over');
        $this->assertSame([], $this->sender->batches()[2]['envelope']['records']);
    }

    public function testQuotaPauseDropsWhatWasQueued(): void
    {
        $this->sender->queue(FakeSender::quota());
        $inspector = $this->inspector(['batch_bytes' => 2000]);
        for ($i = 0; $i < 6; $i++) {
            $this->lifecycle($inspector, 'r' . $i, ['response_body' => str_repeat('x', 1500)]);
        }
        $inspector->close();

        $this->assertCount(1, $this->sender->calls, 'the remaining batches are not sent after the pause started');
    }

    public function testASuspendedOrganizationPausesLikeTheQuota(): void
    {
        $this->sender->queue(FakeSender::suspended());
        $first = $this->inspector();
        $this->lifecycle($first, 'r1');
        $first->close();
        $this->assertStringContainsString('organization is suspended', $this->log());

        $second = $this->inspector();
        $this->lifecycle($second, 'r2');
        $this->assertSame(0, $second->stats()['captured']);
        $second->close();

        $this->now += 61;
        $probing = $this->inspector();
        $this->lifecycle($probing, 'r3');
        $probing->close();
        $this->assertCount(2, $this->sender->calls);
        $this->assertSame([], $this->sender->batches()[1]['envelope']['records']);
    }

    public function testAForbiddenAnswerWithAnotherCodeDropsTheBatchAndCarriesOn(): void
    {
        $this->sender->queue(new SendResult(403, '{"error":{"code":"forbidden"}}'));
        $first = $this->inspector();
        $this->lifecycle($first, 'r1');
        $first->close();

        $second = $this->inspector();
        $this->lifecycle($second, 'r2');
        $second->close();

        $this->assertCount(2, $this->sender->calls);
        $this->assertSame(1, $this->sender->batches()[1]['envelope']['dropped']['records']);
    }

    public function testAnInvalidKeyDisablesTheSdkForTheWholePool(): void
    {
        $this->sender->queue(new SendResult(401, '{"error":{"code":"invalid_key"}}'));
        $first = $this->inspector();
        $this->lifecycle($first, 'r1');
        $first->close();
        $this->assertSame(1, substr_count($this->log(), 'ingest key was rejected (401)'));

        $second = $this->inspector();
        $this->lifecycle($second, 'r2');
        $this->assertSame(0, $second->stats()['captured']);
        $second->close();
        $this->assertCount(1, $this->sender->calls);
        $this->assertSame(1, substr_count($this->log(), 'ingest key was rejected (401)'), 'warned once');
    }

    public function testTooLargeBatchesAreSplitAndResent(): void
    {
        $this->sender->queue(new SendResult(413, '{"error":{"code":"payload_too_large"}}'));
        $inspector = $this->inspector();
        for ($i = 0; $i < 5; $i++) {
            $this->lifecycle($inspector, 'r' . $i);
        }
        $inspector->close();

        $batches = $this->sender->batches();
        $this->assertCount(3, $batches);
        $this->assertCount(5, $batches[0]['envelope']['records']);
        $this->assertSame(['r0', 'r1', 'r2'], array_column($batches[1]['envelope']['records'], 'request_id'));
        $this->assertSame(['r3', 'r4'], array_column($batches[2]['envelope']['records'], 'request_id'));
        $ids = array_column(array_column($batches, 'envelope'), 'batch_id');
        $this->assertCount(3, array_unique($ids), 'halves get new batch ids');
    }

    public function testASingleRecordThatIsTooLargeIsDroppedAndCounted(): void
    {
        $this->sender->queue(new SendResult(413, ''));
        $first = $this->inspector();
        $this->lifecycle($first, 'huge');
        $first->close();
        $this->assertCount(1, $this->sender->calls);

        $second = $this->inspector();
        $this->lifecycle($second, 'next');
        $second->close();
        $this->assertSame(1, $this->sender->batches()[1]['envelope']['dropped']['records']);
    }

    public function testZstdFallsBackToGzipOn415(): void
    {
        if (!function_exists('zstd_compress')) {
            $this->markTestSkipped('ext-zstd is not installed');
        }

        $this->sender->queue(new SendResult(415, ''));
        $inspector = $this->inspector(['compression' => 'auto']);
        $this->lifecycle($inspector, 'r1');
        $inspector->close();

        $batches = $this->sender->batches();
        $this->assertSame(['zstd', 'gzip'], array_column($batches, 'encoding'));
        $this->assertSame($batches[0]['envelope']['batch_id'], $batches[1]['envelope']['batch_id']);
    }

    public function testRejectedRecordsAreCountedNotRetried(): void
    {
        $this->sender->queue(new SendResult(200, '{"accepted":1,"rejected":[{"index":1,"reason":"invalid record"}]}'));
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a');
        $this->lifecycle($inspector, 'b');
        $inspector->close();

        $this->assertCount(1, $this->sender->calls);
        $this->assertStringContainsString('1 record(s) rejected by the server (first: invalid record)', $this->log());
    }

    public function testOtherClientErrorsDropTheBatchAndAreReported(): void
    {
        $this->sender->queue(new SendResult(400, 'bad request'));
        $first = $this->inspector();
        $this->lifecycle($first, 'a');
        $this->lifecycle($first, 'b');
        $first->close();
        $this->assertStringContainsString('batch of 2 records dropped (HTTP 400)', $this->log());

        $second = $this->inspector();
        $this->lifecycle($second, 'c');
        $second->close();
        $this->assertSame(2, $this->sender->batches()[1]['envelope']['dropped']['records']);
    }

    // ---- ingest unreachable ------------------------------------------------------------------

    public function testRecordsOfAFailedSendAreCountedAsDroppedInTheNextBatch(): void
    {
        $this->sender->queue(FakeSender::down());
        $first = $this->inspector();
        $this->lifecycle($first, 'a');
        $this->lifecycle($first, 'b');
        $first->close();

        $second = $this->inspector();
        $this->lifecycle($second, 'c');
        $second->close();
        $this->assertSame(2, $this->sender->batches()[1]['envelope']['dropped']['records']);

        $third = $this->inspector();
        $this->lifecycle($third, 'd');
        $third->close();
        $this->assertSame(0, $this->sender->batches()[2]['envelope']['dropped']['records'], 'counts travel once');
    }

    public function testACloseWithIngestDownMakesExactlyOneAttempt(): void
    {
        $this->sender->queue(FakeSender::down(), FakeSender::down(), FakeSender::down());
        $inspector = $this->inspector(['batch_bytes' => 1500]);
        for ($i = 0; $i < 10; $i++) {
            $this->lifecycle($inspector, 'r' . $i, ['response_body' => str_repeat('x', 1000)]);
        }
        $inspector->close();

        $this->assertCount(1, $this->sender->calls, 'the remaining batches are dropped, not tried');
    }

    public function testTheCircuitOpensAfterRepeatedFailuresAndStopsCapturingEverywhere(): void
    {
        $this->sender->queue(FakeSender::down(), new SendResult(503, ''));
        foreach (['a', 'b'] as $id) {
            $inspector = $this->inspector(['failure_threshold' => 2]);
            $this->lifecycle($inspector, $id);
            $inspector->close();
        }
        $this->assertCount(2, $this->sender->calls);
        $this->assertStringContainsString('ingest unreachable', $this->log());

        // Open: new requests are not even recorded; they are counted as dropped.
        $blocked = $this->inspector(['failure_threshold' => 2]);
        $this->lifecycle($blocked, 'c');
        $this->lifecycle($blocked, 'd');
        $this->assertSame(0, $blocked->stats()['captured']);
        $blocked->close();
        $this->assertCount(2, $this->sender->calls, 'nothing is sent while the circuit is open');

        // Half-open after circuit_open_ms: one request goes out and carries the counts.
        $this->now += 31;
        $retry = $this->inspector(['failure_threshold' => 2]);
        $this->lifecycle($retry, 'e');
        $retry->close();
        $this->assertCount(3, $this->sender->calls);
        $this->assertSame(['e'], array_column($this->sender->batches()[2]['envelope']['records'], 'request_id'));
        $this->assertSame(4, $this->sender->batches()[2]['envelope']['dropped']['records'], 'a, b (failed sends) and c, d (skipped)');
    }

    public function testAHalfOpenCircuitOpensAgainAfterASingleFailure(): void
    {
        $this->sender->queue(FakeSender::down(), FakeSender::down(), FakeSender::down());
        foreach (['a', 'b'] as $id) {
            $inspector = $this->inspector(['failure_threshold' => 2]);
            $this->lifecycle($inspector, $id);
            $inspector->close();
        }
        $this->now += 31;
        $trial = $this->inspector(['failure_threshold' => 2]);
        $this->lifecycle($trial, 'c');
        $trial->close();
        $this->assertCount(3, $this->sender->calls);

        $after = $this->inspector(['failure_threshold' => 2]);
        $this->lifecycle($after, 'd');
        $this->assertSame(0, $after->stats()['captured']);
        $after->close();
        $this->assertCount(3, $this->sender->calls);
    }

    public function testRecordsQueuedBeforeTheCircuitOpenedAreDroppedNotSent(): void
    {
        $waiting = $this->inspector(['failure_threshold' => 1]);
        $this->lifecycle($waiting, 'queued');

        $this->sender->queue(FakeSender::down());
        $other = $this->inspector(['failure_threshold' => 1]);
        $this->lifecycle($other, 'other');
        $other->close(); // opens the circuit

        $waiting->close();
        $this->assertCount(1, $this->sender->calls);
    }

    public function testRetryAfterOf503OpensTheCircuitForThatLong(): void
    {
        $this->sender->queue(new SendResult(503, '{"error":{"code":"disk_full"}}', '90'));
        $first = $this->inspector();
        $this->lifecycle($first, 'a');
        $first->close();

        $this->now += 60;
        $second = $this->inspector();
        $this->lifecycle($second, 'b');
        $this->assertSame(0, $second->stats()['captured']);
        $second->close();

        $this->now += 40;
        $third = $this->inspector();
        $this->lifecycle($third, 'c');
        $third->close();
        $this->assertCount(2, $this->sender->calls);
    }

    public function testAThrowingSenderCountsAsAFailure(): void
    {
        $this->sender->queue(new \RuntimeException('boom'));
        $inspector = $this->inspector();
        $this->lifecycle($inspector, 'a');
        $inspector->close();

        $this->assertCount(1, $this->sender->calls);
        $this->assertSame(1, $inspector->stats()['send_failures']);
    }

    public function testLongRunningProcessesKeepTheBatchAndRetryWithBackoff(): void
    {
        $this->sender->queue(new SendResult(503, ''));
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => true, 'flush_interval_ms' => 1000, 'failure_threshold' => 5]);
        $this->lifecycle($inspector, 'r1');
        $this->now += 2;
        $this->lifecycle($inspector, 'r2'); // flush is due: fails with 503
        $this->assertCount(1, $this->sender->calls);

        $this->now += 0.1;
        $this->lifecycle($inspector, 'r3'); // still backing off
        $this->assertCount(1, $this->sender->calls);

        $this->now += 2;
        $this->lifecycle($inspector, 'r4');
        $inspector->close();

        $batches = $this->sender->batches();
        $this->assertSame($batches[0]['envelope']['batch_id'], $batches[1]['envelope']['batch_id'], 'a re-sent batch keeps its batch_id');
        $this->assertSame(['r1', 'r2'], array_column($batches[1]['envelope']['records'], 'request_id'));
        $this->assertGreaterThan($batches[0]['envelope']['sent_at'], $batches[1]['envelope']['sent_at'], 'sent_at is fresh');
        $this->assertSame(['r1', 'r2', 'r3', 'r4'], array_values(array_unique(array_column($this->sender->records(), 'request_id'))));
    }

    public function testLongRunningProcessesStopSendingWhileTheCircuitIsOpenAndResumeAfterwards(): void
    {
        $this->sender->queue(new SendResult(503, ''));
        $inspector = $this->inspector(['long_running' => true, 'auto_flush' => true, 'failure_threshold' => 1, 'circuit_open_ms' => 30000]);
        $this->lifecycle($inspector, 'r1');
        $this->now += 2;
        $this->lifecycle($inspector, 'r2');
        $this->assertCount(1, $this->sender->calls);

        $this->now += 20;
        $this->lifecycle($inspector, 'r3');
        $this->assertCount(1, $this->sender->calls, 'circuit still open');
        $this->assertSame(3, $inspector->stats()['captured'], 'a long-running process keeps recording within its bounds');

        $this->now += 15;
        $this->lifecycle($inspector, 'r4');
        $inspector->close();
        $this->assertSame(['r1', 'r2', 'r1', 'r2', 'r3', 'r4'], array_column($this->sender->records(), 'request_id'), 'the failed batch is sent again, together with what came in meanwhile');
    }

    // ---- bounds --------------------------------------------------------------------------------

    public function testTheQueueIsBoundedAndTheOldestRecordsAreDroppedAndCounted(): void
    {
        $inspector = $this->inspector(['max_queue_bytes' => 4000]);
        for ($i = 0; $i < 10; $i++) {
            $this->lifecycle($inspector, 'r' . $i);
        }
        $inspector->close();

        $envelope = $this->sender->batches()[0]['envelope'];
        $kept = array_column($envelope['records'], 'request_id');
        $this->assertLessThan(10, count($kept));
        $this->assertSame('r9', end($kept), 'the newest records survive');
        $this->assertSame(10 - count($kept), $envelope['dropped']['records']);
    }
}
