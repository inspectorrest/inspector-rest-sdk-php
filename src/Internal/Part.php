<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal A binary body that travels as its own multipart part. */
final class Part
{
    public function __construct(
        public readonly string $name,
        public readonly string $contentType,
        public readonly string $data,
    ) {
    }
}
