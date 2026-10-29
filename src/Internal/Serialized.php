<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal A record turned into its wire JSON. */
final class Serialized
{
    /** @param list<Part> $parts */
    public function __construct(
        public readonly string $json,
        public readonly array $parts,
        public readonly int $droppedText,
        public readonly int $droppedBinary,
    ) {
    }

    public function bytes(): int
    {
        $bytes = strlen($this->json);
        foreach ($this->parts as $part) {
            $bytes += strlen($part->data);
        }

        return $bytes;
    }
}
