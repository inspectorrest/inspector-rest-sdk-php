<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal Replaces the values of configured header and field names with `[redacted]`. */
final class Redactor
{
    public const REDACTED = '[redacted]';

    /** Bodies above this size are recorded unredacted-by-field only if they are smaller; larger ones are not parsed. */
    private const MAX_PARSE_BYTES = 8 * 1048576;

    /**
     * @param array<string, true> $redact lower-case header names
     * @param array<string, mixed>|null $headers
     * @return array<string, string|list<string>>
     */
    public static function headers(?array $headers, array $redact): array
    {
        $out = [];
        foreach ($headers ?? [] as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }
            $key = strtolower((string) $name);
            if (isset($redact[$key])) {
                $out[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $values = array_map('strval', array_values($value));
                $out[$key] = $key === 'set-cookie' ? $values : (count($values) === 1 ? $values[0] : implode(', ', $values));
            } else {
                $out[$key] = $key === 'set-cookie' ? [(string) $value] : (string) $value;
            }
        }

        return $out;
    }

    /** @param array<string, true> $fields lower-case field names */
    public static function url(string $url, array $fields): string
    {
        if ($fields === []) {
            return $url;
        }
        $query = strpos($url, '?');
        if ($query === false) {
            return $url;
        }
        $hash = strpos($url, '#', $query);
        $head = substr($url, 0, $query + 1);
        $tail = $hash === false ? '' : substr($url, $hash);
        $qs = $hash === false ? substr($url, $query + 1) : substr($url, $query + 1, $hash - $query - 1);

        $pairs = explode('&', $qs);
        foreach ($pairs as $i => $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;
            }
            $name = substr($pair, 0, $eq);
            if (isset($fields[strtolower(rawurldecode(str_replace('+', ' ', $name)))])) {
                $pairs[$i] = $name . '=' . self::REDACTED;
            }
        }

        return $head . implode('&', $pairs) . $tail;
    }

    /** @param array<string, true> $fields lower-case field names */
    public static function text(string $text, ?string $contentType, array $fields): string
    {
        if ($fields === [] || strlen($text) > self::MAX_PARSE_BYTES) {
            return $text;
        }
        $type = strtolower($contentType ?? '');

        if (str_contains($type, 'x-www-form-urlencoded')) {
            return substr(self::url('?' . $text, $fields), 1);
        }

        if (str_contains($type, 'json') || preg_match('/^\s*[{\[]/', $text) === 1) {
            $decoded = json_decode($text, false, 512, JSON_BIGINT_AS_STRING);
            if (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded))) {
                $encoded = json_encode(self::value($decoded, $fields, 0), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
                if (is_string($encoded)) {
                    return $encoded;
                }
            }
            // Not valid JSON (or not parseable): replace `"field": "value"` pairs textually.
            foreach (array_keys($fields) as $field) {
                $replaced = preg_replace(
                    '/("' . preg_quote((string) $field, '/') . '"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i',
                    '$1"' . self::REDACTED . '"',
                    $text,
                );
                $text = $replaced ?? $text;
            }
        }

        return $text;
    }

    /** @param array<string, true> $fields */
    private static function value(mixed $value, array $fields, int $depth): mixed
    {
        if ($depth > 32) {
            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $i => $item) {
                $value[$i] = self::value($item, $fields, $depth + 1);
            }

            return $value;
        }
        if (is_object($value)) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = isset($fields[strtolower((string) $key)]) ? self::REDACTED : self::value($item, $fields, $depth + 1);
            }

            return $value;
        }

        return $value;
    }
}
