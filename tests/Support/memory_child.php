<?php

declare(strict_types=1);

/**
 * Runs one scenario under a small `memory_limit` (the test starts it with `-d memory_limit=64M`) and
 * prints a JSON line: {peak, record, sent}. A fatal "Allowed memory size exhausted" ends it with exit code 255.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use InspectorRest\GuzzleMiddleware;
use InspectorRest\Inspector;
use InspectorRest\MemoryStore;
use InspectorRest\Tests\Support\FakeSender;
use InspectorRest\Tests\Support\SpyStream;
use InspectorRest\Tests\Support\Wire;

[, $scenario] = $argv;
$mib = 1048576;
$sender = new FakeSender();
$config = [
    'server_key' => 'irk_acme_secret', 'sender' => $sender, 'store' => new MemoryStore(),
    'auto_flush' => false, 'long_running' => false, 'compression' => 'gzip',
];

$sparse = static function (int $bytes): string {
    $path = tempnam(sys_get_temp_dir(), 'inspector-big');
    $handle = fopen($path, 'w');
    ftruncate($handle, $bytes);
    fclose($handle);
    register_shutdown_function(static fn () => @unlink($path));

    return $path;
};

$stream = null;
$run = static function (Inspector $inspector, Response $response, array $options = []): void {
    $stack = HandlerStack::create(new MockHandler([$response]));
    $stack->push(GuzzleMiddleware::create($inspector));
    (new Client(['handler' => $stack]))->post('https://api.test/download', $options + ['body' => 'small request']);
};

switch ($scenario) {
    case 'huge_text_response': // 300 MB text download, no max_body_bytes: bounded by the memory that is left
        $inspector = new Inspector($config);
        $stream = new SpyStream('', true, null, 300 * $mib);
        $run($inspector, new Response(200, ['Content-Type' => 'text/plain'], $stream));
        break;
    case 'huge_file_response': // 150 MB file-backed body (a Guzzle `sink` download), capture_body always
        $inspector = new Inspector($config);
        $file = $sparse(150 * $mib);
        $run($inspector, new Response(200, ['Content-Type' => 'application/json'], Utils::streamFor(fopen($file, 'r'))));
        break;
    case 'huge_response_capture_never':
        $inspector = new Inspector($config + ['capture_body' => 'never']);
        $stream = new SpyStream('', true, null, 300 * $mib);
        $run($inspector, new Response(200, ['Content-Type' => 'text/plain'], $stream));
        break;
    case 'huge_response_max_body_bytes':
        $inspector = new Inspector($config + ['max_body_bytes' => 1024]);
        $stream = new SpyStream('', true, null, 300 * $mib);
        $run($inspector, new Response(200, ['Content-Type' => 'text/plain'], $stream));
        break;
    case 'huge_binary_response':
        $inspector = new Inspector($config + ['capture_binary' => true]);
        $stream = new SpyStream('', true, null, 300 * $mib);
        $run($inspector, new Response(200, ['Content-Type' => 'application/zip'], $stream));
        break;
    case 'huge_binary_capture_off':
        $inspector = new Inspector($config);
        $stream = new SpyStream('', true, null, 300 * $mib);
        $run($inspector, new Response(200, ['Content-Type' => 'application/zip'], $stream));
        break;
    case 'huge_unknown_type_with_redaction':
        $inspector = new Inspector($config + ['redact_fields' => ['password'], 'capture_binary' => true]);
        $stream = new SpyStream('{"password":"x"}', true, null, 300 * $mib);
        $run($inspector, new Response(200, [], $stream));
        break;
    case 'huge_request_body':
        $inspector = new Inspector($config);
        $stream = new SpyStream('', true, null, 300 * $mib);
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
        $stack->push(GuzzleMiddleware::create($inspector));
        (new Client(['handler' => $stack]))->post('https://api.test/upload', ['body' => $stream, 'headers' => ['Content-Type' => 'text/csv']]);
        break;
    case 'queue_flood': // many records with 100 KB bodies, nothing sent until the end: the queue bound has to hold
        $inspector = new Inspector($config);
        for ($i = 0; $i < 3000; $i++) {
            $inspector->onRequest(['request_id' => 'r' . $i, 'method' => 'POST', 'url' => 'https://api.test/x', 'headers' => [], 'body' => str_repeat('a', 100000)]);
            $inspector->onSettled(['request_id' => 'r' . $i, 'outcome' => 'ok']);
        }
        break;
    default:
        fwrite(STDERR, "unknown scenario\n");
        exit(2);
}

$inspector->close();

$records = $sender->records();
echo json_encode([
    'peak' => memory_get_peak_usage(true),
    'records' => count($records),
    'record' => $records[0] ?? null,
    'dropped' => $sender->batches()[0]['envelope']['dropped'] ?? null,
    'bytesRead' => $stream instanceof SpyStream ? $stream->bytesRead : null,
    'batchBytes' => array_sum(array_map(static fn (array $c): int => strlen($c['body']), $sender->calls)),
], JSON_INVALID_UTF8_SUBSTITUTE);
