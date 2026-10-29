<?php

declare(strict_types=1);

namespace InspectorRest;

/**
 * Small key-value store for the state that has to outlive one PHP request: circuit breaker,
 * quota pause, dropped counters. `ApcuStore` shares it between all workers of a pool;
 * `MemoryStore` keeps it inside the current process.
 */
interface Store
{
    public function get(string $key): mixed;

    /** @param int $ttl seconds */
    public function set(string $key, mixed $value, int $ttl): void;

    /** Stores the value only when the key does not exist (or expired). Returns whether it was stored. */
    public function add(string $key, mixed $value, int $ttl): bool;

    /** Adds `$by` (may be negative) to an integer key and returns the new value. */
    public function increment(string $key, int $by, int $ttl): int;

    public function delete(string $key): void;
}
