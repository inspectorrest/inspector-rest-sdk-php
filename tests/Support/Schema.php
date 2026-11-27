<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/** Validates ingest batches against the shared JSON Schema (`tests/schema/ingest.schema.json`, a copy of the Node SDK's). */
final class Schema
{
    private const ID = 'https://docs.inspector.rest/schemas/ingest.schema.json';

    public static function path(string $relative = ''): string
    {
        return dirname(__DIR__) . '/schema' . ($relative === '' ? '' : '/' . $relative);
    }

    /** @return list<string> validation errors, empty when valid */
    public static function errors(string|array|object $document, bool $strict = false): array
    {
        $data = is_string($document) ? json_decode($document) : json_decode((string) json_encode($document));
        $schema = json_decode((string) file_get_contents(self::path('ingest.schema.json')));
        if ($strict) {
            $schema = self::strict($schema);
        }

        $validator = new Validator();
        $validator->resolver()->registerRaw($schema, self::ID);
        $result = $validator->validate($data, self::ID);
        if ($result->isValid()) {
            return [];
        }

        $errors = [];
        foreach ((new ErrorFormatter())->format($result->error(), true) as $path => $messages) {
            foreach ((array) $messages as $message) {
                $errors[] = $path . ': ' . $message;
            }
        }

        return $errors;
    }

    /** Same schema with `additionalProperties: false` wherever properties are listed: the SDK must not invent fields. */
    private static function strict(mixed $node): mixed
    {
        if (is_array($node)) {
            return array_map([self::class, 'strict'], $node);
        }
        if (is_object($node)) {
            foreach (get_object_vars($node) as $key => $value) {
                $node->{$key} = self::strict($value);
            }
            if (isset($node->properties) && !isset($node->additionalProperties)) {
                $node->additionalProperties = false;
            }
        }

        return $node;
    }
}
