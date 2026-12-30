<?php

declare(strict_types=1);

namespace Tests;

use App\Actions\Cleanup;
use App\Settings;
use App\Storage\Parts;
use Crab\Contracts\Database\Migrator;
use PHPUnit\Framework\Attributes\DataProvider;

final class MultipartTest extends DropTestCase
{
    private const MIB = 1024 ** 2;

    /** @return iterable<string, array{int, ?int, ?int, ?int}> file size, part size, count, last part */
    public static function sizes(): iterable
    {
        yield 'empty' => [0, null, null, null];
        yield 'largest single PUT' => [100_000_000, null, null, null];
        yield 'one byte more' => [100_000_001, 16 * self::MIB, 6, 100_000_001 - 5 * 16 * self::MIB];
        yield 'exact parts' => [160 * self::MIB, 16 * self::MIB, 10, 16 * self::MIB];
        yield 'last part of one byte' => [160 * self::MIB + 1, 16 * self::MIB, 11, 1];
        yield 'last part one byte short' => [160 * self::MIB - 1, 16 * self::MIB, 10, 16 * self::MIB - 1];
        yield '200 small parts' => [3200 * self::MIB, 16 * self::MIB, 200, 16 * self::MIB];
        yield 'then larger ones' => [3200 * self::MIB + 1, 32 * self::MIB, 101, 1];
        yield '12 GB' => [12_000_000_000, 64 * self::MIB, 179, 12_000_000_000 - 178 * 64 * self::MIB];
        yield '1000 parts' => [64000 * self::MIB, 64 * self::MIB, 1000, 64 * self::MIB];
        yield 'never more' => [64000 * self::MIB + 1, 128 * self::MIB, 501, 1];
        yield 'largest setting' => [1_000_000_000_000, 1024 * self::MIB, 932, 1_000_000_000_000 - 931 * 1024 * self::MIB];
    }

    #[DataProvider('sizes')]
    public function testPartSizes(int $file, ?int $size, ?int $count, ?int $last): void
    {
        $parts = Parts::for($file);
        self::assertSame([$size, $count], [$parts?->size, $parts?->count]);
        if ($parts !== null) {
            self::assertSame($last, $parts->length($parts->count));
            self::assertSame($file, ($parts->count - 1) * $parts->length(1) + $last);
        }
    }

