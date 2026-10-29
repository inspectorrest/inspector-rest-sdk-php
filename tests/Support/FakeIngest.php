<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

/** A real HTTP server (`php -S`) that plays the ingest endpoint and records what it receives. */
final class FakeIngest
{
    /** @var resource */
    private $process;

    private function __construct(
        public readonly string $url,
        private readonly string $dir,
        $process,
    ) {
        $this->process = $process;
    }

    /**
     * @param list<array{status?: int, body?: string, headers?: array<string, string>, delay_ms?: int}> $script answers by request number; the last one repeats
     */
    public static function start(array $script = []): self
    {
        $dir = sys_get_temp_dir() . '/inspector-ingest-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/script.json', json_encode($script));

        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);

        $process = proc_open(
            [PHP_BINARY, '-d', 'enable_post_data_reading=0', '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, __DIR__ . '/ingest_router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['INGEST_DIR' => $dir, 'PATH' => (string) getenv('PATH')],
        );

        $server = new self('http://127.0.0.1:' . $port, $dir, $process);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return $server;
            }
            usleep(20000);
        }
        $server->stop();
        throw new \RuntimeException('fake ingest did not start');
    }

    /** A TCP port nothing listens on. */
    public static function closedPort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);

        return $port;
    }

    /** @return list<array{method: string, path: string, headers: array<string, string>, received_at: float, body: string}> */
    public function requests(): array
    {
        $out = [];
        for ($i = 0; is_file($this->dir . '/' . $i . '.json'); $i++) {
            $meta = json_decode((string) file_get_contents($this->dir . '/' . $i . '.json'), true);
            $meta['body'] = (string) file_get_contents($this->dir . '/' . $i . '.body');
            $out[] = $meta;
        }

        return $out;
    }

    /** @return list<array{envelope: array<string, mixed>, json: string, parts: array<string, array{type: string, data: string}>, contentType: string, encoding: ?string}> */
    public function batches(): array
    {
        return array_map(static fn (array $request): array => Wire::decode($request), $this->requests());
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            $status = proc_get_status($this->process);
            if ($status['running']) {
                // `php -S` forks workers: terminate the whole group where possible.
                if (function_exists('posix_kill')) {
                    @posix_kill($status['pid'], SIGTERM);
                }
                proc_terminate($this->process);
            }
            proc_close($this->process);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }
}
