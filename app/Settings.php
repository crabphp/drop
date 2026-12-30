<?php

declare(strict_types=1);

namespace App;

final readonly class Settings
{
    /** A single PUT, for small files, must finish within this. */
    public const UPLOAD_WINDOW_SECONDS = 3600;

    /** An upload in parts may take this long: 12 GB need an average of 1.2 Mbit/s. */
    public const MULTIPART_WINDOW_SECONDS = 86400;

    /** It is given up earlier when nobody asked for part URLs for this long, to free its reserved space. */
    public const MULTIPART_IDLE_SECONDS = 10800;

    /** One part must start within this; the browser asks for a new URL after it. */
    public const PART_URL_SECONDS = 3600;

    /** How long a file is shared, counted from the completed upload. */
    public const LIFETIME_SECONDS = 86400;

    /** Within what R2 stores as one object, and what fits in the upload window on a fast line. */
    private const LARGEST_FILE = 1_000_000_000_000;

    public function __construct(
        public string $url,
        #[\SensitiveParameter] public string $adminToken,
        #[\SensitiveParameter] public string $key,
        public int $maxFileBytes,
        public int $maxStoredBytes,
        public string $accountId,
        public string $bucket,
        #[\SensitiveParameter] public string $accessKey,
        #[\SensitiveParameter] public string $secretKey,
    ) {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || !in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true)
            || (parse_url($url, PHP_URL_PATH) && parse_url($url, PHP_URL_PATH) !== '/')
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null) {
            throw new \InvalidArgumentException('APP_URL must be an http(s) origin without credentials, path, query, or fragment.');
        }
        if ($adminToken === '' || mb_strlen($adminToken) > 1024 || $key === '' || $maxFileBytes < 1 || $maxFileBytes > self::LARGEST_FILE || $maxStoredBytes < $maxFileBytes) {
            throw new \InvalidArgumentException('Admin token, app key, or upload limits are invalid.');
        }
    }

    public function origin(): string
    {
        return rtrim($this->url, '/');
    }

    public function secure(): bool
    {
        return str_starts_with($this->url, 'https://');
    }

    public function r2Configured(): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $this->accountId) === 1
            && $this->bucket !== '' && $this->accessKey !== '' && $this->secretKey !== '';
    }
}
