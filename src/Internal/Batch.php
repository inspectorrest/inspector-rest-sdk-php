<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal A serialized batch, kept as is while it is re-sent (same `batch_id`). */
final class Batch
{
    public int $failures = 0;

    /** Do not re-send before this time (epoch seconds). */
    public float $readyAt = 0.0;

    /**
     * @param list<Serialized> $entries
     * @param array{records: int, text_bodies: int, binary_bodies: int} $dropped
     */
    public function __construct(
        public readonly int $seq,
        public readonly string $batchId,
        public array $dropped,
        public array $entries,
    ) {
    }

    public function recordCount(): int
    {
        return count($this->entries);
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach ($this->entries as $entry) {
            $bytes += $entry->bytes();
        }

        return $bytes;
    }
}
