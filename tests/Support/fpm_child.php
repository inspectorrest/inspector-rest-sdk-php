<?php

declare(strict_types=1);

/**
 * Simulates one PHP-FPM request: `fastcgi_finish_request()` exists (here it only logs when it was
 * called), the "response" is produced, and the SDK sends from its shutdown function.
 *
 * Usage: php fpm_child.php <ingest url> <scenario: request|idle>
 * Prints one line per event: `<event> <microtime>`.
 */

function fastcgi_finish_request(): bool
{
    fwrite(STDOUT, sprintf("FINISH %.6f\n", microtime(true)));

    return true;
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use InspectorRest\GuzzleMiddleware;
use InspectorRest\Inspector;
use InspectorRest\MemoryStore;

[, $url, $scenario] = $argv;

// The SAPI of this process is cli; FPM is simulated by declaring that the process is request-bound.
$inspector = new Inspector([
    'server_key' => 'irk_acme_secret',
    'server_url' => $url,
    'store' => new MemoryStore(),
    'long_running' => false,
    'compression' => 'gzip',
]);

if ($scenario === 'request') {
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], 'ok')]));
    $stack->push(GuzzleMiddleware::create($inspector));
    (new Client(['handler' => $stack]))->get('https://api.test/page');
}

fwrite(STDOUT, sprintf("RESPONSE_SENT %.6f\n", microtime(true)));
// end of script: the shutdown function runs here
