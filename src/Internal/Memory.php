<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/**
 * @internal PHP has a hard `memory_limit`: running into it is a fatal error that no `catch`
 * can stop. Everything the SDK keeps or reads is sized against what is left.
 */
final class Memory
{
    private const MIB = 1048576;

    /** Largest body the SDK reads into memory, whatever the configuration says. */
    private const MAX_BODY = 16 * self::MIB;

    /** Below this much free memory no body is read at all. */
    private const MIN_FREE = 2 * self::MIB;

    public static function limit(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return PHP_INT_MAX;
        }
        $number = (int) $raw;
        $unit = strtolower(substr($raw, -1));
        $number *= match ($unit) {
            'g' => 1024 * self::MIB,
            'm' => self::MIB,
            'k' => 1024,
            default => 1,
        };

        return $number > 0 ? $number : PHP_INT_MAX;
    }

    /** Bytes that can still be allocated (a large number when the limit is off). */
    public static function free(): int
    {
        $limit = self::limit();

        return $limit === PHP_INT_MAX ? PHP_INT_MAX : max(0, $limit - memory_get_usage(true));
    }

    /**
     * Upper bound for one body read into memory: 1/32 of what is free, at most 16 MiB. A body is
     * copied a few times on its way out (JSON text, which can be six times larger for control
     * characters, the joined batch, the compressed batch), hence the small share.
     * 0 when memory is nearly exhausted (bodies are skipped).
     */
    public static function bodyBudget(): int
    {
        $free = self::free();
        if ($free < self::MIN_FREE) {
            return 0;
        }

        return (int) min(self::MAX_BODY, intdiv($free, 32));
    }

    /** Largest text the serializer encodes into JSON right now (re-checked when the batch is built, memory may have shrunk since the read). */
    public static function textBudget(): int
    {
        return max(65536, (int) min(self::MAX_BODY, intdiv(self::free(), 20)));
    }

    /** A queue bound that leaves memory for the application: at most a quarter of what is free. */
    public static function queueBound(int $configured): int
    {
        $free = self::free();

        return $free === PHP_INT_MAX ? $configured : min($configured, max(self::MIB, intdiv($free, 4)));
    }
}
