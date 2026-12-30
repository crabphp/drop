<?php

declare(strict_types=1);

namespace App\Storage;

interface Objects
{
    /** @return array{url: string, headers: array<string, string>} */
    public function upload(string $key, int $size, int $until): array;

    /** Begins an upload in parts and returns its ID at the storage service. */
    public function startParts(string $key): string;

    /** A URL that takes exactly this part, with exactly this many bytes. */
    public function part(string $key, string $uploadId, int $number, int $size, int $until): string;

    /**
     * Joins all parts into the object. False when the service does not have the upload or a part with that ETag.
     *
     * @param list<string> $etags Of every part in order, without quotes.
     */
    public function finishParts(string $key, string $uploadId, array $etags): bool;

    /** Drops the upload and the parts stored so far. Idempotent. */
    public function abortParts(string $key, string $uploadId): void;

    /** Returns the object size, or null when it does not exist. */
    public function size(string $key): ?int;

    public function download(string $key, string $filename, int $until): string;

    /** Idempotent, including for a key that never finished uploading. */
    public function delete(string $key): void;
}
