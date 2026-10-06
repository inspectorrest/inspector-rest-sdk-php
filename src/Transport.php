<?php

declare(strict_types=1);

namespace Sqaft\InspectorSdk;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;

/**
 * Event'leri bellekte biriktirip `POST {server_url}/api/ingest`'e toplu gönderir.
 *
 * PHP'de arka plan iş parçacığı olmadığı için flush `batch_size` dolduğunda, `flush()` /
 * `close()` çağrıldığında ve process kapanırken (shutdown) çalışır. Gönderim hataları
 * isteği etkilemez: batch kuyruğun başına geri konur; art arda `failure_threshold`
 * hatadan sonra devre `circuit_open_seconds` boyunca açılır.
 */
final class Transport
{
    /** @var array<int, array<string, mixed>> */
    private array $queue = [];

    private int $dropped = 0;

    private int $failures = 0;

    private float $circuitOpenUntil = 0.0;

    private bool $warnedOpen = false;

    private readonly string $endpoint;

    private readonly string $instanceId;

    private readonly ClientInterface $http;

    private int $batchSize;

    private int $maxQueue;

    private int $failureThreshold;

    private float $circuitOpenSeconds;

    private ?string $serverKey;

    private ?string $service;

    private bool $shutdownRegistered = false;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $serverUrl = $config['server_url'] ?? null;
        if (!is_string($serverUrl) || $serverUrl === '') {
            throw new \InvalidArgumentException('server_url zorunlu');
        }

        $parts = parse_url($serverUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('server_url geçersiz: ' . $serverUrl);
        }

        $this->endpoint = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . '/api/ingest';
        $this->instanceId = self::uuid();
        $this->serverKey = $config['server_key'] ?? null;
        $this->service = $config['service'] ?? null;
        $this->batchSize = (int) ($config['batch_size'] ?? 50);
        $this->maxQueue = (int) ($config['max_queue'] ?? 5000);
        $this->failureThreshold = (int) ($config['failure_threshold'] ?? 3);
        $this->circuitOpenSeconds = (float) ($config['circuit_open_seconds'] ?? 30);
        $this->http = $config['http_client'] ?? new Client(['timeout' => (float) ($config['timeout'] ?? 3), 'http_errors' => false]);
    }

    /** @param array<string, mixed> $event */
    public function push(array $event): void
    {
        $this->registerShutdown();
        $this->queue[] = $event;

        $overflow = count($this->queue) - $this->maxQueue;
        if ($overflow > 0) {
            $this->queue = array_slice($this->queue, $overflow);
            $this->dropped += $overflow;
        }

        if (count($this->queue) >= $this->batchSize) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->queue === [] || microtime(true) < $this->circuitOpenUntil) {
            return;
        }

        $batch = $this->queue;
        $this->queue = [];
        $dropped = $this->dropped;

        try {
            $headers = ['content-type' => 'application/json'];
            if ($this->serverKey !== null && $this->serverKey !== '') {
                $headers['x-inspector-key'] = $this->serverKey;
            }

            $response = $this->http->request('POST', $this->endpoint, [
                'http_errors' => false,
                'headers' => $headers,
                'body' => json_encode([
                    'service' => $this->service,
                    'instance_id' => $this->instanceId,
                    'dropped' => $dropped,
                    'events' => $batch,
                ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ]);

            $status = $response->getStatusCode();
            if ($status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
                // 4xx (408/429 hariç) tekrar denemekle düzelmez (geçersiz gövde, yanlış key): batch düşer.
                $this->dropped = $dropped + count($batch);
                error_log(sprintf('[inspector] inspector %d: %d event reddedildi ve atıldı', $status, count($batch)));

                return;
            }
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException('HTTP ' . $status);
            }

            $this->dropped = 0;
            $this->failures = 0;
            $this->warnedOpen = false;
        } catch (\Throwable $e) {
            $this->queue = array_merge($batch, $this->queue);
            $overflow = count($this->queue) - $this->maxQueue;
            if ($overflow > 0) {
                $this->queue = array_slice($this->queue, $overflow);
                $this->dropped += $overflow;
            }

            $this->failures++;
            if ($this->failures >= $this->failureThreshold) {
                $this->circuitOpenUntil = microtime(true) + $this->circuitOpenSeconds;
                $this->failures = 0;
                if (!$this->warnedOpen) {
                    $this->warnedOpen = true;
                    error_log(sprintf("[inspector] inspector'a ulaşılamıyor (%s); %ss boyunca denenmeyecek, istekler etkilenmiyor", $e->getMessage(), $this->circuitOpenSeconds));
                }
            }
        }
    }

    public function close(): void
    {
        $this->circuitOpenUntil = 0.0;
        $this->flush();
    }

    private function registerShutdown(): void
    {
        if ($this->shutdownRegistered) {
            return;
        }
        $this->shutdownRegistered = true;
        register_shutdown_function(function (): void {
            $this->flush();
        });
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function newRequestId(): string
    {
        return self::uuid();
    }
}
