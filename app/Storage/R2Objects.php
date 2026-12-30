<?php

declare(strict_types=1);

namespace App\Storage;

use App\Settings;
use Crab\Contracts\HttpClient\Client;
use Crab\Contracts\HttpClient\Response;
use Crab\Contracts\Storage\Storage;
use Crab\Http\HttpException;
use Crab\S3\Signature;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;

final readonly class R2Objects implements Objects
{
    public function __construct(private Settings $settings, private Storage $storage, private ClockInterface $clock, private Client $http) {}

    public function upload(string $key, int $size, int $until): array
    {
        // Content-Length is signed but supplied automatically by the browser. A URL cannot upload more bytes
        // than reserved. If-None-Match makes the object immutable, even if an upload URL is replayed.
        $headers = ['content-type' => 'application/octet-stream', 'content-length' => (string) $size, 'if-none-match' => '*'];
        return [
            'url' => $this->signed('PUT', $key, $until, Settings::UPLOAD_WINDOW_SECONDS, [], $headers),
            'headers' => ['Content-Type' => 'application/octet-stream', 'If-None-Match' => '*'],
        ];
    }

    public function startParts(string $key): string
    {
        $response = $this->send('POST', $key, ['uploads' => ''], ['Content-Type' => 'application/octet-stream']);
        $xml = $response->getStatusCode() === 200 ? self::xml($response) : null;
        $uploadId = $xml === null ? '' : self::text($xml, 'UploadId');
        if ($uploadId === '') {
            throw $this->unavailable();
        }
        return $uploadId;
    }

    public function part(string $key, string $uploadId, int $number, int $size, int $until): string
    {
        // The signed Content-Length is what keeps an upload in parts within its reserved size.
        return $this->signed('PUT', $key, $until, Settings::PART_URL_SECONDS,
            ['partNumber' => (string) $number, 'uploadId' => $uploadId], ['content-length' => (string) $size]);
    }

    public function finishParts(string $key, string $uploadId, array $etags): bool
    {
        $body = '<CompleteMultipartUpload xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
        foreach ($etags as $index => $etag) {
            $body .= '<Part><PartNumber>' . ($index + 1) . '</PartNumber><ETag>&quot;'
                . htmlspecialchars($etag, ENT_XML1 | ENT_QUOTES) . '&quot;</ETag></Part>';
        }
        $response = $this->send('POST', $key, ['uploadId' => $uploadId], ['Content-Type' => 'application/xml'], $body . '</CompleteMultipartUpload>');
        if (in_array($response->getStatusCode(), [400, 404], true)) {
            return false;
        }
        // The service may answer 200 before it is done, and still report an error in the body.
        $xml = $response->getStatusCode() === 200 ? self::xml($response) : null;
        if ($xml?->getName() === 'CompleteMultipartUploadResult') {
            return true;
        }
        if ($xml?->getName() === 'Error' && in_array(self::text($xml, 'Code'), ['InvalidPart', 'InvalidPartOrder', 'EntityTooSmall', 'NoSuchUpload'], true)) {
            return false;
        }
        throw $this->unavailable();
    }

    public function abortParts(string $key, string $uploadId): void
    {
        $response = $this->send('DELETE', $key, ['uploadId' => $uploadId]);
        // 404: already completed or aborted.
        if (!in_array($response->getStatusCode(), [200, 204, 404], true)) {
            throw $this->unavailable();
        }
    }

    public function size(string $key): ?int
    {
        $this->configured();
        return $this->storage->disk('r2')->file($key)?->size;
    }

    public function download(string $key, string $filename, int $until): string
    {
        return $this->signed('GET', $key, $until, Settings::LIFETIME_SECONDS, [
            'response-content-type' => 'application/octet-stream',
            'response-content-disposition' => 'attachment; filename="download"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'response-cache-control' => 'private, no-store',
        ]);
    }

    public function delete(string $key): void
    {
        $this->configured();
        $this->storage->disk('r2')->delete($key);
    }

    /** @param array<string, string> $query @param array<string, string> $headers */
    private function signed(string $method, string $key, int $until, int $most, array $query = [], array $headers = []): string
    {
        $this->configured();
        $now = $this->clock->now();
        $seconds = $until - $now->getTimestamp();
        if ($seconds < 1 || $seconds > $most) {
            throw new HttpException(410, 'This link has expired.');
        }
        $host = $this->host();
        $path = $this->path($key);
        return 'https://' . $host . $path . '?' . $this->signature()->query($method, $host, $path, $query, $seconds, $now, $headers);
    }

    /**
     * A request the server makes itself: crabphp/s3 has none for uploads in parts.
     *
     * @param array<string, string> $query @param array<string, string> $headers
     */
    private function send(string $method, string $key, array $query, array $headers = [], ?string $body = null): Response
    {
        $this->configured();
        $host = $this->host();
        $path = $this->path($key);
        try {
            // Joining many parts takes the service longer than its other answers.
            return $this->http->timeout(75)->retry(2)->request(
                $method,
                'https://' . $host . $path . '?' . Signature::encoded($query),
                headers: $this->signature()->headers($method, $host, $path, $query, $headers, $this->clock->now()),
                body: $body,
                decode: false,
            );
        } catch (ClientExceptionInterface) {
            // Its message names the URL, which must not reach the log.
            throw $this->unavailable();
        }
    }

    private function host(): string
    {
        return $this->settings->accountId . '.r2.cloudflarestorage.com';
    }

    private function path(string $key): string
    {
        return '/' . rawurlencode($this->settings->bucket) . '/' . implode('/', array_map(rawurlencode(...), explode('/', $key)));
    }

    private function signature(): Signature
    {
        return new Signature($this->settings->accessKey, $this->settings->secretKey, 'auto');
    }

    private function unavailable(): HttpException
    {
        return new HttpException(503, 'Storage is not answering. Please try again.');
    }

    private static function xml(Response $response): ?\SimpleXMLElement
    {
        $xml = @simplexml_load_string(trim((string) $response->getBody()), options: LIBXML_NONET);
        return $xml === false ? null : $xml;
    }

    private static function text(\SimpleXMLElement $xml, string $name): string
    {
        // With or without the S3 namespace.
        $found = $xml->xpath('*[local-name()="' . $name . '"]');
        return is_array($found) && isset($found[0]) ? (string) $found[0] : '';
    }

    private function configured(): void
    {
        if (!$this->settings->r2Configured()) {
            throw new HttpException(503, 'Uploads are not configured yet. Please try again later.');
        }
    }
}
