<?php

declare(strict_types=1);

namespace Tests\Unit\MockSources;

use App\Http\Security\AuthUser;
use App\Http\Security\Role;
use App\Http\Security\SessionCookieManager;
use App\MockSources\MockConfigStore;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

final class MockConfigEndpointTest extends TestCase
{
    private const string TEST_SECRET = 'mock-config-unit-test-secret-32chars!';
    private string $tempConfigFile;
    private SessionCookieManager $cookieManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempConfigFile = sys_get_temp_dir() . '/uneg_mock_config_test_' . bin2hex(random_bytes(6)) . '.json';
        $this->cookieManager = new SessionCookieManager(self::TEST_SECRET);
    }

    protected function tearDown(): void
    {
        if (is_file($this->tempConfigFile)) {
            @unlink($this->tempConfigFile);
        }
        parent::tearDown();
    }

    public function testConfigStoreDefaultsAndPersistsFlagsAcrossInstances(): void
    {
        $store = new MockConfigStore($this->tempConfigFile);
        $initial = $store->getState();

        self::assertFalse($initial['simular_cambio_atributo']);
        self::assertFalse($initial['incluir_rotos']);

        $updated = $store->update([
            'simular_cambio_atributo' => true,
            'incluir_rotos' => true,
        ]);

        self::assertTrue($updated['simular_cambio_atributo']);
        self::assertTrue($updated['incluir_rotos']);

        $reloadedStore = new MockConfigStore($this->tempConfigFile);
        $reloaded = $reloadedStore->getState();
        self::assertTrue($reloaded['simular_cambio_atributo']);
        self::assertTrue($reloaded['incluir_rotos']);
    }

    public function testPostMockConfigUpdatesLiveSimulationFlags(): void
    {
        $app = $this->createApp();

        $body = (new StreamFactory())->createStream(json_encode([
            'simular_cambio_atributo' => true,
        ], JSON_THROW_ON_ERROR));

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/mock/config')
            ->withCookieParams($this->operadorCookies())
            ->withHeader('Content-Type', 'application/json')
            ->withBody($body);

        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertTrue($payload['simular_cambio_atributo']);
        self::assertFalse($payload['incluir_rotos']);
        self::assertArrayHasKey('updated_at', $payload);
    }

    public function testPostMockConfigRejectsInvalidPayloadWithStandard422Json(): void
    {
        $app = $this->createApp();

        $body = (new StreamFactory())->createStream(json_encode([
            'simular_cambio_atributo' => 'yes',
        ], JSON_THROW_ON_ERROR));

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/mock/config')
            ->withCookieParams($this->operadorCookies())
            ->withHeader('Content-Type', 'application/json')
            ->withBody($body);

        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertTrue($payload['error']);
        self::assertSame(422, $payload['status']);
        self::assertArrayHasKey('message', $payload);
        self::assertArrayHasKey('details', $payload);
    }

    public function testPostMockConfigRejectsMalformedJsonWithStandard400(): void
    {
        $app = $this->createApp();

        $body = (new StreamFactory())->createStream('{invalid-json');
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/mock/config')
            ->withCookieParams($this->operadorCookies())
            ->withHeader('Content-Type', 'application/json')
            ->withBody($body);

        $response = $app->handle($request);
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(400, $response->getStatusCode());
        self::assertTrue($payload['error']);
        self::assertSame(400, $payload['status']);
    }

    public function testPostMockConfigEnforcesRbacMiddlewareWhenRegisteredInContainer(): void
    {
        $rbacStub = new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler
            ): ResponseInterface {
                if ($request->getHeaderLine('X-Test-Role') !== 'operador_integracion') {
                    $response = (new ResponseFactory())->createResponse(403);
                    $response->getBody()->write(json_encode([
                        'error' => true,
                        'status' => 403,
                        'message' => 'Acceso denegado: requiere rol operador_integracion o admin.',
                        'details' => [],
                    ], JSON_THROW_ON_ERROR));

                    return $response->withHeader('Content-Type', 'application/json');
                }

                return $handler->handle($request);
            }
        };

        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';
        /** @var App<Container> $app */
        $app = $factory([
            LoggerInterface::class => new NullLogger(),
            MockConfigStore::class => new MockConfigStore($this->tempConfigFile),
            'guard.rbac.operador_integracion' => $rbacStub,
        ]);

        $deniedRequest = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/mock/config')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{"simular_cambio_atributo": true}'));
        $deniedResponse = $app->handle($deniedRequest);
        self::assertSame(403, $deniedResponse->getStatusCode());

        $allowedRequest = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/mock/config')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Test-Role', 'operador_integracion')
            ->withBody((new StreamFactory())->createStream('{"simular_cambio_atributo": true}'));
        $allowedResponse = $app->handle($allowedRequest);
        self::assertSame(200, $allowedResponse->getStatusCode());
    }

    /**
     * @return App<Container>
     */
    private function createApp(): App
    {
        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';

        /** @var App<Container> $app */
        $app = $factory([
            LoggerInterface::class => new NullLogger(),
            MockConfigStore::class => new MockConfigStore($this->tempConfigFile),
            SessionCookieManager::class => $this->cookieManager,
        ]);

        return $app;
    }

    /**
     * @return array<string, string>
     */
    private function operadorCookies(): array
    {
        $token = $this->cookieManager->createToken(
            new AuthUser(1, 'Operador Mock', 'operador@uneg.local', Role::OPERADOR_INTEGRACION)
        );

        return [SessionCookieManager::DEFAULT_COOKIE_NAME => $token];
    }
}
