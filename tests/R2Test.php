<?php

declare(strict_types=1);

namespace Tests;

use App\Settings;
use App\Storage\R2Objects;
use Crab\Contracts\Database\Migrator;
use Crab\Contracts\Storage\Disk;
use Crab\Contracts\Storage\File;
use Crab\Contracts\Storage\Storage;
use Crab\Http\HttpException;
use Crab\HttpClient\FakeClient;
use Crab\Testing\Api;
use Crab\Testing\FrozenClock;
use PHPUnit\Framework\TestCase;

final class R2Test extends TestCase
{
    private function settings(): Settings
    {
        return new Settings('https://drop.daudau.cc', 'sample', 'test', 12000000000, 53687091200,
            str_repeat('a', 32), 'drop', 'test-access-key', 'test-secret-key');
    }

    public function testCrabS3SignsSizeBoundImmutableUploads(): void
    {
        $storage = $this->createStub(Storage::class);
        $clock = new FrozenClock('2026-11-12T12:00:00Z');
        $objects = new R2Objects($this->settings(), $storage, $clock, new FakeClient());
        $upload = $objects->upload('files/random-object-key', 100000000, $clock->now()->getTimestamp() + 3600);
        self::assertSame('https', parse_url($upload['url'], PHP_URL_SCHEME));
        self::assertSame(str_repeat('a', 32) . '.r2.cloudflarestorage.com', parse_url($upload['url'], PHP_URL_HOST));
        self::assertSame('/drop/files/random-object-key', parse_url($upload['url'], PHP_URL_PATH));
        parse_str(parse_url($upload['url'], PHP_URL_QUERY), $query);
        self::assertSame('3600', $query['X-Amz-Expires']);
        self::assertSame('content-length;content-type;host;if-none-match', $query['X-Amz-SignedHeaders']);
        self::assertStringContainsString('/auto/s3/aws4_request', $query['X-Amz-Credential']);
        self::assertSame('*', $upload['headers']['If-None-Match']);
        self::assertSame('application/octet-stream', $upload['headers']['Content-Type']);
        self::assertArrayNotHasKey('Content-Length', $upload['headers']);
        self::assertStringNotContainsString('test-secret-key', $upload['url']);
    }

    public function testDownloadForcesAttachmentAndNoCache(): void
    {
        $clock = new FrozenClock('2026-11-12T12:00:00Z');
        $objects = new R2Objects($this->settings(), $this->createStub(Storage::class), $clock, new FakeClient());
        $url = $objects->download('files/key', 'report "résumé".html', $clock->now()->getTimestamp() + 1);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('1', $query['X-Amz-Expires']);
        self::assertSame('application/octet-stream', $query['response-content-type']);
        self::assertSame('private, no-store', $query['response-cache-control']);
        self::assertStringStartsWith('attachment;', $query['response-content-disposition']);
        self::assertStringContainsString(rawurlencode('report "résumé".html'), $query['response-content-disposition']);
    }

