<?php

declare(strict_types=1);

namespace InspectorRest;

/** Process-local `Store`. */
final class MemoryStore implements Store
{
    /** @var array<string, array{0: mixed, 1: float}> */
    private array $items = [];

    private static ?self $shared = null;

    /** @param (callable(): float)|null $clock seconds, defaults to `microtime(true)` */
    public function __construct(private $clock = null)
    {
    }

    /** One store per process, used when APCu is not available. */
    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    public function get(string $key): mixed
    {
        $item = $this->items[$key] ?? null;
        if ($item === null) {
            return null;
        }
        if ($item[1] <= $this->now()) {
            unset($this->items[$key]);

            return null;
        }

        return $item[0];
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $this->items[$key] = [$value, $this->now() + max(1, $ttl)];
    }

    public function add(string $key, mixed $value, int $ttl): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }
        $this->set($key, $value, $ttl);

        return true;
    }

    public function increment(string $key, int $by, int $ttl): int
    {
        $current = $this->get($key);
        $next = (is_int($current) ? $current : 0) + $by;
        $this->set($key, $next, $ttl);

        return $next;
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    private function now(): float
    {
        return $this->clock === null ? microtime(true) : (float) ($this->clock)();
    }
}
