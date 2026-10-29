<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/**
 * @internal A body that was read from a stream when its request settled (or the reason it was not).
 * `data` is at most the first `limit` bytes of the body; `cut` says the body is longer.
 */
final class Captured
{
    public function __construct(
        public readonly ?string $data,
        public readonly ?int $size,
        public readonly bool $cut = false,
        /** 'binary' | 'load' | 'too_large' | 'stream' when no content was read */
        public readonly ?string $omit = null,
    ) {
    }

    public function approxSize(): int
    {
        return $this->data === null ? 64 : strlen($this->data) + 64;
    }
}