    public function testMetadataAndDeletionUseCrabStorageDisk(): void
    {
        $disk = $this->createMock(Disk::class);
        $disk->expects(self::once())->method('file')->with('files/key')->willReturn(new File('files/key', 42, new \DateTimeImmutable()));
        $disk->expects(self::once())->method('delete')->with('files/key');
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::exactly(2))->method('disk')->with('r2')->willReturn($disk);
        $objects = new R2Objects($this->settings(), $storage, new FrozenClock(), new FakeClient());
        self::assertSame(42, $objects->size('files/key'));
        $objects->delete('files/key');
    }

    private const KEY_URL = 'https://aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.r2.cloudflarestorage.com/drop/files/key';

    private function objects(FakeClient $http): R2Objects
    {
        return new R2Objects($this->settings(), $this->createStub(Storage::class), new FrozenClock('2026-11-12T12:00:00Z'), $http);
    }

    public function testDownloadUrlLastsAsLongAsTheFileAndNoLonger(): void
    {
        $now = strtotime('2026-11-12T12:00:00Z');
        parse_str(parse_url($this->objects(new FakeClient())->download('files/key', 'a.bin', $now + 86400), PHP_URL_QUERY), $query);
        self::assertSame('86400', $query['X-Amz-Expires']);
        $this->expectException(HttpException::class);
        $this->objects(new FakeClient())->download('files/key', 'a.bin', $now + 86401);
    }

    public function testPartUrlsBindUploadNumberAndLength(): void
    {
        $now = strtotime('2026-11-12T12:00:00Z');
        $url = $this->objects(new FakeClient())->part('files/key', 'an/upload+id==', 7, 67108864, $now + 3600);
        self::assertStringStartsWith(self::KEY_URL . '?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('7', $query['partNumber']);
        self::assertSame('an/upload+id==', $query['uploadId']);
        self::assertSame('3600', $query['X-Amz-Expires']);
        self::assertSame('content-length;host', $query['X-Amz-SignedHeaders']);
        self::assertStringNotContainsString('test-secret-key', $url);
        $this->expectException(HttpException::class);
        $this->objects(new FakeClient())->part('files/key', 'id', 1, 5, $now + 3601);
    }

    public function testStartsPartsWithSignedRequest(): void
    {
        $http = new FakeClient(['POST ' . self::KEY_URL => FakeClient::response(200,
            '<?xml version="1.0"?><InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Bucket>drop</Bucket><UploadId>abc+/=</UploadId></InitiateMultipartUploadResult>')]);
        self::assertSame('abc+/=', $this->objects($http)->startParts('files/key'));
        self::assertSame('uploads=', $http->requests[0]->getUri()->getQuery());
        self::assertStringContainsString('/auto/s3/aws4_request', $http->requests[0]->getHeaderLine('Authorization'));
    }

    public function testStartFailureSaysNothingOfTheRequest(): void
    {
        foreach ([403, 500, FakeClient::response(200, 'not xml'), new \Crab\HttpClient\NetworkException('secret url', new \Crab\Http\Request('POST', self::KEY_URL))] as $reply) {
            try {
                $this->objects(new FakeClient(['*' => $reply]))->startParts('files/key');
                self::fail('It should not have started.');
            } catch (HttpException $error) {
                self::assertSame(503, $error->status);
                self::assertSame('Storage is not answering. Please try again.', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
        }
    }

    public function testFinishesPartsInOrder(): void
    {
        $http = new FakeClient(['POST ' . self::KEY_URL => "<?xml version=\"1.0\"?>\n<CompleteMultipartUploadResult xmlns=\"http://s3.amazonaws.com/doc/2006-03-01/\"><ETag>x</ETag></CompleteMultipartUploadResult>"]);
        self::assertTrue($this->objects($http)->finishParts('files/key', 'id', ['aaa', 'bbb']));
        $xml = simplexml_load_string((string) $http->requests[0]->getBody());
        self::assertSame(['1', '"aaa"', '2', '"bbb"'], [(string) $xml->Part[0]->PartNumber, (string) $xml->Part[0]->ETag, (string) $xml->Part[1]->PartNumber, (string) $xml->Part[1]->ETag]);
        self::assertSame('uploadId=id', $http->requests[0]->getUri()->getQuery());
    }

    public function testRefusedPartsAreToldFromAnUnreachableStorage(): void
    {
        $error = '<Error><Code>InvalidPart</Code><Message>x</Message></Error>';
        foreach ([FakeClient::response(400, $error), FakeClient::response(404, ''), FakeClient::response(200, $error)] as $reply) {
            self::assertFalse($this->objects(new FakeClient(['*' => $reply]))->finishParts('files/key', 'id', ['aaa']));
        }
        foreach ([500, 403, FakeClient::response(200, '<Error><Code>InternalError</Code></Error>'), FakeClient::response(200, '')] as $reply) {
            try {
                $this->objects(new FakeClient(['*' => $reply]))->finishParts('files/key', 'id', ['aaa']);
                self::fail('It should not count as an answer.');
            } catch (HttpException $failure) {
                self::assertSame(503, $failure->status);
            }
        }
    }

    public function testAbortIsIdempotentAndReportsFailure(): void
    {
        $http = new FakeClient(['DELETE ' . self::KEY_URL => 204]);
        $this->objects($http)->abortParts('files/key', 'id');
        self::assertSame('uploadId=id', $http->requests[0]->getUri()->getQuery());
        $this->objects(new FakeClient(['*' => 404]))->abortParts('files/key', 'id');
        $this->expectException(HttpException::class);
        $this->objects(new FakeClient(['*' => 403]))->abortParts('files/key', 'id');
    }

    public function testUnconfiguredStorageIsUnavailableWithoutLeakingDetails(): void
    {
        $app = require dirname(__DIR__) . '/app.php';
        $app->container->get(Migrator::class)->run();
        $api = (new Api($app))->withHeaders(['Origin' => 'http://127.0.0.1:8080']);
        $api->get('/')->assertStatus(200);
        $api->get('/up')->assertStatus(200);
        $api->get('/ready')->assertStatus(503)->assertJson('database', true)->assertJson('storage_configured', false);
        $response = $api->post('/api/uploads', ['name' => 'test.txt', 'size' => 4])->assertStatus(503);
        self::assertStringNotContainsString('R2_SECRET', $response->body());
    }
}
