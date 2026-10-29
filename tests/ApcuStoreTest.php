<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use InspectorRest\ApcuStore;
use InspectorRest\Inspector;
use InspectorRest\MemoryStore;
use InspectorRest\Store;
use InspectorRest\Tests\Support\FakeSender;
use InspectorRest\Tests\Support\SdkTestCase;

/** The shared state in APCu (skipped where the extension is not enabled for the CLI: `apc.enable_cli=1`). */
final class ApcuStoreTest extends SdkTestCase
{
    /** @return iterable<string, array{callable(): Store}> */
    public static function stores(): iterable
    {
        yield 'memory' => [static fn (): Store => new MemoryStore()];
        yield 'apcu' => [static function (): Store {
            if (!ApcuStore::available()) {
                self::markTestSkipped('APCu is not enabled (apc.enable_cli=1)');
            }

            return new ApcuStore();
        }];
    }

    /** @dataProvider stores */
    public function testStoreContract(callable $make): void
    {
        $store = $make();
        $key = 'inspector_rest:test:' . bin2hex(random_bytes(4));

        $this->assertNull($store->get($key));
        $store->set($key, ['a' => 1.5], 30);
        $this->assertSame(['a' => 1.5], $store->get($key));

        $this->assertFalse($store->add($key, 'other', 30));
        $store->delete($key);
        $this->assertTrue($store->add($key, 'first', 30));
        $this->assertSame('first', $store->get($key));
        $store->delete($key);

        $counter = $key . ':n';
        $this->assertSame(3, $store->increment($counter, 3, 30));
        $this->assertSame(1, $store->increment($counter, -2, 30));
        $this->assertSame(1, $store->get($counter));
        $store->delete($counter);
    }

    public function testStateIsSharedBetweenIndependentInspectorsThroughApcu(): void
    {
        if (!ApcuStore::available()) {
            $this->markTestSkipped('APCu is not enabled (apc.enable_cli=1)');
        }

        $key = 'irk_apcu' . bin2hex(random_bytes(3)) . '_secret';
        $quotaSender = new FakeSender(FakeSender::quota('60'));
        $first = new Inspector(['server_key' => $key, 'sender' => $quotaSender, 'auto_flush' => false, 'long_running' => false]);
        $first->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $first->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $first->close();
        $this->assertCount(1, $quotaSender->calls);

        // A second "worker" has no memory of the first one but reads the pause from APCu.
        $otherSender = new FakeSender();
        $second = new Inspector(['server_key' => $key, 'sender' => $otherSender, 'auto_flush' => false, 'long_running' => false]);
        $second->onRequest(['request_id' => 'b', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $second->onSettled(['request_id' => 'b', 'outcome' => 'ok']);
        $this->assertSame(0, $second->stats()['captured']);
        $second->close();
        $this->assertCount(0, $otherSender->calls);

        // Clean up so a re-run starts fresh.
        $store = new ApcuStore();
        $prefix = 'inspector_rest:' . substr(sha1('https://apcu' . substr($key, 8, 6) . '.api.inspector.rest|' . $key), 0, 16) . ':';
        $store->delete($prefix . 'pause');
    }

    public function testDroppedCountersAndTheCircuitSurviveInApcu(): void
    {
        if (!ApcuStore::available()) {
            $this->markTestSkipped('APCu is not enabled (apc.enable_cli=1)');
        }

        $key = 'irk_apcu' . bin2hex(random_bytes(3)) . '_secret';
        $down = new FakeSender(FakeSender::down());
        $first = new Inspector(['server_key' => $key, 'sender' => $down, 'auto_flush' => false, 'long_running' => false, 'failure_threshold' => 1, 'compression' => 'none']);
        $first->onRequest(['request_id' => 'a', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $first->onSettled(['request_id' => 'a', 'outcome' => 'ok']);
        $first->close();

        $second = new Inspector(['server_key' => $key, 'sender' => $down, 'auto_flush' => false, 'long_running' => false, 'failure_threshold' => 1]);
        $second->onRequest(['request_id' => 'b', 'method' => 'GET', 'url' => 'https://x.test', 'headers' => []]);
        $this->assertSame(0, $second->stats()['captured'], 'the circuit opened by the first worker is seen by the second');
        $second->close();
        $this->assertCount(1, $down->calls);

        $store = new ApcuStore();
        $prefix = 'inspector_rest:' . substr(sha1('https://apcu' . substr($key, 8, 6) . '.api.inspector.rest|' . $key), 0, 16) . ':';
        $this->assertSame(2, $store->get($prefix . 'dropped_records'), 'the failed record and the skipped request are counted');
        foreach (['open', 'fail', 'dropped_records', 'warn:down'] as $name) {
            $store->delete($prefix . $name);
        }
    }
}
