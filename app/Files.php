<?php

declare(strict_types=1);

namespace App;

use App\Storage\Objects;
use App\Storage\Parts;
use Crab\Contracts\Database\Connection;
use Crab\Contracts\Database\Database;
use Crab\Http\HttpException;
use Psr\Clock\ClockInterface;

final readonly class Files
{
    public function __construct(private Database $db, private Settings $settings, private Ids $ids, private ClockInterface $clock, private Objects $objects) {}

    /** @return array<string, mixed> */
    public function initiate(string $name, int $size): array
    {
        if ($size > $this->settings->maxFileBytes) {
            throw new HttpException(413, 'This file is larger than the upload limit.');
        }
        // A display name only, never an object path. Strip control/bidi characters and client directory names.
        $name = basename(str_replace('\\', '/', $name));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $name));
        if ($name === '' || $name === '.' || $name === '..') {
            throw new HttpException(422, 'Please give the file a name.');
        }
        $parts = Parts::for($size);
        $now = $this->clock->now()->getTimestamp();
        $until = $now + ($parts === null ? Settings::UPLOAD_WINDOW_SECONDS : Settings::MULTIPART_IDLE_SECONDS);
        $token = bin2hex(random_bytes(32));
        $file = $this->db->transaction(function (Connection $tx) use ($name, $size, $parts, $now, $until, $token): array {
            $used = (int) $tx->table('files')->sum('size');
            if ($size > $this->settings->maxStoredBytes - $used || $tx->table('files')->count() >= 10000) {
                throw new HttpException(503, 'Storage is temporarily full. Please try again later.');
            }
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $file = [
                    'id' => $this->ids->next(),
                    'object_key' => 'files/' . bin2hex(random_bytes(24)),
                    'name' => $name, 'size' => $size,
                    'upload_token_hash' => hash('sha256', $token),
                    'state' => 'pending', 'upload_until' => $until,
                    'cleanup_after' => $until + 600, 'created_at' => $now, 'expires_at' => null,
                    'part_size' => $parts?->size,
                ];
                if ($tx->table('files')->insertOrIgnore($file) === 1) {
                    return $file;
                }
            }
            throw new \RuntimeException('Unable to allocate a sharing ID.');
        });
        try {
            if ($parts === null) {
                $how = ['upload' => $this->objects->upload($file['object_key'], $size, $until)];
            } else {
                $uploadId = $this->objects->startParts($file['object_key']);
                $this->db->table('files')->where('id', $file['id'])->update(['upload_id' => $uploadId]);
                $how = ['multipart' => ['part_size' => $parts->size, 'parts' => $parts->count]];
            }
        } catch (\Throwable $error) {
            // No upload URL was issued, so the reservation is safe to remove.
            $this->db->table('files')->where('id', $file['id'])->delete();
            throw $error;
        }
        return ['id' => $file['id'], 'token' => $token, ...$how, 'upload_until' => gmdate('c', $until)];
    }

    /**
     * Signed URLs for a few parts of an upload. Asking for them also keeps the upload alive, up to its longest time.
     *
     * @param list<int> $numbers
     * @return array<string, mixed>
     */
    public function parts(string $id, #[\SensitiveParameter] string $token, array $numbers): array
    {
        $file = $this->owned($id, $token);
        if ($file['state'] === 'ready' || $file['upload_id'] === null) {
            throw new HttpException(409, 'This upload takes no parts.');
        }
        $parts = new Parts((int) $file['size'], (int) $file['part_size']);
        foreach ($numbers as $number) {
            if ($number < 1 || $number > $parts->count) {
                throw new HttpException(422, 'This upload has no such part.');
            }
        }
        $now = $this->clock->now()->getTimestamp();
        $until = min((int) $file['created_at'] + Settings::MULTIPART_WINDOW_SECONDS, $now + Settings::MULTIPART_IDLE_SECONDS);
        $alive = $this->db->execute(
            "UPDATE files SET upload_until = ?, cleanup_after = ? WHERE id = ? AND state = 'pending' AND upload_until > ?",
            [$until, $until + 600, $id, $now],
        );
        if ($alive === 0 || $until <= $now) {
            throw new HttpException(410, 'This upload has expired. Please upload the file again.');
        }
        $urlUntil = min($until, $now + Settings::PART_URL_SECONDS);
        $urls = [];
        foreach (array_unique($numbers) as $number) {
            $urls[] = ['part' => $number, 'url' => $this->objects->part($file['object_key'], $file['upload_id'], $number, $parts->length($number), $urlUntil)];
        }
        return ['urls' => $urls, 'url_seconds' => $urlUntil - $now, 'upload_until' => gmdate('c', $until)];
    }

    /** Cancels an upload in parts and frees its space. */
    public function abort(string $id, #[\SensitiveParameter] string $token): void
    {
        $file = $this->owned($id, $token);
        if ($file['upload_id'] === null) {
            // Its one URL still works until it expires, so the space must stay reserved until then.
            throw new HttpException(409, 'This upload ends by itself.');
        }
        if (!$this->giveUp($file)) {
            throw new HttpException(409, 'This upload has already finished.');
        }
    }

    /** Deletes what storage holds of a file whose time is over, then its row. @param array<string, mixed> $file */
    public function discard(array $file): int
    {
        // Never remove the row first: failures retain the object key for a safe retry next time.
        if ($file['upload_id'] !== null && $file['state'] !== 'ready') {
            $this->objects->abortParts($file['object_key'], $file['upload_id']);
        }
        $this->objects->delete($file['object_key']);
        return $this->db->table('files')->where('id', $file['id'])
            ->where('cleanup_after', '<=', $this->clock->now()->getTimestamp())->delete();
    }

    /**
     * @param list<string> $etags Of an upload in parts: one for each part, in order.
     * @return array<string, mixed>
     */
    public function complete(string $id, #[\SensitiveParameter] string $token, array $etags = []): array
    {
        $file = $this->owned($id, $token);
        $now = $this->clock->now()->getTimestamp();
        if ($file['state'] === 'ready') {
            if ((int) $file['expires_at'] <= $now) {
                throw new HttpException(410, 'This file has expired.');
            }
            return $this->shared($file);
        }
        if ((int) $file['upload_until'] <= $now) {
            throw new HttpException(410, 'This upload has expired. Please upload the file again.');
        }
        $joined = $file['upload_id'] === null || $this->join($file, $etags);
        // Also asked when joining failed: an earlier completion may have worked with its answer lost.
        $size = $this->objects->size($file['object_key']);
        if ($size === null && !$joined) {
            throw new HttpException(409, 'Parts of the file are missing or damaged. Please upload it again.');
        }
        if ($size === null) {
            throw new HttpException(409, 'The upload has not finished yet.');
        }
        if ($size !== (int) $file['size']) {
            if ($file['upload_id'] !== null) {
                $this->giveUp($file);
            }
            throw new HttpException(422, 'The uploaded size does not match the file. Please upload it again.');
        }
        // Recheck the clock after the R2 request. A delayed completion may never revive an expired upload.
        $now = $this->clock->now()->getTimestamp();
        $this->db->execute(
            "UPDATE files SET state = 'ready', created_at = ?, expires_at = ?, cleanup_after = ? WHERE id = ? AND state = 'pending' AND upload_until > ?",
            [$now, $now + Settings::LIFETIME_SECONDS, $now + Settings::LIFETIME_SECONDS, $id, $now],
        );
        $key = $file['object_key'];
        $file = $this->find($id);
        if ($file === null || $file['state'] === 'aborted') {
            // Cancelled or cleaned up while storage was joining the parts: nothing else would delete the object.
            $this->objects->delete($key);
        }
        if ($file === null || $file['state'] !== 'ready' || (int) $file['expires_at'] <= $now) {
            throw new HttpException(410, 'This upload has expired.');
        }
        return $this->shared($file);
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        return Ids::valid($id) ? $this->db->table('files')->where('id', $id)->first() : null;
    }

    /** @return array<string, mixed>|null */
    public function available(string $id): ?array
    {
        $file = $this->find($id);
        return $file !== null && $file['state'] === 'ready' && (int) $file['expires_at'] > $this->clock->now()->getTimestamp() ? $file : null;
    }

    public function download(string $id): string
    {
        $file = $this->available($id);
        if ($file === null) {
            throw new HttpException(404, 'This file has expired or does not exist.');
        }
        // Browsers resume a broken download at this URL, hours later for a large file. It opens nothing
        // that the sharing link does not, and ends with it.
        return $this->objects->download($file['object_key'], $file['name'], (int) $file['expires_at']);
    }

    /** @return list<array<string, mixed>> */
    public function current(int $page): array
    {
        return $this->db->table('files')->where('state', 'ready')
            ->where('expires_at', '>', $this->clock->now()->getTimestamp())
            ->orderBy('created_at', 'desc')->orderBy('id')->limit(51)->offset(($page - 1) * 50)->get();
    }

    /** @return array<string, mixed> */
    private function owned(string $id, #[\SensitiveParameter] string $token): array
    {
        $file = $this->find($id);
        if ($file === null || !hash_equals($file['upload_token_hash'], hash('sha256', $token))) {
            throw new HttpException(404, 'This upload was not found.');
        }
        return $file;
    }

    /** @param array<string, mixed> $file @param list<string> $etags */
    private function join(array $file, array $etags): bool
    {
        $parts = new Parts((int) $file['size'], (int) $file['part_size']);
        if (count($etags) !== $parts->count) {
            throw new HttpException(422, 'Every part of the file needs its ETag.');
        }
        foreach ($etags as $etag) {
            if (preg_match('/^[A-Za-z0-9+\/=_-]{1,128}$/D', $etag) !== 1) {
                throw new HttpException(422, 'Every part of the file needs its ETag.');
            }
        }
        return $this->objects->finishParts($file['object_key'], $file['upload_id'], $etags);
    }

    /** False when the file is already shared. @param array<string, mixed> $file */
    private function giveUp(array $file): bool
    {
        $now = $this->clock->now()->getTimestamp();
        // First in the database, so that a completion under way cannot share the file any more.
        $changed = $this->db->execute(
            "UPDATE files SET state = 'aborted', upload_until = ?, cleanup_after = ? WHERE id = ? AND state <> 'ready'",
            [$now, $now, $file['id']],
        );
        if ($changed === 0) {
            return false;
        }
        try {
            $this->discard($file);
        } catch (\Throwable) {
            // The row stays, and cleanup tries again.
        }
        return true;
    }

    /** @param array<string, mixed> $file @return array<string, mixed> */
    private function shared(array $file): array
    {
        return [
            'id' => $file['id'], 'name' => $file['name'], 'size' => (int) $file['size'],
            'url' => $this->settings->origin() . '/' . $file['id'],
            'expires_at' => gmdate('c', (int) $file['expires_at']),
        ];
    }
}
