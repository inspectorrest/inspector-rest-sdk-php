<?php

declare(strict_types=1);

/**
 * Router script of the fake ingest server (`php -S`). Every request is stored in $INGEST_DIR
 * (`N.json` with the headers, `N.body` with the raw body) and answered from `script.json`:
 * a list of {status, body, headers, delay_ms}; the last entry repeats.
 */

$dir = getenv('INGEST_DIR');
if (!is_string($dir) || $dir === '') {
    http_response_code(500);

    return;
}

$counterFile = $dir . '/counter';
$handle = fopen($counterFile, 'c+');
flock($handle, LOCK_EX);
$index = (int) stream_get_contents($handle);
ftruncate($handle, 0);
rewind($handle);
fwrite($handle, (string) ($index + 1));
flock($handle, LOCK_UN);
fclose($handle);

$received = microtime(true);
$headers = [];
foreach (getallheaders() as $name => $value) {
    $headers[strtolower($name)] = $value;
}
file_put_contents($dir . '/' . $index . '.body', file_get_contents('php://input'));
file_put_contents($dir . '/' . $index . '.json', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'headers' => $headers,
    'received_at' => $received,
]));

$script = json_decode((string) file_get_contents($dir . '/script.json'), true) ?: [];
$step = $script[min($index, count($script) - 1)] ?? ['status' => 200, 'body' => '{"accepted":1,"rejected":[]}'];

if (($step['delay_ms'] ?? 0) > 0) {
    usleep((int) $step['delay_ms'] * 1000);
}
http_response_code((int) ($step['status'] ?? 200));
foreach ($step['headers'] ?? [] as $name => $value) {
    header($name . ': ' . $value);
}
header('content-type: application/json');
echo $step['body'] ?? '';
