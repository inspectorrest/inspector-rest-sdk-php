<?php

declare(strict_types=1);

namespace InspectorRest;

/**
 * Default sender: ext-curl with hard connect and total timeouts. The handle is reused, so a
 * long-running process keeps its connection alive between batches.
 */
final class CurlSender implements Sender
{
    private ?\CurlHandle $handle = null;

    public function send(string $url, array $headers, string $body, int $connectTimeoutMs, int $timeoutMs): SendResult
    {
        try {
            if ($this->handle === null) {
                $handle = curl_init();
                if ($handle === false) {
                    return SendResult::failure('curl_init failed');
                }
                $this->handle = $handle;
            } else {
                curl_reset($this->handle);
            }

            $lines = ['Expect:'];
            foreach ($headers as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }

            $retryAfter = null;
            curl_setopt_array($this->handle, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT_MS => max(1, $connectTimeoutMs),
                CURLOPT_TIMEOUT_MS => max(1, $timeoutMs),
                // Without this libcurl uses signals for timeouts, which breaks sub-second limits.
                CURLOPT_NOSIGNAL => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                    if (stripos($line, 'retry-after:') === 0) {
                        $retryAfter = trim(substr($line, 12));
                    }

                    return strlen($line);
                },
            ]);

            $response = curl_exec($this->handle);
            if ($response === false) {
                return SendResult::failure(curl_error($this->handle) ?: 'curl error ' . curl_errno($this->handle));
            }

            return new SendResult((int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE), is_string($response) ? $response : '', $retryAfter);
        } catch (\Throwable $e) {
            return SendResult::failure($e->getMessage());
        }
    }
}
