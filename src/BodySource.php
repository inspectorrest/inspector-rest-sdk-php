<?php

declare(strict_types=1);

namespace InspectorRest;

use Psr\Http\Message\StreamInterface;

/**
 * A request or response body that has not been read yet. Adapters hand the stream to the
 * inspector instead of reading it: the inspector reads (a bounded prefix of) it only when the
 * body is going to be recorded, so nothing is read when body capture is off.
 */
final class BodySource
{
    public function __construct(private readonly StreamInterface $stream)
    {
    }

    /** Size in bytes, or null when the stream does not know it. */
    public function size(): ?int
    {
        try {
            return $this->stream->getSize();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Only seekable, readable streams can be read without consuming them. */
    public function readable(): bool
    {
        try {
            return $this->stream->isSeekable() && $this->stream->isReadable();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Reads at most `$limit + 1` bytes from the start and restores the stream position.
     *
     * @return array{0: string, 1: bool}|null [data of at most $limit bytes, whether the body is longer]; null when unreadable
     */
    public function read(int $limit): ?array
    {
        if (!$this->readable()) {
            return null;
        }

        try {
            $position = $this->stream->tell();
            $this->stream->seek(0);
            $want = $limit + 1;
            $chunks = [];
            $have = 0;
            while ($have < $want && !$this->stream->eof()) {
                $chunk = $this->stream->read(min(262144, $want - $have));
                if ($chunk === '') {
                    break;
                }
                $chunks[] = $chunk;
                $have += strlen($chunk);
            }
            $this->stream->seek($position);
        } catch (\Throwable) {
            return null;
        }

        $data = count($chunks) === 1 ? $chunks[0] : implode('', $chunks);
        if ($have > $limit) {
            return [substr($data, 0, $limit), true];
        }

        return [$data, false];
    }
}
