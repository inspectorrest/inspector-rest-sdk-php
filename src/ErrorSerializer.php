<?php

declare(strict_types=1);

namespace Sqaft\InspectorSdk;

final class ErrorSerializer
{
    /** @return array<string, mixed>|null */
    public static function serialize(mixed $error): ?array
    {
        if ($error === null) {
            return null;
        }

        if ($error instanceof \Throwable) {
            return [
                'name' => $error::class,
                'message' => $error->getMessage(),
                'code' => $error->getCode() === 0 ? null : $error->getCode(),
                'stack' => $error->getTraceAsString(),
            ];
        }

        return ['message' => is_scalar($error) ? (string) $error : json_encode($error)];
    }
}
