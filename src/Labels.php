<?php

declare(strict_types=1);

namespace Sqaft\InspectorSdk;

/**
 * İstek bazlı label'ları (key-value) çağrı ağacı boyunca taşıyan senkron bağlam
 * (Node tarafındaki `with_labels` / `current_labels` karşılığı). İç içe `with`'te aynı
 * key için içteki (daha yakın) kazanır.
 */
final class Labels
{
    /** @var array<int, array<string, mixed>> */
    private static array $stack = [];

    /**
     * @param array<string, mixed> $labels
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function with(array $labels, callable $fn): mixed
    {
        self::$stack[] = array_merge(self::current(), $labels);

        try {
            return $fn();
        } finally {
            array_pop(self::$stack);
        }
    }

    /** @return array<string, mixed> */
    public static function current(): array
    {
        return self::$stack === [] ? [] : self::$stack[array_key_last(self::$stack)];
    }

    /**
     * Boş/null değerleri düşürür, kalan her şeyi string'e çevirir (Node `normalize_labels`).
     *
     * @param array<string|int, mixed> $source
     * @return array<string, string>
     */
    public static function normalize(array $source): array
    {
        $out = [];
        foreach ($source as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $out[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $out;
    }
}
