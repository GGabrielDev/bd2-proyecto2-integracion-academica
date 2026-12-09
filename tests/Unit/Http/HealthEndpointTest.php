<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\StoredArchive;
use App\Infrastructure\Database\PdoFactory;
use DI\Container;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class HealthEndpointTest extends TestCase
{
    public function testHealthEndpointReturns200JsonInBaseSkeleton(): void
    {
        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';
        /** @var App<Container> $app */
        $app = $factory([
            LoggerInterface::class => new NullLogger(),
        ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/health');
        $response = $app->handle($request);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ok', $body['status']);
        self::assertSame('ok', $body['checks']['api']['status']);
        self::assertArrayHasKey('database', $body['checks']);
        self::assertArrayHasKey('storage', $body['checks']);
    }

    public function testHealthEndpointChecksDatabaseAndStorageWhenConfigured(): void
    {
        $sqlitePdo = PdoFactory::createFromDsn('sqlite::memory:');

        $mockStorage = new class implements ArchiveStorageInterface {
            public bool $healthy = true;

            public function put(string $storageKey, string $contents, string $expectedMimeType): StoredArchive
            {
                return new StoredArchive($storageKey, $expectedMimeType, strlen($contents), hash('sha256', $contents));
            }

            public function get(string $storageKey): string
            {
                return '';
            }

            public function exists(string $storageKey): bool
            {
                return false;
            }

            public function delete(string $storageKey): void
            {
            }

            public function healthCheck(): bool
            {
                return $this->healthy;
            }
        };

        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';
        /** @var App<Container> $app */
        $app = $factory([
            LoggerInterface::class => new NullLogger(),
            'settings' => [
                'app_env' => 'production',
                'app_debug' => false,
                'production_mode' => true,
                'db' => ['host' => '127.0.0.1', 'database' => 'uneg_test'],
            ],
            PDO::class => $sqlitePdo,
            ArchiveStorageInterface::class => $mockStorage,
        ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/health');

        $okResponse = $app->handle($request);
        $okBody = json_decode((string) $okResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $okResponse->getStatusCode());
        self::assertSame('ok', $okBody['checks']['database']['status']);
        self::assertSame('ok', $okBody['checks']['storage']['status']);

        $mockStorage->healthy = false;
        $degradedResponse = $app->handle($request);
        $degradedBody = json_decode((string) $degradedResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(503, $degradedResponse->getStatusCode());
        self::assertSame('degraded', $degradedBody['status']);
        self::assertSame('unavailable', $degradedBody['checks']['storage']['status']);
    }

    public function testUnknownRouteUsesUniformJsonErrorHandler(): void
    {
        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';
        /** @var App<Container> $app */
        $app = $factory([
            LoggerInterface::class => new NullLogger(),
        ]);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/ruta-inexistente');
        $response = $app->handle($request);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertTrue($body['error']);
        self::assertSame(404, $body['status']);
        self::assertArrayHasKey('message', $body);
        self::assertArrayHasKey('details', $body);
    }
}
