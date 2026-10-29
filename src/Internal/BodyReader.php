<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

use InspectorRest\BodySource;

/**
 * @internal Turns the `BodySource` streams of a settled request into `Captured` bodies. This is
 * the only place a stream is read: bounded by the configuration and by the memory that is
 * left, and never when the body is not going to be recorded.
 */
final class BodyReader
{
    private const REDACT_READ_CAP = 8 * Config::MIB;

    public static function materialize(Rec $rec, Config $config): void
    {
        foreach ($rec->attempts as $a) {
            if ($a->reqBody instanceof BodySource) {
                $a->reqBody = self::capture($a->reqBody, Bodies::headerGet($a->reqHeaders, 'content-type'), $config);
            }
            if ($a->resBody instanceof BodySource) {
                $a->resBody = self::capture($a->resBody, Bodies::headerGet($a->resHeaders, 'content-type'), $config);
            }
        }
    }

    public static function capture(BodySource $source, ?string $contentType, Config $config): ?Captured
    {
        $size = $source->size();
        if ($size === 0) {
            return null;
        }
        if (!$source->readable()) {
            return new Captured(null, $size, false, 'stream');
        }

        $budget = Memory::bodyBudget();
        if ($budget === 0) {
            return new Captured(null, $size, false, 'load');
        }

        $binaryLimit = min($config->maxBinaryBytes, $budget);
        // Redaction needs the whole JSON document; the cut at `max_body_bytes` is applied afterwards.
        $textLimit = $config->redactFields !== []
            ? min($budget, self::REDACT_READ_CAP)
            : min($config->maxBodyBytes ?? $budget, $budget);

        $kind = Bodies::contentTypeKind($contentType);
        if ($kind === true) {
            if (!$config->captureBinary) {
                return new Captured(null, $size, false, 'binary');
            }
            if ($size !== null && $size > $binaryLimit) {
                return new Captured(null, $size, false, 'too_large');
            }
            $limit = $binaryLimit;
        } elseif ($kind === false) {
            $limit = $textLimit;
        } else {
            $limit = max($textLimit, $config->captureBinary ? $binaryLimit : 0);
        }

        $read = $source->read($limit);
        if ($read === null) {
            return new Captured(null, $size, false, 'stream');
        }
        [$data, $cut] = $read;
        if ($kind === true && $cut) {
            return new Captured(null, $size, false, 'too_large');
        }

        return new Captured($data, $size ?? ($cut ? null : strlen($data)), $cut);
    }
}
