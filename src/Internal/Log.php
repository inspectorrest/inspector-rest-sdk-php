<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

use InspectorRest\ApcuStore;
use InspectorRest\MemoryStore;
use InspectorRest\Store;

/** @internal Rate-limited `error_log` for problems the SDK swallows (at most once a minute per key). */
final class Log
{
    public static function warn(string $key, string $message, ?Store $store = null): void
    {
        try {
            $store ??= ApcuStore::available() ? new ApcuStore() : MemoryStore::shared();
            if ($store->add('inspector_rest:log:' . $key, 1, 60)) {
                error_log('[inspector] ' . $message);
            }
        } catch (\Throwable) {
            // logging must never fail a request
        }
    }
}
