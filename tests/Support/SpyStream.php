<?php

declare(strict_types=1);

namespace InspectorRest\Tests\Support;

use Psr\Http\Message\StreamInterface;

/** A string stream that counts reads, optionally non-seekable or of a pretended huge size. */
final class SpyStream implements StreamInterface
{
    public int $reads = 0;
    public int $bytesRead = 0;
    private int $position = 0;

    public function __construct(
        private readonly string $data,
        private readonly bool $seekable = true,
        private readonly ?int $pretendSize = null,
        private readonly ?int $repeatTo = null,
    ) {
    }

    public function __toString(): string
    {
        return $this->data;
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return $this->repeatTo ?? $this->pretendSize ?? strlen($this->data);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= $this->getSize();
    }

    public function isSeekable(): bool
    {
        return $this->seekable;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->position = $offset;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('read only');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        $this->reads++;
        $size = $this->getSize();
        $length = min($length, $size - $this->position);
        if ($length <= 0) {
            return '';
        }
        if ($this->repeatTo !== null) {
            // A body of $repeatTo bytes generated on the fly (nothing is allocated for it).
            $chunk = str_repeat($this->data === '' ? 'x' : $this->data, intdiv($length, max(1, strlen($this->data))) + 1);
            $chunk = substr($chunk, 0, $length);
        } else {
            $chunk = substr($this->data, $this->position, $length);
        }
        $this->position += strlen($chunk);
        $this->bytesRead += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $out .= $this->read(8192);
        }

        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
