<?php

declare(strict_types=1);

namespace InspectorRest\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A PHP request that exhausts `memory_limit` dies with a fatal error that no `catch` can stop, so the
 * SDK must stay inside the limit by itself. Every scenario runs in a child process with a 64 MB limit.
 */
final class MemoryTest extends TestCase
{
    private const LIMIT_MB = 64;

    /** @return array<string, mixed> */
    private function scenario(string $name): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=' . self::LIMIT_MB . 'M', '-d', 'display_errors=1', __DIR__ . '/Support/memory_child.php', $name],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);

        $this->assertSame(0, $code, "scenario $name died: " . $out . $err);
        $result = json_decode($out, true);
        $this->assertIsArray($result, "scenario $name printed: $out");
        $this->assertLessThan(self::LIMIT_MB * 1048576 * 0.9, $result['peak'], 'peak memory');

        return $result;
    }

    public function testHugeTextResponseWithoutALimitIsCutToWhatMemoryAllows(): void
    {
        $result = $this->scenario('huge_text_response');

        $body = $result['record']['attempts'][0]['response']['body'];
        $this->assertSame('utf8', $body['encoding']);
        $this->assertTrue($body['truncated']);
        $this->assertSame(300 * 1048576, $body['size'], 'the original size is kept');
        $this->assertGreaterThan(0, strlen($body['text']));
        $this->assertLessThan(16 * 1048576 + 1, strlen($body['text']));
        $this->assertLessThan(16 * 1048576 + 2, $result['bytesRead']);
    }

    public function testHugeFileBackedResponseIsNotLoaded(): void
    {
        $result = $this->scenario('huge_file_response');

        $body = $result['record']['attempts'][0]['response']['body'];
        $this->assertTrue($body['truncated']);
        $this->assertSame(150 * 1048576, $body['size']);
    }

    public function testNothingIsReadWhenBodyCaptureIsOff(): void
    {
        $result = $this->scenario('huge_response_capture_never');

        $this->assertSame(0, $result['bytesRead']);
        $this->assertNull($result['record']['attempts'][0]['request']['body']);
    }

    public function testMaxBodyBytesLimitsTheRead(): void
    {
        $result = $this->scenario('huge_response_max_body_bytes');

        $this->assertLessThanOrEqual(1025, $result['bytesRead']);
        $body = $result['record']['attempts'][0]['response']['body'];
        $this->assertSame(1024, strlen($body['text']));
        $this->assertTrue($body['truncated']);
    }

    public function testHugeBinaryResponsesAreNotReadOrUploaded(): void
    {
        $uploaded = $this->scenario('huge_binary_response');
        $this->assertSame(0, $uploaded['bytesRead']);
        $this->assertSame('too_large', $uploaded['record']['attempts'][0]['response']['body']['omitted']);
        $this->assertSame(1, $uploaded['dropped']['binary_bodies']);

        $off = $this->scenario('huge_binary_capture_off');
        $this->assertSame(0, $off['bytesRead']);
        $this->assertSame('binary', $off['record']['attempts'][0]['response']['body']['omitted']);
    }

    public function testHugeBodyOfUnknownTypeWithRedactionStaysInsideTheLimit(): void
    {
        $result = $this->scenario('huge_unknown_type_with_redaction');

        $this->assertLessThan(16 * 1048576 + 2, $result['bytesRead']);
    }

    public function testHugeRequestBodyStaysInsideTheLimit(): void
    {
        $result = $this->scenario('huge_request_body');

        $body = $result['record']['attempts'][0]['request']['body'];
        $this->assertTrue($body['truncated']);
        $this->assertSame(300 * 1048576, $body['size']);
    }

    public function testAFloodOfLargeRecordsIsBoundedByTheQueue(): void
    {
        $result = $this->scenario('queue_flood');

        $this->assertLessThan(3000, $result['records']);
        $this->assertGreaterThan(0, $result['records']);
        $this->assertGreaterThan(0, $result['dropped']['records']);
    }
}
