<?php

declare(strict_types=1);

namespace Sqaft\InspectorSdk;

use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle HandlerStack middleware'i. İstekleri inspector'a bildirir (`request`,
 * `response`, `body`, `error`, `settled`). Retry takibi yoktur, `attempt` her zaman 1'dir.
 *
 *   $inspector = new Inspector(['server_url' => ..., 'server_key' => ...]);
 *   $stack = HandlerStack::create();
 *   $stack->push(GuzzleMiddleware::create($inspector, ['labels' => ['service' => 'billing']]));
 *   $client = new Client(['handler' => $stack]);
 *
 * Label'lar: middleware `labels` seçeneği < `Labels::with(...)` bağlamı < istek
 * seçeneklerindeki `inspector_labels`.
 *
 * `$stack->push(...)` ile eklenirse middleware gönderim öncesi son halini (Content-Length,
 * çerezler dahil) görür; her yönlendirme adımı ayrı istek olarak bildirilir. `$stack->unshift(...)`
 * ile eklenirse yönlendirmeler sonrası mantıksal isteği görür.
 */
final class GuzzleMiddleware
{
    /** @param array{labels?: array<string, mixed>} $options */
    public static function create(Inspector $inspector, array $options = []): callable
    {
        $baseLabels = $options['labels'] ?? [];

        return static function (callable $handler) use ($inspector, $baseLabels): callable {
            return static function (RequestInterface $request, array $requestOptions) use ($handler, $inspector, $baseLabels) {
                $requestId = Transport::newRequestId();
                $startedAt = hrtime(true);
                $labels = array_merge($baseLabels, Labels::current(), $requestOptions['inspector_labels'] ?? []);
                $method = $request->getMethod();
                $url = (string) $request->getUri();

                $inspector->onRequest([
                    'request_id' => $requestId,
                    'labels' => $labels,
                    'attempt' => 1,
                    'method' => $method,
                    'url' => $url,
                    'headers' => self::headers($request),
                    'body' => self::readBody($request),
                ]);

                $durationMs = static fn (): float => round((hrtime(true) - $startedAt) / 1e6, 3);

                $reportResponse = static function (ResponseInterface $response) use ($inspector, $requestId, $labels, $durationMs): void {
                    $inspector->onResponse([
                        'request_id' => $requestId,
                        'labels' => $labels,
                        'attempt' => 1,
                        'status' => $response->getStatusCode(),
                        'headers' => self::headers($response),
                        'duration_ms' => $durationMs(),
                    ]);

                    $raw = self::readBody($response);
                    $inspector->onBody([
                        'request_id' => $requestId,
                        'labels' => $labels,
                        'attempt' => 1,
                        'bytes' => $response->getBody()->getSize(),
                        'parse_ok' => true,
                        'read_ms' => 0,
                        'raw_body' => $raw,
                    ]);
                };

                return $handler($request, $requestOptions)->then(
                    static function (ResponseInterface $response) use ($inspector, $requestId, $labels, $method, $url, $durationMs, $reportResponse) {
                        $reportResponse($response);

                        // `http_errors` kapalıysa (ya da middleware onun içinde duruyorsa) 4xx/5xx
                        // yanıtlar fulfilled gelir; axios adapter'ıyla tutarlı olarak hata sayılır.
                        $failed = $response->getStatusCode() >= 400;
                        $message = sprintf('HTTP %d %s', $response->getStatusCode(), $response->getReasonPhrase());
                        if ($failed) {
                            $inspector->onError([
                                'request_id' => $requestId, 'labels' => $labels, 'attempt' => 1,
                                'phase' => 'http', 'error' => $message,
                            ]);
                        }
                        $inspector->onSettled([
                            'request_id' => $requestId, 'labels' => $labels, 'method' => $method, 'url' => $url,
                            'attempts' => 1, 'outcome' => $failed ? 'error' : 'ok', 'duration_ms' => $durationMs(),
                            'error' => $failed ? $message : null,
                        ]);

                        return $response;
                    },
                    static function ($reason) use ($inspector, $requestId, $labels, $method, $url, $durationMs, $reportResponse) {
                        $response = $reason instanceof RequestException ? $reason->getResponse() : null;
                        if ($response !== null) {
                            $reportResponse($response);
                        }

                        $inspector->onError([
                            'request_id' => $requestId, 'labels' => $labels, 'attempt' => 1,
                            'phase' => $response !== null ? 'http' : 'network', 'error' => $reason,
                        ]);
                        $inspector->onSettled([
                            'request_id' => $requestId, 'labels' => $labels, 'method' => $method, 'url' => $url,
                            'attempts' => 1, 'outcome' => 'error', 'duration_ms' => $durationMs(), 'error' => $reason,
                        ]);

                        return \GuzzleHttp\Promise\Create::rejectionFor($reason);
                    },
                );
            };
        };
    }

    /** @return array<string, string> */
    private static function headers(MessageInterface $message): array
    {
        $out = [];
        foreach ($message->getHeaders() as $name => $values) {
            $out[strtolower((string) $name)] = implode(', ', $values);
        }

        return $out;
    }

    /** Gövdeyi okur ve (seekable ise) başa sarar; okunamıyorsa null döner. */
    private static function readBody(MessageInterface $message): ?string
    {
        $stream = $message->getBody();
        if (!$stream->isSeekable() || !$stream->isReadable()) {
            return null;
        }

        $position = $stream->tell();
        $stream->rewind();
        $contents = $stream->getContents();
        $stream->seek($position);

        return $contents === '' ? null : $contents;
    }
}
