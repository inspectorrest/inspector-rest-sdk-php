<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

use InspectorRest\ErrorSerializer;
use InspectorRest\Labels;

/**
 * @internal Turns a `Rec` into the wire record of `ingest.schema.json`. Runs when a batch is
 * built, never while the application handles a request.
 */
final class Serializer
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private int $nextPart = 0;

    /** @var array<string, string>|null */
    private ?array $identity = null;

    /** @param \Closure(): array<string, string> $identityProvider runtime identity labels, resolved on first use */
    public function __construct(
        private readonly Config $config,
        private readonly \Closure $identityProvider,
    ) {
    }

    /** Null when the record is dropped on purpose (`redact_hook` returned false). */
    public function serialize(Rec $rec): ?Serialized
    {
        /** @var list<Part> $parts */
        $parts = [];
        $counts = ['text' => 0, 'binary' => 0];

        $outcome = $rec->inProgress || $rec->outcome === null ? null : ($rec->failed() ? 'error' : 'ok');
        $inProgress = $outcome === null;

        $error = null;
        if ($rec->hasErr) {
            $error = $this->wireError($rec->err, $rec->errPhase);
        } elseif ($rec->settledError !== null && !$this->isAttemptError($rec, $rec->settledError)) {
            $error = $this->wireError($rec->settledError, null);
        }

        $attempts = [];
        foreach ($rec->attempts as $a) {
            $attempts[] = $this->attempt($a, $rec, $parts, $counts);
        }

        $wire = [
            'request_id' => $rec->id,
            'started_at' => $rec->startedWall,
            'in_progress' => $inProgress,
            'method' => $rec->method,
            'url' => Redactor::url($rec->url, $this->config->redactFields),
            'labels' => $this->labels($rec),
            'outcome' => $outcome,
            'duration_ms' => $inProgress ? null : round($rec->durationMs ?? max(0.0, ($rec->tSettled ?? $rec->t0) - $rec->t0), 3),
        ];
        if ($error !== null) {
            $wire['error'] = $error;
        }
        $wire['attempts'] = $attempts;

        if ($this->config->redactHook !== null) {
            try {
                if (($this->config->redactHook)($wire) === false) {
                    return null;
                }
            } catch (\Throwable $e) {
                error_log('[inspector] redact_hook threw, record dropped: ' . $e->getMessage());

                return null;
            }
            if (!is_array($wire)) {
                return null;
            }
        }

        $json = json_encode(self::objectify($wire), self::JSON_FLAGS);
        if ($json === false) {
            throw new \RuntimeException('record could not be encoded: ' . json_last_error_msg());
        }

        return new Serialized($json, $parts, $counts['text'], $counts['binary']);
    }

    /** @param list<Part> $parts */
    private function attempt(Attempt $a, Rec $rec, array &$parts, array &$counts): array
    {
        $out = ['attempt' => $a->n, 'offset_ms' => round(max(0.0, $a->t - $rec->t0), 3)];

        if ($a->hasReq) {
            $out['request'] = [
                'headers' => Redactor::headers($a->reqHeaders, $this->config->redactHeaders),
                'proxy_url' => $a->proxyUrl,
                'body' => $this->body($a->reqBody, $a->reqHeaders, null, $parts, $counts),
            ];
        }

        if ($a->hasRes || $a->hasBody) {
            $response = [];
            if ($a->hasRes) {
                $response['status'] = $a->status ?? 0;
                $response['headers'] = Redactor::headers($a->resHeaders, $this->config->redactHeaders);
                $response['duration_ms'] = $a->resDurationMs !== null ? round($a->resDurationMs, 3) : null;
            }
            if ($a->hasBody) {
                $response['read_ms'] = $a->readMs !== null ? round($a->readMs, 3) : null;
                $response['parse_ok'] = $a->parseOk;
            }
            $response['body'] = $this->body($a->resBody, $a->resHeaders, $a->bodyBytes, $parts, $counts);
            $out['response'] = $response;
        }

        if ($a->retry !== null) {
            $out['retry'] = $a->retry;
        }

        if ($a->hasErr) {
            $out['error'] = $this->wireError($a->err, $a->errPhase);
        }

        return $out;
    }

    // ---- bodies ----------------------------------------------------------------------

    /**
     * @param array<string, mixed>|null $headers
     * @param list<Part> $parts
     * @param array{text: int, binary: int} $counts
     * @return array<string, mixed>|null
     */
    private function body(mixed $body, ?array $headers, ?int $knownSize, array &$parts, array &$counts): ?array
    {
        $contentType = Bodies::headerGet($headers, 'content-type');

        if ($body === null) {
            return $knownSize !== null ? ['encoding' => 'none', 'size' => $knownSize, 'content_type' => $contentType] : null;
        }

        $cut = false;
        if ($body instanceof Captured) {
            if ($body->omit !== null) {
                return $this->omitted($body->omit, $body->size, $contentType, $counts);
            }
            $data = $body->data ?? '';
            $size = $body->size;
            $cut = $body->cut;
        } elseif (is_string($body)) {
            $data = $body;
            $size = strlen($body);
        } else {
            return null;
        }

        $kind = Bodies::contentTypeKind($contentType);
        $sample = $cut ? Bodies::utf8TrimIncompleteTail($data) : $data;
        $binary = $kind === true || !Bodies::isValidUtf8($sample);

        if ($binary) {
            if (!$this->config->captureBinary) {
                return $this->omitted('binary', $size, $contentType, $counts);
            }
            if ($cut || strlen($data) > $this->config->maxBinaryBytes) {
                return $this->omitted('too_large', $size, $contentType, $counts);
            }
            $name = 'b' . ++$this->nextPart;
            $parts[] = new Part($name, str_replace(["\r", "\n"], '', $contentType ?? 'application/octet-stream'), $data);

            return ['encoding' => 'part', 'size' => $size ?? strlen($data), 'content_type' => $contentType, 'binary' => true, 'part' => $name];
        }

        $text = $sample;
        $truncated = $cut;
        if ($this->config->redactFields !== []) {
            $text = Redactor::text($text, $contentType, $this->config->redactFields);
        }
        $max = min($this->config->maxBodyBytes ?? PHP_INT_MAX, Memory::textBudget());
        if (strlen($text) > $max) {
            $text = Bodies::utf8Cut($text, $max);
            $truncated = true;
        }

        $out = ['encoding' => 'utf8', 'size' => $size, 'content_type' => $contentType, 'text' => $text];
        if ($truncated) {
            $out['truncated'] = true;
        }

        return $out;
    }

    /**
     * @param array{text: int, binary: int} $counts
     * @return array<string, mixed>
     */
    private function omitted(string $reason, ?int $size, ?string $contentType, array &$counts): array
    {
        $out = ['encoding' => 'none', 'size' => $size, 'content_type' => $contentType];
        $binaryType = Bodies::contentTypeKind($contentType) === true;
        if ($reason === 'binary' || $reason === 'too_large' || ($reason === 'load' && $binaryType)) {
            $out['binary'] = true;
        }
        if ($reason === 'too_large' || ($reason === 'load' && $binaryType)) {
            $counts['binary']++;
        } elseif ($reason === 'load') {
            $counts['text']++;
        }
        $out['omitted'] = $reason;

        return $out;
    }

    // ---- labels, errors --------------------------------------------------------------

    /** @return array<string, string> */
    private function labels(Rec $rec): array
    {
        $this->identity ??= ($this->identityProvider)();

        return Labels::normalize(array_merge($this->identity, $this->config->labels, $rec->ctx, $rec->lab));
    }

    private function isAttemptError(Rec $rec, mixed $error): bool
    {
        foreach ($rec->attempts as $a) {
            if ($a->hasErr && $a->err === $error) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function wireError(mixed $raw, ?string $phase): ?array
    {
        $serialized = ErrorSerializer::serialize($raw);
        if ($serialized === null) {
            return null;
        }

        $out = ['phase' => $phase] + $serialized;
        if ($this->config->errorDetails !== null) {
            try {
                $details = ($this->config->errorDetails)($raw);
                if ($details !== null) {
                    $out['details'] = $details;
                }
            } catch (\Throwable $e) {
                error_log('[inspector] error_details threw, ignoring: ' . $e->getMessage());
            }
        }

        return $out;
    }

    /** Maps must encode as JSON objects even when empty or when their keys look like list indexes. */
    private static function objectify(array $wire): array
    {
        $wire['labels'] = (object) ($wire['labels'] ?? []);
        foreach ($wire['attempts'] ?? [] as $i => $attempt) {
            if (isset($attempt['request']['headers']) && is_array($attempt['request']['headers'])) {
                $wire['attempts'][$i]['request']['headers'] = (object) $attempt['request']['headers'];
            }
            if (isset($attempt['response']['headers']) && is_array($attempt['response']['headers'])) {
                $wire['attempts'][$i]['response']['headers'] = (object) $attempt['response']['headers'];
            }
        }

        return $wire;
    }
}
