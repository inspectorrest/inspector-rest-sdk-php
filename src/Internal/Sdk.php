<?php

declare(strict_types=1);

namespace InspectorRest\Internal;

/** @internal */
final class Sdk
{
    public const NAME = 'inspector-rest-sdk-php';
    public const VERSION = '0.0.1';

    public const INGEST_PATH = '/api/ingest';
    public const KEY_HEADER = 'x-inspector-key';
    public const BATCH_PART_NAME = 'batch';
    public const QUOTA_EXCEEDED_CODE = 'quota_exceeded';
    public const SUSPENDED_CODE = 'organization_suspended';
}
