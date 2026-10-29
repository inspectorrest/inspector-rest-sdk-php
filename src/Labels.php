<?php

declare(strict_types=1);

namespace InspectorRest;

/**
 * Carries request labels (key-value pairs) through a call tree: a synchronous context
 * (`with_labels` in the Node SDK). With nested `with` calls the inner (closer) value wins for
 * a key. Requests pick the context up when they start, so labels also apply to requests whose
 * promises settle later.
 */
final class Labels
{
    /** @var array<int, array<string, mixed>> */
    private static array $stack = [];

    /**
     * Runs `$fn`; requests started inside carry `$labels`.
     *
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
     * Reduces labels to string => string: empty and unconvertible values (arrays, objects
     * without `__toString`) are dropped, booleans become `true` / `false`, the rest is cast to a string.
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
            if (is_bool($value)) {
                $out[(string) $key] = $value ? 'true' : 'false';
            } elseif (is_scalar($value) || $value instanceof \Stringable) {
                $string = (string) $value;
                if ($string !== '') {
                    $out[(string) $key] = $string;
                }
            }
        }

        return $out;
    }
}