    /** @param list<int> $numbers @return array<int, string> URLs by part */
    private function urls(array $upload, array $numbers): array
    {
        return array_column($this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => $numbers])->assertStatus(200)->json()['urls'], 'url', 'part');
    }

    private function path(array $upload, string $action): string
    {
        return '/api/uploads/' . $upload['id'] . '/' . $action;
    }

    private function row(array $upload): ?array
    {
        return $this->db->table('files')->where('id', $upload['id'])->first();
    }

    /** @return list<string> */
    private function putAll(array $upload, int $size): array
    {
        $etags = [];
        $parts = new Parts($size, $upload['multipart']['part_size']);
        foreach (array_chunk(range(1, $parts->count), 8) as $numbers) {
            foreach ($this->urls($upload, $numbers) as $number => $url) {
                $etag = $this->objects->putPart($url, $parts->length($number), $this->clock->now()->getTimestamp());
                self::assertNotNull($etag);
                $etags[] = $etag;
            }
        }
        return $etags;
    }

    public function test12GBFileGoesUpInPartsOverManyHours(): void
    {
        $upload = $this->initiate('large.bin', 12_000_000_000);
        self::assertArrayNotHasKey('upload', $upload);
        self::assertSame(['part_size' => 64 * self::MIB, 'parts' => 179], $upload['multipart']);
        $parts = new Parts(12_000_000_000, 64 * self::MIB);
        $etags = [];
        foreach (range(1, 179) as $number) {
            // 23 hours in all.
            $this->clock->advance('+460 seconds');
            $url = $this->urls($upload, [$number])[$number];
            $etags[] = $this->objects->putPart($url, $parts->length($number), $this->clock->now()->getTimestamp());
        }
        $shared = $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(200)->json();
        self::assertSame(12_000_000_000, $shared['size']);
        // The 24 hours count from completion.
        self::assertSame($this->clock->now()->getTimestamp() + 86400, strtotime($shared['expires_at']));
        // The answer to a completion may be lost: asking again gives the same one.
        self::assertSame($shared, $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(200)->json());
        // A shared file can be neither changed nor cancelled with the upload's token.
        $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1]])->assertStatus(409);
        $this->api->post($this->path($upload, 'abort'), ['token' => $upload['token']])->assertStatus(409);
        $this->api->get('/' . $shared['id'] . '/download')->assertStatus(302);
        // Lives long enough to resume the download at the same URL.
        self::assertSame(strtotime($shared['expires_at']), $this->objects->downloads[0]['until']);
        $this->clock->advance('+24 hours');
        self::assertSame(['deleted' => 1, 'failed' => 0], $this->app->container->get(Cleanup::class)->handle());
        self::assertSame([], $this->objects->aborted);
        self::assertSame([], $this->objects->files);
    }

    public function testDeadlineMovesWithActivityButNeverPast24Hours(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $start = $this->clock->now()->getTimestamp();
        self::assertSame($start + 10800, strtotime($upload['upload_until']));
        for ($hours = 2; $hours <= 22; $hours += 2) {
            $this->clock->advance('+2 hours');
            $this->urls($upload, [1]);
        }
        $this->clock->advance('+1 hour 30 minutes');
        $answer = $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1]])->assertStatus(200)->json();
        self::assertSame($start + 86400, strtotime($answer['upload_until']));
        self::assertSame(1800, $answer['url_seconds']);
        $this->clock->advance('+30 minutes');
        $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1]])->assertStatus(410);
    }

    public function testPartUrlsHaveTheExactLengthAndAShortLife(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $answer = $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1, 12, 1]])->assertStatus(200)->json();
        self::assertSame([1, 12], array_column($answer['urls'], 'part'));
        self::assertSame(3600, $answer['url_seconds']);
        $now = $this->clock->now()->getTimestamp();
        $last = 200_000_000 - 11 * 16 * self::MIB;
        self::assertSame([16 * self::MIB, $last], array_column(array_values($this->objects->partUrls), 'size'));
        self::assertNull($this->objects->putPart($answer['urls'][1]['url'], $last + 1, $now));
        self::assertNull($this->objects->putPart($answer['urls'][1]['url'], $last, $now + 3600));
        self::assertNotNull($this->objects->putPart($answer['urls'][1]['url'], $last, $now));
    }

    public function testNoPartUrlForAnotherUploadOrAPartThatDoesNotExist(): void
    {
        $mine = $this->initiate('mine.bin', 200_000_000);
        $other = $this->initiate('other.bin', 200_000_000);
        foreach (['parts' => ['parts' => [1]], 'abort' => [], 'complete' => ['etags' => []]] as $action => $data) {
            $this->api->post($this->path($other, $action), ['token' => $mine['token'], ...$data])->assertStatus(404);
        }
        foreach ([[0], [13], [-1], [], range(1, 9), ['x']] as $numbers) {
            $this->api->post($this->path($mine, 'parts'), ['token' => $mine['token'], 'parts' => $numbers])->assertStatus(422);
        }
        $small = $this->initiate('small.txt', 5);
        $this->api->post($this->path($small, 'parts'), ['token' => $small['token'], 'parts' => [1]])->assertStatus(409);
        (new \Crab\Testing\Api($this->app))->post($this->path($mine, 'parts'), ['token' => $mine['token'], 'parts' => [1]])->assertStatus(403);
        (new \Crab\Testing\Api($this->app))->post($this->path($mine, 'abort'), ['token' => $mine['token']])->assertStatus(403);
        self::assertSame([], $this->objects->partUrls);
        self::assertSame('pending', $this->row($other)['state']);
    }

    public function testMissingSwappedAndWrongPartsAreRefused(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $complete = fn(array $etags) => $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags]);
        $etags = $this->putAll($upload, 200_000_000);
        $complete([])->assertStatus(422);
        $complete(array_slice($etags, 1))->assertStatus(422);
        $complete([...$etags, 'extra'])->assertStatus(422);
        $complete([...array_slice($etags, 1), '</ETag>'])->assertStatus(422);
        $complete([...array_slice($etags, 1), ''])->assertStatus(422);
        $complete([$etags[1], $etags[0], ...array_slice($etags, 2)])->assertStatus(409);
        $complete([md5('wrong'), ...array_slice($etags, 1)])->assertStatus(409);
        self::assertSame('pending', $this->row($upload)['state']);
        $complete($etags)->assertStatus(200);
    }

    public function testAPartThatNeverArrivedIsRefused(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $etags = $this->putAll($upload, 200_000_000);
        unset($this->objects->uploads[$this->row($upload)['upload_id']]['parts'][5]);
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(409);
        self::assertSame([], $this->objects->files);
    }

    public function testAnObjectOfAnotherSizeIsDeletedAndNotShared(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $etags = $this->putAll($upload, 200_000_000);
        $this->objects->uploads[$this->row($upload)['upload_id']]['parts'][3]['size']++;
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(422);
        self::assertSame([], $this->objects->files);
        self::assertNull($this->row($upload));
    }

    public function testCompletionWhoseAnswerFromStorageWasLostWorksOnRetry(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $etags = $this->putAll($upload, 200_000_000);
        $this->objects->onSize = static fn() => throw new \RuntimeException('Lost.');
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(500);
        $this->objects->onSize = null;
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(200);
    }

    public function testAbortDropsPartsAndFreesTheSpace(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $url = $this->urls($upload, [1])[1];
        $uploadId = $this->row($upload)['upload_id'];
        $this->api->post($this->path($upload, 'abort'), ['token' => $upload['token']])->assertStatus(200)->assertJson('aborted', true);
        self::assertSame([$uploadId], $this->objects->aborted);
        self::assertNull($this->row($upload));
        self::assertNull($this->objects->putPart($url, 16 * self::MIB, $this->clock->now()->getTimestamp()));
        $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1]])->assertStatus(404);
    }

    public function testFailedAbortIsRepeatedByCleanup(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $this->objects->failAbort = true;
        $this->api->post($this->path($upload, 'abort'), ['token' => $upload['token']])->assertStatus(200);
        self::assertSame('aborted', $this->row($upload)['state']);
        $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1]])->assertStatus(410);
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => []])->assertStatus(410);
        $cleanup = $this->app->container->get(Cleanup::class);
        self::assertSame(['deleted' => 0, 'failed' => 1], $cleanup->handle());
        $this->objects->failAbort = false;
        self::assertSame(['deleted' => 1, 'failed' => 0], $cleanup->handle());
        self::assertSame([], $this->objects->uploads);
    }

    public function testCancelDuringCompletionLeavesNoObjectBehind(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $etags = $this->putAll($upload, 200_000_000);
        $this->objects->onFinish = fn() => $this->api->post($this->path($upload, 'abort'), ['token' => $upload['token']])->assertStatus(200);
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token'], 'etags' => $etags])->assertStatus(410);
        self::assertSame([], $this->objects->files);
        self::assertNull($this->row($upload));
    }

    public function testCancellingASinglePutKeepsItsSpaceReserved(): void
    {
        $upload = $this->initiate();
        $this->api->post($this->path($upload, 'abort'), ['token' => $upload['token']])->assertStatus(409);
        self::assertSame('pending', $this->row($upload)['state']);
    }

    public function testCleanupAbortsAbandonedUploadsOnlyAfterTheirTime(): void
    {
        $upload = $this->initiate('a.bin', 200_000_000);
        $uploadId = $this->row($upload)['upload_id'];
        $this->clock->advance('+2 hours');
        $this->urls($upload, [1]);
        $cleanup = $this->app->container->get(Cleanup::class);
        $this->clock->advance('+3 hours');
        self::assertSame(['deleted' => 0, 'failed' => 0], $cleanup->handle());
        $this->api->post($this->path($upload, 'parts'), ['token' => $upload['token'], 'parts' => [1]])->assertStatus(410);
        $this->clock->advance('+10 minutes');
        self::assertSame(['deleted' => 1, 'failed' => 0], $cleanup->handle());
        self::assertSame([$uploadId], $this->objects->aborted);
        self::assertSame(0, $this->db->table('files')->count());
    }

    public function testStorageThatCannotStartFreesTheReservation(): void
    {
        $this->objects->failUpload = true;
        $this->api->post('/api/uploads', ['name' => 'a.bin', 'size' => 200_000_000])->assertStatus(500);
        self::assertSame(0, $this->db->table('files')->count());
    }

    public function testLimitsInSettings(): void
    {
        $settings = static fn(int $file, int $stored) => new Settings('http://127.0.0.1', 'sample', 'test', $file, $stored, '', 'drop', '', '');
        self::assertSame(1_000_000_000_000, $settings(1_000_000_000_000, 1_000_000_000_000)->maxFileBytes);
        $this->expectException(\InvalidArgumentException::class);
        $settings(1_000_000_000_001, 2_000_000_000_000);
    }

    public function testMigrationKeepsFilesOfAnExistingInstallation(): void
    {
        $file = $this->shared('kept.txt');
        $upload = $this->initiate('under-way.bin', 5);
        // The schema as it was before, with a shared file and an upload under way in it.
        $this->db->execute('ALTER TABLE files DROP COLUMN upload_id');
        $this->db->execute('ALTER TABLE files DROP COLUMN part_size');
        $this->db->execute("DELETE FROM migrations WHERE name LIKE '%add_multipart_uploads%'");
        $before = $this->db->table('files')->orderBy('id')->get();
        $this->api->get('/ready')->assertStatus(503)->assertJson('database', false);

        self::assertCount(1, $this->app->container->get(Migrator::class)->run());
        $this->api->get('/ready')->assertJson('database', true);
        self::assertSame(
            array_map(static fn(array $row): array => [...$row, 'upload_id' => null, 'part_size' => null], $before),
            $this->db->table('files')->orderBy('id')->get(),
        );
        $this->api->get('/' . $file['id'])->assertStatus(200);
        $this->objects->files[$this->row($upload)['object_key']] = 5;
        $this->api->post($this->path($upload, 'complete'), ['token' => $upload['token']])->assertStatus(200);
    }
}
