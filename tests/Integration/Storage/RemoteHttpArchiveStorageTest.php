<?php

declare(strict_types=1);

namespace Tests\Integration\Storage;

use App\Domain\Exception\StorageException;
use App\Infrastructure\Storage\RemoteHttpArchiveStorage;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class RemoteHttpArchiveStorageTest extends TestCase
{
    public function testPutGetExistsDeleteAndHealthCheckWithBearerTokenAndSha256(): void
    {
        $csvPayload = "cedula,asignatura,nota_definitiva\nV-28456789,INF-4214,8\n";
        $expectedSha256 = hash('sha256', $csvPayload);

        $history = [];
        $mock = new MockHandler([
            new Response(201, ['X-Checksum-SHA256' => $expectedSha256]), // put
            new Response(200), // exists (HEAD)
            new Response(200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'X-Checksum-SHA256' => $expectedSha256,
            ], $csvPayload), // get
            new Response(204), // delete
            new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'), // healthCheck
        ]);

        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'http_errors' => false]);

        $storage = new RemoteHttpArchiveStorage(
            baseUrl: 'https://acervo-remoto.uneg.local',
            bearerToken: 'SECRET_REMOTE_TOKEN_987',
            httpClient: $client,
        );

        $stored = $storage->put('exportaciones/2026-I/acta-INF4214.csv', $csvPayload, 'text/csv');
        self::assertSame('text/csv', $stored->mimeType);
        self::assertSame($expectedSha256, $stored->checksumSha256);

        self::assertTrue($storage->exists('exportaciones/2026-I/acta-INF4214.csv'));
        self::assertSame($csvPayload, $storage->get('exportaciones/2026-I/acta-INF4214.csv'));
        $storage->delete('exportaciones/2026-I/acta-INF4214.csv');
        self::assertTrue($storage->healthCheck());

        self::assertCount(5, $history);

        /** @var Request $putRequest */
        $putRequest = $history[0]['request'];
        self::assertSame('PUT', $putRequest->getMethod());
        self::assertSame('/archives/exportaciones/2026-I/acta-INF4214.csv', $putRequest->getUri()->getPath());
        self::assertSame('Bearer SECRET_REMOTE_TOKEN_987', $putRequest->getHeaderLine('Authorization'));
        self::assertSame($expectedSha256, $putRequest->getHeaderLine('X-Checksum-SHA256'));

        /** @var Request $healthRequest */
        $healthRequest = $history[4]['request'];
        self::assertSame('GET', $healthRequest->getMethod());
        self::assertSame('/health', $healthRequest->getUri()->getPath());
    }

    public function testRejectsTamperedResponseAndUnhealthyRemoteEndpointWithoutLeakingToken(): void
    {
        $validSha = hash('sha256', '{"kardex":"original"}');
        $mock = new MockHandler([
            new Response(200, ['X-Checksum-SHA256' => $validSha], '{"kardex":"manipulado"}'),
            new Response(503, [], 'Service Unavailable'),
            new Response(401, [], 'Unauthorized'),
        ]);

        $client = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
        $storage = new RemoteHttpArchiveStorage(
            baseUrl: 'https://acervo-remoto.uneg.local',
            bearerToken: 'SECRET_REMOTE_TOKEN_987',
            httpClient: $client,
        );

        try {
            $storage->get('kardex/V-28456789.json');
            self::fail('Se esperaba StorageException::checksumMismatch.');
        } catch (StorageException $exception) {
            self::assertSame('checksum_mismatch', $exception->getReasonCode());
        }

        self::assertFalse($storage->healthCheck());

        try {
            $storage->put('kardex/V-28456789.json', '{"kardex":"ok"}', 'application/json');
            self::fail('Se esperaba StorageException ante HTTP 401.');
        } catch (StorageException $exception) {
            self::assertSame('storage_io_failure', $exception->getReasonCode());
            self::assertStringNotContainsString('SECRET_REMOTE_TOKEN_987', $exception->getMessage());
        }
    }
}
