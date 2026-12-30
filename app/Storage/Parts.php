<?php

declare(strict_types=1);

namespace App\Storage;

/** How a file is cut for a multipart upload: equal parts, except the last, as R2 requires. */
final readonly class Parts
{
    /** Files up to this size go up in one PUT. */
    public const SINGLE_BYTES = 100_000_000;

    /** R2 takes 10,000 parts; fewer keep the completion request small (see server.max_body). */
    public const MOST = 1000;

    private const MIB = 1024 ** 2;

    public int $count;

    /** @param int $size Bytes of every part but the last. */
    public function __construct(public int $fileSize, public int $size)
    {
        $this->count = intdiv($fileSize + $size - 1, $size);
    }

    /** Null when the file is small enough for a single PUT. */
    public static function for(int $fileSize): ?self
    {
        if ($fileSize <= self::SINGLE_BYTES) {
            return null;
        }
        // Small parts lose little when one fails; large ones keep the number of requests down.
        $size = 16 * self::MIB;
        while ($size < 64 * self::MIB && $fileSize > 200 * $size) {
            $size *= 2;
        }
        while ($fileSize > self::MOST * $size) {
            $size *= 2;
        }
        return new self($fileSize, $size);
    }

    /** @param int $number Starting at 1. */
    public function length(int $number): int
    {
        if ($number < 1 || $number > $this->count) {
            throw new \OutOfRangeException('The file has no such part.');
        }
        return $number < $this->count ? $this->size : $this->fileSize - ($this->count - 1) * $this->size;
    }
}
