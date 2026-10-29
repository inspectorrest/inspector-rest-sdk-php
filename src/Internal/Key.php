<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal Ingest key `irk_<org-slug>_<secret>` -> API origin. */
final class Key
{
    public const API_HOST_SUFFIX = 'api.inspector.rest';

    public static function orgSlug(string $key): ?string
    {
        return preg_match('/^irk_([a-z0-9](?:[a-z0-9-]*[a-z0-9])?)_(.+)$/Ds', $key, $m) === 1 ? $m[1] : null;
    }

    /**
     * `server_url` (local development) wins; otherwise the origin is derived from the key.
     * Returns null for a key that is not an ingest key; throws for an unusable `server_url`.
     */
    public static function origin(string $key, ?string $serverUrl): ?string
    {
        if ($serverUrl !== null && $serverUrl !== '') {
            $parts = parse_url($serverUrl);
            if (!is_array($parts) || !isset($parts['host']) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
                throw new \InvalidArgumentException('server_url is not a http(s) URL: ' . $serverUrl);
            }
            $host = str_contains($parts['host'], ':') ? '[' . $parts['host'] . ']' : $parts['host'];

            return $parts['scheme'] . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }

        $slug = self::orgSlug($key);

        return $slug === null ? null : 'https://' . $slug . '.' . self::API_HOST_SUFFIX;
    }
}
