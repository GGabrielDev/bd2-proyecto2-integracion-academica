<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Http\Security\InMemoryLoginRateLimiter;
use App\Http\Security\LoginRateLimiterInterface;
use App\Http\Security\PasswordHasher;
use App\Http\Security\SessionCookieManager;
use App\Infrastructure\Http\HttpSourceClient;
use App\Infrastructure\Storage\ArchiveContentGuard;
use App\Infrastructure\Storage\LocalMountArchiveStorage;
use App\MockSources\MockConfigStore;
use DI\Container;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use PDO;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Integration\Persistence\MysqlIntegrationTestCase;

/**
 * Base test case for Level 2 Slim 4 in-process HTTP integration tests against real MySQL 8.4 LTS.
 * Bridges HttpSourceClient Guzzle calls in-process to the real Slim /mock/ext-* endpoints.
 */
abstract class SlimMysqlIntegrationTestCase extends MysqlIntegrationTestCase
{
    protected const string TEST_COOKIE_NAME = 'uneg_hub_session';

    /** @var array<string, array{plain: string, hash: string}> */
    private static array $dynamicCredentials = [];

    /** @var App<Container> */
    protected App $app;
    protected ?string $tempArchiveDir = null;
    protected ?string $tempMockConfigFile = null;
    protected string $sessionSecret = '';

    /** @var array<string, mixed> */
    private array $prevEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->provisionDynamicTestCredentials();
        $this->sessionSecret = bin2hex(random_bytes(32));
        $this->tempArchiveDir = sys_get_temp_dir() . '/uneg_http_archive_' . bin2hex(random_bytes(6));
        mkdir($this->tempArchiveDir, 0775, true);
        $this->tempMockConfigFile = sys_get_temp_dir() . '/uneg_http_mock_cfg_' . bin2hex(random_bytes(6)) . '.json';

        foreach ([
            'ARCHIVE_LOCAL_BASE_PATH' => $this->tempArchiveDir,
            'SESSION_SECRET' => $this->sessionSecret,
            'SESSION_COOKIE_NAME' => self::TEST_COOKIE_NAME,
            'EXTERNAL_API_BASE_URL' => 'http://mock-api.local',
        ] as $key => $val) {
            $this->prevEnv[$key] = $_ENV[$key] ?? null;
            $_ENV[$key] = $val;
        }

        $appRef = null;
        $serverRequestFactory = new ServerRequestFactory();
        $streamFactory = new StreamFactory();

