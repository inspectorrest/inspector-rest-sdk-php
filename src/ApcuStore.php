<?php

declare(strict_types=1);

namespace InspectorRest;

/** `Store` backed by APCu: shared by every PHP-FPM worker of the pool. */
final class ApcuStore implements Store
{
    public static function available(): bool
    {
        if (!function_exists('apcu_fetch') || !function_exists('apcu_add')) {
            return false;
        }
        $enabled = filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN);
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return $enabled && filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN);
        }

        return $enabled;
    }

    public function get(string $key): mixed
    {
        $value = apcu_fetch($key, $success);

        return $success ? $value : null;
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        apcu_store($key, $value, max(1, $ttl));
    }

    public function add(string $key, mixed $value, int $ttl): bool
    {
        return apcu_add($key, $value, max(1, $ttl));
    }

    public function increment(string $key, int $by, int $ttl): int
    {
        // apcu_add is a no-op when the key exists; it creates the counter with a TTL otherwise.
        apcu_add($key, 0, max(1, $ttl));
        $result = $by >= 0 ? apcu_inc($key, $by) : apcu_dec($key, -$by);

        return is_int($result) ? $result : 0;
    }

    public function delete(string $key): void
    {
        apcu_delete($key);
    }
}
