<?php

declare(strict_types=1);

namespace Tests;

use App\Storage\Objects;

final class FakeObjects implements Objects
{
    /** @var array<string, int> */
    public array $files = [];
    /** @var list<string> */
    public array $deleted = [];
    /** @var list<array{key: string, filename: string, until: int}> */
    public array $downloads = [];
    /** Uploads in parts under way. @var array<string, array{key: string, parts: array<int, array{size: int, etag: string}>}> */
    public array $uploads = [];
    /** @var list<string> */
    public array $aborted = [];
    /** URLs handed out for parts. @var array<string, array{upload: string, number: int, size: int, until: int}> */
    public array $partUrls = [];
    public bool $failAbort = false;
    public ?\Closure $onFinish = null;
    public bool $failDelete = false;
    public bool $failUpload = false;
    public ?\Closure $onSize = null;

    public function upload(string $key, int $size, int $until): array
    {
        if ($this->failUpload) {
            throw new \RuntimeException('Storage unavailable.');
        }
        return ['url' => 'https://example.r2.cloudflarestorage.com/drop/' . $key, 'headers' => ['Content-Type' => 'application/octet-stream', 'If-None-Match' => '*']];
    }

    public function startParts(string $key): string
    {
        if ($this->failUpload) {
            throw new \RuntimeException('Storage unavailable.');
        }
        $id = 'upload-' . bin2hex(random_bytes(8));
        $this->uploads[$id] = ['key' => $key, 'parts' => []];
        return $id;
    }

    public function part(string $key, string $uploadId, int $number, int $size, int $until): string
    {
        $url = 'https://example.r2.cloudflarestorage.com/drop/' . $key . '?partNumber=' . $number . '&uploadId=' . $uploadId . '&until=' . $until;
        $this->partUrls[$url] = ['upload' => $uploadId, 'number' => $number, 'size' => $size, 'until' => $until];
        return $url;
    }

    /** What the browser does with such a URL. Returns the ETag, or null when R2 would refuse. */
    public function putPart(string $url, int $size, int $now): ?string
    {
        $signed = $this->partUrls[$url] ?? null;
        if ($signed === null || $signed['size'] !== $size || $signed['until'] <= $now || !isset($this->uploads[$signed['upload']])) {
            return null;
        }
        $etag = md5($signed['upload'] . $signed['number'] . $size);
        $this->uploads[$signed['upload']]['parts'][$signed['number']] = ['size' => $size, 'etag' => $etag];
        return $etag;
    }

    public function finishParts(string $key, string $uploadId, array $etags): bool
    {
        $upload = $this->uploads[$uploadId] ?? null;
        if ($upload === null || $upload['key'] !== $key) {
            return false;
        }
        $size = 0;
        foreach ($etags as $index => $etag) {
            $part = $upload['parts'][$index + 1] ?? null;
            if ($part === null || $part['etag'] !== $etag) {
                return false;
            }
            $size += $part['size'];
        }
        unset($this->uploads[$uploadId]);
        if ($this->onFinish !== null) {
            ($this->onFinish)();
        }
        $this->files[$key] = $size;
        return true;
    }

    public function abortParts(string $key, string $uploadId): void
    {
        if ($this->failAbort) {
            throw new \RuntimeException('Storage unavailable.');
        }
        $this->aborted[] = $uploadId;
        unset($this->uploads[$uploadId]);
    }

    public function size(string $key): ?int
    {
        if ($this->onSize !== null) {
            ($this->onSize)();
        }
        return $this->files[$key] ?? null;
    }

    public function download(string $key, string $filename, int $until): string
    {
        $this->downloads[] = ['key' => $key, 'filename' => $filename, 'until' => $until];
        return 'https://example.r2.cloudflarestorage.com/private-download';
    }

    public function delete(string $key): void
    {
        if ($this->failDelete) {
            throw new \RuntimeException('Storage unavailable.');
        }
        $this->deleted[] = $key;
        unset($this->files[$key]);
    }
}