        // Real Guzzle HTTP Client bridged in-process into Slim /mock/* endpoints
        $handler = HandlerStack::create(
            static function (RequestInterface $psrRequest) use (&$appRef, $serverRequestFactory, $streamFactory): FulfilledPromise {
                /** @var App<Container> $appInstance */
                $appInstance = $appRef;
                $uri = $psrRequest->getUri();
                $slimRequest = $serverRequestFactory->createServerRequest(
                    $psrRequest->getMethod(),
                    $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '')
                );

                parse_str($uri->getQuery(), $queryParams);
                $slimRequest = $slimRequest->withQueryParams($queryParams);

                foreach ($psrRequest->getHeaders() as $name => $values) {
                    $slimRequest = $slimRequest->withHeader($name, $values);
                }

                $bodyStr = (string) $psrRequest->getBody();
                if ($bodyStr !== '') {
                    $slimRequest = $slimRequest->withBody($streamFactory->createStream($bodyStr));
                }

                return new FulfilledPromise($appInstance->handle($slimRequest));
            }
        );

        $guzzleClient = new Client(['handler' => $handler, 'http_errors' => false]);
        $httpSourceClient = new HttpSourceClient($guzzleClient, 'http://mock-api.local');
        $localStorage = new LocalMountArchiveStorage($this->tempArchiveDir, new ArchiveContentGuard());

        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';
        /** @var App<Container> $app */
        $app = $factory([
            'settings' => [
                'app_env' => 'testing',
                'app_debug' => false,
                'production_mode' => true,
                'external_api_base_url' => 'http://mock-api.local',
                'db' => [
                    'host' => '127.0.0.1',
                    'port' => 3307,
                    'database' => 'integracion_academica_test',
                    'username' => 'uneg_test',
                    'password' => (string) ($_ENV['TEST_DB_PASSWORD'] ?? (getenv('TEST_DB_PASSWORD') ?: '')),
                    'charset' => 'utf8mb4',
                ],
            ],
            LoggerInterface::class => new NullLogger(),
            PDO::class => $this->pdo,
            ArchiveStorageInterface::class => $localStorage,
            SourceHttpClientInterface::class => $httpSourceClient,
            MockConfigStore::class => new MockConfigStore($this->tempMockConfigFile),
            SessionCookieManager::class => new SessionCookieManager($this->sessionSecret, self::TEST_COOKIE_NAME),
            LoginRateLimiterInterface::class => new InMemoryLoginRateLimiter(3, 120),
        ]);

        $appRef = $app;
        $this->app = $app;
    }

    protected function tearDown(): void
    {
        foreach ($this->prevEnv as $key => $val) {
            if ($val === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $val;
            }
        }

        if ($this->tempMockConfigFile !== null && is_file($this->tempMockConfigFile)) {
            @unlink($this->tempMockConfigFile);
        }

        if ($this->tempArchiveDir !== null) {
            $this->removeDirectory($this->tempArchiveDir);
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @param array<string, string> $headers
     */
    protected function request(
        string $method,
        string $uri,
        ?array $jsonBody = null,
        ?string $sessionCookie = null,
        array $headers = [],
        ?string $rawBody = null,
    ): ResponseInterface {
        $req = (new ServerRequestFactory())->createServerRequest($method, $uri);

        $parts = parse_url($uri);
        if (isset($parts['query']) && is_string($parts['query'])) {
            parse_str($parts['query'], $queryParams);
            $req = $req->withQueryParams($queryParams);
        }

        if ($sessionCookie !== null) {
            $req = $req->withCookieParams([self::TEST_COOKIE_NAME => $sessionCookie]);
        }

        if ($jsonBody !== null) {
            $stream = (new StreamFactory())->createStream(json_encode($jsonBody, JSON_THROW_ON_ERROR));
            $req = $req->withHeader('Content-Type', 'application/json')->withBody($stream);
        } elseif ($rawBody !== null) {
            $req = $req->withBody((new StreamFactory())->createStream($rawBody));
        }

        foreach ($headers as $name => $value) {
            $req = $req->withHeader($name, $value);
        }

        return $this->app->handle($req);
    }

    protected function testPasswordFor(string $email): string
    {
        self::assertArrayHasKey($email, self::$dynamicCredentials, 'Usuario de prueba no provisionado: ' . $email);

        return self::$dynamicCredentials[$email]['plain'];
    }

    protected function loginAs(string $email, ?string $password = null): string
    {
        $response = $this->request('POST', '/api/v1/auth/login', [
            'email' => $email,
            'password' => $password ?? $this->testPasswordFor($email),
        ]);

        self::assertSame(200, $response->getStatusCode(), 'Login falló para ' . $email);
        $setCookie = $response->getHeaderLine('Set-Cookie');
        $pattern = sprintf('/%s=([^;]+)/', preg_quote(self::TEST_COOKIE_NAME, '/'));
        self::assertMatchesRegularExpression($pattern, $setCookie);
        preg_match($pattern, $setCookie, $matches);

        return $matches[1];
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJsonResponse(ResponseInterface $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function provisionDynamicTestCredentials(): void
    {
        if (self::$dynamicCredentials === []) {
            $hasher = new PasswordHasher();
            foreach (['admin@uneg.local', 'operador@uneg.local', 'consulta@uneg.local'] as $email) {
                $plain = bin2hex(random_bytes(16));
                self::$dynamicCredentials[$email] = [
                    'plain' => $plain,
                    'hash' => $hasher->hash($plain),
                ];
            }
        }

        $stmt = $this->pdo->prepare('UPDATE usuarios SET password_hash = :hash WHERE email = :email');
        foreach (self::$dynamicCredentials as $email => $creds) {
            $stmt->execute([
                ':hash' => $creds['hash'],
                ':email' => $email,
            ]);
        }
    }
}
