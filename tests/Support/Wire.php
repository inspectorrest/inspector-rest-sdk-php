<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

/** Decodes what the SDK posted: Content-Encoding, JSON or multipart. */
final class Wire
{
    /**
     * @param array{headers: array<string, string>, body: string} $call
     * @return array{envelope: array<string, mixed>, json: string, parts: array<string, array{type: string, data: string}>, contentType: string, encoding: ?string}
     */
    public static function decode(array $call): array
    {
        $headers = array_change_key_case($call['headers'], CASE_LOWER);
        $encoding = $headers['content-encoding'] ?? null;
        $body = $call['body'];

        if ($encoding === 'gzip') {
            $body = (string) gzdecode($body);
        } elseif ($encoding === 'zstd') {
            $body = (string) zstd_uncompress($body);
        } elseif ($encoding !== null) {
            throw new \RuntimeException('unknown content-encoding ' . $encoding);
        }

        $contentType = $headers['content-type'] ?? '';
        $parts = [];
        if (str_starts_with($contentType, 'multipart/form-data')) {
            $parts = self::multipart($body, $contentType);
            if (!isset($parts['batch'])) {
                throw new \RuntimeException('multipart without batch part');
            }
            $json = $parts['batch']['data'];
            unset($parts['batch']);
        } else {
            $json = $body;
        }

        $envelope = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return ['envelope' => $envelope, 'json' => $json, 'parts' => $parts, 'contentType' => $contentType, 'encoding' => $encoding];
    }

    /** @return array<string, array{type: string, data: string}> */
    public static function multipart(string $body, string $contentType): array
    {
        if (preg_match('/boundary=(.+)$/', $contentType, $m) !== 1) {
            throw new \RuntimeException('no boundary');
        }
        $boundary = '--' . $m[1];
        $chunks = explode($boundary, $body);
        array_shift($chunks);

        $parts = [];
        foreach ($chunks as $chunk) {
            if (str_starts_with($chunk, '--')) {
                break;
            }
            $chunk = substr($chunk, 2); // the CRLF after the boundary
            [$head, $data] = explode("\r\n\r\n", $chunk, 2);
            $data = substr($data, 0, -2); // the CRLF before the next boundary
            preg_match('/name="([^"]+)"/i', $head, $name);
            preg_match('/content-type: ([^\r\n]+)/i', $head, $type);
            $parts[$name[1]] = ['type' => $type[1] ?? '', 'data' => $data];
        }

        return $parts;
    }
}
