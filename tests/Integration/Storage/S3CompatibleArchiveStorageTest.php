<?php

declare(strict_types=1);

namespace Tests\Integration\Storage;

use App\Domain\Exception\StorageException;
use App\Infrastructure\Storage\S3CompatibleArchiveStorage;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class S3CompatibleArchiveStorageTest extends TestCase
{
    public function testPutGetExistsDeleteAndHealthCheckWithSignedRequests(): void
    {
        $xmlPayload = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<actaAcademica lapso=\"2026-I\"><nota>8</nota></actaAcademica>";
        $expectedSha256 = hash('sha256', $xmlPayload);

        $history = [];
        $mock = new MockHandler([
            new Response(200, ['ETag' => '"abc123"']), // put
            new Response(200, ['Content-Length' => (string) strlen($xmlPayload)]), // exists (HEAD)
            new Response(200, [
                'Content-Type' => 'application/xml',
                'x-amz-meta-checksum-sha256' => $expectedSha256,
            ], $xmlPayload), // get
            new Response(204), // delete
            new Response(200), // healthCheck (HEAD bucket)
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        $storage = new S3CompatibleArchiveStorage(
            endpoint: 'https://s3.uneg.local:9000',
            bucket: 'acervo-uneg',
            region: 'us-east-1',
            accessKey: 'UNEG_ACCESS_KEY',
            secretKey: 'UNEG_SUPER_SECRET_KEY',
            httpClient: $client,
        );

        $stored = $storage->put('actas/2026-I/INF-4214.xml', $xmlPayload, 'application/xml');
        self::assertSame('actas/2026-I/INF-4214.xml', $stored->storageKey);
        self::assertSame('application/xml', $stored->mimeType);
        self::assertSame($expectedSha256, $stored->checksumSha256);

        self::assertTrue($storage->exists('actas/2026-I/INF-4214.xml'));
        self::assertSame($xmlPayload, $storage->get('actas/2026-I/INF-4214.xml'));
        $storage->delete('actas/2026-I/INF-4214.xml');
        self::assertTrue($storage->healthCheck());

        self::assertCount(5, $history);

        /** @var Request $putRequest */
        $putRequest = $history[0]['request'];
        self::assertSame('PUT', $putRequest->getMethod());
        self::assertSame('/acervo-uneg/actas/2026-I/INF-4214.xml', $putRequest->getUri()->getPath());
        self::assertStringStartsWith('AWS4-HMAC-SHA256 Credential=UNEG_ACCESS_KEY/', $putRequest->getHeaderLine('Authorization'));
        self::assertSame($expectedSha256, $putRequest->getHeaderLine('x-amz-content-sha256'));
        self::assertSame($expectedSha256, $putRequest->getHeaderLine('x-amz-meta-checksum-sha256'));
        self::assertStringNotContainsString('UNEG_SUPER_SECRET_KEY', $putRequest->getHeaderLine('Authorization'));
    }

    public function testDetectsChecksumMismatchAndHandlesHttpErrorsSafely(): void
    {
        $validJson = '{"lote":"ok"}';
        $validSha256 = hash('sha256', $validJson);

        $mock = new MockHandler([
            new Response(200, ['x-amz-meta-checksum-sha256' => $validSha256], '{"lote":"alterado"}'),
            new ConnectException('Timeout S3', new Request('HEAD', 'https://s3.uneg.local:9000/acervo-uneg')),
            new Response(500, [], 'Internal Error'),
        ]);

        $client = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
        $storage = new S3CompatibleArchiveStorage(
            endpoint: 'https://s3.uneg.local:9000',
            bucket: 'acervo-uneg',
            region: 'us-east-1',
            accessKey: 'UNEG_ACCESS_KEY',
            secretKey: 'UNEG_SUPER_SECRET_KEY',
            httpClient: $client,
        );

        try {
            $storage->get('snapshots/lote.json');
            self::fail('Se esperaba StorageException::checksumMismatch.');
        } catch (StorageException $exception) {
            self::assertSame('checksum_mismatch', $exception->getReasonCode());
        }

        self::assertFalse($storage->healthCheck());

        try {
            $storage->put('snapshots/lote.json', $validJson, 'application/json');
            self::fail('Se esperaba StorageException::ioFailure ante HTTP 500.');
        } catch (StorageException $exception) {
            self::assertSame('storage_io_failure', $exception->getReasonCode());
            self::assertStringNotContainsString('UNEG_SUPER_SECRET_KEY', $exception->getMessage());
        }
    }
}
