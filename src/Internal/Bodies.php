<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal Body classification helpers shared with the Node SDK's rules. */
final class Bodies
{
    private const TEXT_TYPES = [
        'application/json', 'application/xml', 'application/javascript', 'application/x-javascript',
        'application/ecmascript', 'application/x-www-form-urlencoded', 'application/graphql', 'application/ndjson',
        'application/x-ndjson', 'application/yaml', 'application/x-yaml', 'application/sql', 'application/xhtml+xml',
    ];

    private const BINARY_TYPES = [
        'application/octet-stream', 'application/pdf', 'application/zip', 'application/gzip', 'application/x-gzip',
        'application/x-tar', 'application/x-7z-compressed', 'application/x-rar-compressed', 'application/zstd',
        'application/wasm', 'application/msword', 'application/vnd.ms-excel', 'application/x-protobuf',
        'application/protobuf', 'application/grpc', 'application/x-bzip2', 'application/vnd.apple.pkpass',
    ];

    /** `true`: binary by content type, `false`: text by content type, `null`: unknown. */
    public static function contentTypeKind(?string $contentType): ?bool
    {
        if ($contentType === null || $contentType === '') {
            return null;
        }
        $type = strtolower(trim(explode(';', $contentType, 2)[0]));
        if ($type === '') {
            return null;
        }
        if (str_starts_with($type, 'text/') || in_array($type, self::TEXT_TYPES, true) || str_ends_with($type, '+json') || str_ends_with($type, '+xml')) {
            return false;
        }
        if (str_starts_with($type, 'image/') && $type !== 'image/svg+xml') {
            return true;
        }
        if (str_starts_with($type, 'audio/') || str_starts_with($type, 'video/') || str_starts_with($type, 'font/')) {
            return true;
        }
        if (in_array($type, self::BINARY_TYPES, true) || str_starts_with($type, 'application/vnd.openxmlformats') || str_ends_with($type, '+zip')) {
            return true;
        }

        return null;
    }

    public static function isValidUtf8(string $bytes): bool
    {
        return $bytes === '' || preg_match('//u', $bytes) === 1;
    }

    /** Cuts `$bytes` to at most `$max` bytes without splitting a UTF-8 character. */
    public static function utf8Cut(string $bytes, int $max): string
    {
        $length = strlen($bytes);
        if ($length <= $max) {
            return $bytes;
        }
        $end = $max;
        // A continuation byte (10xxxxxx) at the cut position means the cut would split a character.
        while ($end > 0 && (ord($bytes[$end]) & 0xC0) === 0x80) {
            $end--;
        }

        return substr($bytes, 0, $end);
    }

    /** Drops an incomplete multi-byte sequence at the end of a prefix that was cut at an arbitrary byte. */
    public static function utf8TrimIncompleteTail(string $bytes): string
    {
        $length = strlen($bytes);
        for ($back = 1; $back <= 3 && $back <= $length; $back++) {
            $byte = ord($bytes[$length - $back]);
            if (($byte & 0xC0) === 0x80) {
                continue; // continuation byte, keep looking for its lead byte
            }
            $needed = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : ($byte >= 0xC0 ? 2 : 1));

            return $needed > $back ? substr($bytes, 0, $length - $back) : $bytes;
        }

        return $bytes;
    }

    /**
     * @param array<string, mixed>|null $headers
     */
    public static function headerGet(?array $headers, string $name): ?string
    {
        if ($headers === null) {
            return null;
        }
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return $value === null || $value === false ? null : (string) $value;
            }
        }

        return null;
    }

    /** `*` wildcard pattern, case-insensitive, anchored. */
    public static function patternToRegex(string $pattern): string
    {
        $parts = array_map(static fn (string $part): string => preg_quote($part, '~'), explode('*', $pattern));

        return '~^' . implode('.*', $parts) . '$~i';
    }
}
