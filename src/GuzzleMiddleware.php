<?php

declare(strict_types=1);

namespace InspectorRest;

use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle `HandlerStack` middleware. Reports every request to an `Inspector` (`request`,
 * `response`, `body`, `error`, `settled`). Retries are not tracked: every request is one attempt.
 *
 *   $inspector = new Inspector(['server_key' => 'irk_…']);
 *   $stack = HandlerStack::create();
 *   $stack->push(GuzzleMiddleware::create($inspector, ['labels' => ['service' => 'billing']]));
 *   $client = new Client(['handler' => $stack]);
 *
 * Bodies are handed to the inspector as unread streams; they are read (bounded, and only when
 * the body is going to be recorded) after the response is there, and the caller's streams are
 * left where they were. Whatever goes wrong in here is swallowed: the request is never affected.
 *
 * Labels: middleware `labels` option < `Labels::with(...)` context < `inspector_labels` request option.
 *
 * Added with `$stack->push(...)` the middleware sees the request as it goes on the wire
 * (Content-Length, cookies included) and every redirect step is reported as its own request. Added
 * with `$stack->unshift(...)` it sees the logical request, after redirects.
 */
final class GuzzleMiddleware
{
    /** @param array{labels?: array<string, mixed>} $options */
    public static function create(Inspector $inspector, array $options = []): callable
    {
        $baseLabels = is_array($options['labels'] ?? null) ? $options['labels'] : [];

        return static function (callable $handler) use ($inspector, $baseLabels): callable {
            return static function (RequestInterface $request, array $requestOptions) use ($handler, $inspector, $baseLabels) {
                $tracked = null;
                try {
                    $tracked = self::begin($inspector, $baseLabels, $request, $requestOptions);
                } catch (\Throwable) {
                    // never affect the request
                }

                $promise = $handler($request, $requestOptions);
                if ($tracked === null) {
                    return $promise;
                }

                return $promise->then(
                    static function (ResponseInterface $response) use ($inspector, $tracked) {
                        try {
                            $failed = $response->getStatusCode() >= 400;
                            $error = $failed ? new HttpError($response->getStatusCode(), $response->getReasonPhrase()) : null;
                            self::finish($inspector, $tracked, $response, $error, $failed ? 'http' : null);
                        } catch (\Throwable) {
                            // never affect the request
                        }

                        return $response;
                    },
                    static function ($reason) use ($inspector, $tracked) {
                        try {
                            $response = $reason instanceof RequestException ? $reason->getResponse() : null;
                            if ($response !== null && $response->getStatusCode() >= 400) {
                                $error = new HttpError($response->getStatusCode(), $response->getReasonPhrase());
                                self::finish($inspector, $tracked, $response, $error, 'http');
                            } else {
                                self::finish($inspector, $tracked, $response, $reason, 'network');
                            }
                        } catch (\Throwable) {
                            // never affect the request
                        }

                        return Create::rejectionFor($reason);
                    },
                );
            };
        };
    }

    /**
     * @param array<string, mixed> $baseLabels
     * @param array<string, mixed> $requestOptions
     * @return array{id: string, labels: array<string, mixed>, method: string, url: string, started: int}
     */
    private static function begin(Inspector $inspector, array $baseLabels, RequestInterface $request, array $requestOptions): array
    {
        $inspectorLabels = $requestOptions['inspector_labels'] ?? [];
        $tracked = [
            'id' => Transport::newRequestId(),
            'labels' => array_merge($baseLabels, Labels::current(), is_array($inspectorLabels) ? $inspectorLabels : []),
            'method' => $request->getMethod(),
            'url' => (string) $request->getUri(),
            'started' => hrtime(true),
        ];

        $inspector->onRequest([
            'request_id' => $tracked['id'],
            'labels' => $tracked['labels'],
            'attempt' => 1,
            'method' => $tracked['method'],
            'url' => $tracked['url'],
            'headers' => self::headers($request),
            'body' => new BodySource($request->getBody()),
        ]);

        return $tracked;
    }

    /**
     * @param array{id: string, labels: array<string, mixed>, method: string, url: string, started: int} $tracked
     */
    private static function finish(Inspector $inspector, array $tracked, ?ResponseInterface $response, mixed $error, ?string $errorPhase): void
    {
        $durationMs = round((hrtime(true) - $tracked['started']) / 1e6, 3);
        $base = ['request_id' => $tracked['id'], 'labels' => $tracked['labels'], 'attempt' => 1];

        if ($response !== null) {
            $inspector->onResponse($base + [
                'status' => $response->getStatusCode(),
                'headers' => self::headers($response),
                'duration_ms' => $durationMs,
            ]);
            $stream = $response->getBody();
            $inspector->onBody($base + [
                'bytes' => $stream->getSize(),
                'raw_body' => new BodySource($stream),
            ]);
        }

        if ($error !== null) {
            $inspector->onError($base + ['phase' => $errorPhase ?? 'network', 'error' => $error]);
        }

        $inspector->onSettled([
            'request_id' => $tracked['id'],
            'labels' => $tracked['labels'],
            'method' => $tracked['method'],
            'url' => $tracked['url'],
            'attempts' => 1,
            'outcome' => $error !== null ? 'error' : 'ok',
            'duration_ms' => $durationMs,
            'error' => $error,
        ]);
    }

    /** @return array<string, array<int, string>> header names in lower case */
    private static function headers(MessageInterface $message): array
    {
        $out = [];
        foreach ($message->getHeaders() as $name => $values) {
            $out[strtolower((string) $name)] = $values;
        }

        return $out;
    }
}
