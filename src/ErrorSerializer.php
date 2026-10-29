<?php

declare(strict_types=1);

namespace InspectorRest;

/** Turns a thrown value into the wire error object (`name`, `message`, `code`, `stack`, `status`, `cause`). */
final class ErrorSerializer
{
    private const MAX_DEPTH = 5;
    private const MAX_STACK_BYTES = 8192;

    /** @return array<string, mixed>|null */
    public static function serialize(mixed $error): ?array
    {
        return self::walk($error, 0, []);
    }

    /**
     * @param array<int, true> $seen
     * @return array<string, mixed>|null
     */
    private static function walk(mixed $error, int $depth, array $seen): ?array
    {
        if ($error === null) {
            return null;
        }

        if ($error instanceof \Throwable) {
            $id = spl_object_id($error);
            if (isset($seen[$id])) {
                return ['message' => '[circular]'];
            }
            $seen[$id] = true;

            $isHttp = $error instanceof HttpError;
            $out = [
                'name' => $isHttp ? 'HttpError' : $error::class,
                'message' => $error->getMessage(),
            ];

            $code = $error->getCode();
            if (is_string($code) ? $code !== '' : $code !== 0) {
                $out['code'] = $code;
            }
            if ($isHttp) {
                $out['status'] = $error->status;
            } else {
                $stack = $error->getTraceAsString();
                $out['stack'] = strlen($stack) > self::MAX_STACK_BYTES ? substr($stack, 0, self::MAX_STACK_BYTES) : $stack;
            }

            $previous = $error->getPrevious();
            if ($previous !== null && $depth < self::MAX_DEPTH) {
                $cause = self::walk($previous, $depth + 1, $seen);
                if ($cause !== null) {
                    $out['cause'] = $cause;
                }
            }

            return $out;
        }

        if (is_scalar($error) || $error instanceof \Stringable) {
            return ['message' => (string) $error];
        }

        $json = json_encode($error, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return ['message' => $json === false ? '[unserializable]' : $json];
    }
}
