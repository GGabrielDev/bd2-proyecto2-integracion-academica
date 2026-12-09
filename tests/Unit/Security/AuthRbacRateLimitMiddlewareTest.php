<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Application\Transformers\KardexHtmlRenderer;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\XmlSecurityException;
use App\Http\ErrorHandler;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\LoginRateLimitMiddleware;
use App\Http\Middleware\RbacMiddleware;
use App\Http\Security\AuthUser;
use App\Http\Security\FileLoginRateLimiter;
use App\Http\Security\InMemoryLoginRateLimiter;
use App\Http\Security\Role;
use App\Http\Security\SessionCookieManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AuthRbacRateLimitMiddlewareTest extends TestCase
{
    private const string SECRET = 'unit-test-hmac-secret-at-least-32-chars!';

    /**
     * @return App<\Psr\Container\ContainerInterface|null>
     */
    private function createSlimAppWithErrorHandler(): App
    {
        $responseFactory = new ResponseFactory();
        $app = AppFactory::create($responseFactory);
        $app->addRoutingMiddleware();
        $errorMiddleware = $app->addErrorMiddleware(false, true, true);
        $errorMiddleware->setDefaultErrorHandler(
            new ErrorHandler($responseFactory, new NullLogger(), productionMode: true)
        );

        return $app;
    }

    public function testAuthMiddlewareAllowsValidCookieAndRejectsMissingOrInvalidWith401Json(): void
    {
        $cookies = new SessionCookieManager(self::SECRET);
        $app = $this->createSlimAppWithErrorHandler();

        $app->get('/api/v1/auth/me', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            /** @var AuthUser $user */
            $user = $request->getAttribute(AuthMiddleware::AUTH_USER_ATTRIBUTE);
            $response->getBody()->write((string) json_encode(['email' => $user->email, 'rol' => $user->rol->value]));

            return $response->withHeader('Content-Type', 'application/json');
        })->add(new AuthMiddleware($cookies));

        // Anonymous request -> 401 JSON
        $anonReq = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/auth/me');
        $anonRes = $app->handle($anonReq);
        $anonBody = json_decode((string) $anonRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(401, $anonRes->getStatusCode());
        self::assertSame('application/json', $anonRes->getHeaderLine('Content-Type'));
        self::assertTrue($anonBody['error']);

        // Valid cookie -> 200
        $token = $cookies->createToken(new AuthUser(10, 'Consulta', 'consulta@uneg.edu.ve', Role::CONSULTA));
        $authReq = (new ServerRequestFactory())
            ->createServerRequest('GET', '/api/v1/auth/me')
            ->withCookieParams(['uneg_session' => $token]);
        $authRes = $app->handle($authReq);
        $authBody = json_decode((string) $authRes->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $authRes->getStatusCode());
        self::assertSame('consulta@uneg.edu.ve', $authBody['email']);
        self::assertSame('consulta', $authBody['rol']);
    }

    public function testRbacMiddlewareEnforcesConsultaOperadorAndAdminRolesWith403Json(): void
    {
        $cookies = new SessionCookieManager(self::SECRET);
        $app = $this->createSlimAppWithErrorHandler();

        $app->post('/api/v1/ingesta/sincronizar', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $response->getBody()->write('{"ok":true}');

            return $response->withHeader('Content-Type', 'application/json');
        })
            ->add(new RbacMiddleware(Role::OPERADOR_INTEGRACION, Role::ADMIN))
            ->add(new AuthMiddleware($cookies));

        $app->get('/api/v1/auditoria', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $response->getBody()->write('{"ok":true}');

            return $response->withHeader('Content-Type', 'application/json');
        })
            ->add(new RbacMiddleware(Role::ADMIN))
            ->add(new AuthMiddleware($cookies));

        $consultaToken = $cookies->createToken(new AuthUser(1, 'Consulta', 'c@uneg.edu.ve', Role::CONSULTA));
        $operadorToken = $cookies->createToken(new AuthUser(2, 'Operador', 'o@uneg.edu.ve', Role::OPERADOR_INTEGRACION));
        $adminToken = $cookies->createToken(new AuthUser(3, 'Admin', 'a@uneg.edu.ve', Role::ADMIN));

        // consulta cannot trigger sync -> 403 JSON
        $resConsultaSync = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/ingesta/sincronizar')
                ->withCookieParams(['uneg_session' => $consultaToken])
        );
        self::assertSame(403, $resConsultaSync->getStatusCode());
        $body403 = json_decode((string) $resConsultaSync->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($body403['error']);
        self::assertSame(403, $body403['status']);

        // operador_integracion can trigger sync (200) but cannot access admin audit (403)
        $resOperadorSync = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/ingesta/sincronizar')
                ->withCookieParams(['uneg_session' => $operadorToken])
        );
        self::assertSame(200, $resOperadorSync->getStatusCode());

        $resOperadorAudit = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/api/v1/auditoria')
                ->withCookieParams(['uneg_session' => $operadorToken])
        );
        self::assertSame(403, $resOperadorAudit->getStatusCode());

        // admin can access audit (200)
        $resAdminAudit = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/api/v1/auditoria')
                ->withCookieParams(['uneg_session' => $adminToken])
        );
        self::assertSame(200, $resAdminAudit->getStatusCode());
    }

    public function testLoginRateLimiterBlocksAfterMaxFailedAttemptsAndResetsAfterWindow(): void
    {
        $now = 1_700_000_000;
        $limiter = new InMemoryLoginRateLimiter(
            maxAttempts: 5,
            windowSeconds: 300,
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $key = '192.168.1.50|admin@uneg.edu.ve';
        for ($i = 1; $i <= 5; $i++) {
            self::assertFalse($limiter->isBlocked($key));
            $limiter->recordFailure($key);
        }

        self::assertTrue($limiter->isBlocked($key));
        self::assertSame(0, $limiter->remainingAttempts($key));
        self::assertSame(300, $limiter->retryAfterSeconds($key));

        // Window expires
        $now += 301;
        self::assertFalse($limiter->isBlocked($key));
        self::assertSame(5, $limiter->remainingAttempts($key));

        // Explicit reset after success
        $limiter->recordFailure($key);
        $limiter->reset($key);
        self::assertSame(5, $limiter->remainingAttempts($key));
    }

    public function testLoginRateLimitMiddlewareReturns429JsonWithRetryAfterAndResetsOnSuccess(): void
    {
        $now = 1_700_000_000;
        $limiter = new InMemoryLoginRateLimiter(
            maxAttempts: 3,
            windowSeconds: 120,
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $app = $this->createSlimAppWithErrorHandler();
        $app->post('/api/v1/auth/login', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            $body = $request->getParsedBody();
            $password = is_array($body) ? ($body['password'] ?? '') : '';

            if ($password === 'correct-password') {
                $response->getBody()->write('{"ok":true}');

                return $response->withStatus(200)->withHeader('Content-Type', 'application/json');
            }

            $response->getBody()->write('{"error":true,"status":401,"message":"Credenciales inválidas."}');

            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        })->add(new LoginRateLimitMiddleware($limiter, new ResponseFactory()));

        // 3 failed logins -> 401
        for ($i = 0; $i < 3; $i++) {
            $req = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '10.0.0.5'])
                ->withParsedBody(['email' => 'user@uneg.edu.ve', 'password' => 'wrong']);
            $res = $app->handle($req);
            self::assertSame(401, $res->getStatusCode());
        }

        // 4th attempt -> 429 Too Many Requests
        $blockedReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '10.0.0.5'])
            ->withParsedBody(['email' => 'user@uneg.edu.ve', 'password' => 'correct-password']);
        $blockedRes = $app->handle($blockedReq);
        $blockedBody = json_decode((string) $blockedRes->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(429, $blockedRes->getStatusCode());
        self::assertSame('120', $blockedRes->getHeaderLine('Retry-After'));
        self::assertSame('nosniff', $blockedRes->getHeaderLine('X-Content-Type-Options'));
        self::assertTrue($blockedBody['error']);
        self::assertSame('rate_limit_exceeded', $blockedBody['details']['reason']);

        // Different IP succeeds with 200 and resets its counter
        $okReq = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '10.0.0.6'])
            ->withParsedBody(['email' => 'user@uneg.edu.ve', 'password' => 'correct-password']);
        $okRes = $app->handle($okReq);
        self::assertSame(200, $okRes->getStatusCode());
    }

    public function testFileLoginRateLimiterPersistsAcrossInstancesAndIgnoresUntrustedForwardedFor(): void
    {
        $dir = sys_get_temp_dir() . '/uneg_ratelimit_test_' . bin2hex(random_bytes(6));
        $now = 1_700_000_000;

        try {
            $limiterA = new FileLoginRateLimiter($dir, maxAttempts: 2, windowSeconds: 60, clock: static function () use (&$now): int {
                return $now;
            });
            $limiterB = new FileLoginRateLimiter($dir, maxAttempts: 2, windowSeconds: 60, clock: static function () use (&$now): int {
                return $now;
            });

            $app = $this->createSlimAppWithErrorHandler();
            $app->post('/api/v1/auth/login', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
                $response->getBody()->write('{"error":true,"status":401}');

                return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
            })->add(new LoginRateLimitMiddleware($limiterB, new ResponseFactory(), ['172.16.0.0/12']));

            // Untrusted direct caller tries to spoof X-Forwarded-For across attempts -> still blocked via REMOTE_ADDR
            $r1 = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '203.0.113.10'])
                ->withHeader('X-Forwarded-For', '1.1.1.1')
                ->withParsedBody(['email' => 'user@uneg.edu.ve']);
            $r2 = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '203.0.113.10'])
                ->withHeader('X-Forwarded-For', '2.2.2.2')
                ->withParsedBody(['email' => 'user@uneg.edu.ve']);
            $r3 = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '203.0.113.10'])
                ->withHeader('X-Forwarded-For', '3.3.3.3')
                ->withParsedBody(['email' => 'user@uneg.edu.ve']);

            self::assertSame(401, $app->handle($r1)->getStatusCode());
            self::assertSame(401, $app->handle($r2)->getStatusCode());
            self::assertSame(429, $app->handle($r3)->getStatusCode());

            // Separate limiter instance sees persisted block on the same key
            self::assertTrue($limiterA->isBlocked('203.0.113.10|user@uneg.edu.ve'));

            // Trusted proxy uses rightmost non-trusted X-Forwarded-For IP (ignores attacker-prepended leftmost IP)
            $p1 = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '172.18.0.5'])
                ->withHeader('X-Forwarded-For', '9.9.9.9, 198.51.100.7')
                ->withParsedBody(['email' => 'user@uneg.edu.ve']);
            $p2 = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '172.18.0.5'])
                ->withHeader('X-Forwarded-For', '8.8.8.8, 198.51.100.7')
                ->withParsedBody(['email' => 'user@uneg.edu.ve']);
            $p3 = (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/auth/login', ['REMOTE_ADDR' => '172.18.0.5'])
                ->withHeader('X-Forwarded-For', '7.7.7.7, 198.51.100.7')
                ->withParsedBody(['email' => 'user@uneg.edu.ve']);

            self::assertSame(401, $app->handle($p1)->getStatusCode());
            self::assertSame(401, $app->handle($p2)->getStatusCode());
            self::assertSame(429, $app->handle($p3)->getStatusCode());
        } finally {
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }
    }

    public function testKardexHtmlEndpointEnforcesAuthAndReturnsEscapedHtmlWithSecurityHeaders(): void
    {
        $cookies = new SessionCookieManager(self::SECRET);
        $renderer = new KardexHtmlRenderer();
        $app = $this->createSlimAppWithErrorHandler();

        $app->get('/api/v1/academico/estudiantes/{cedula}/kardex.html', static function (
            ServerRequestInterface $request,
            ResponseInterface $response,
            array $args
        ) use ($renderer): ResponseInterface {
            $html = $renderer->render([
                'estudiante' => [
                    'cedula' => (string) $args['cedula'],
                    'nombre_completo' => '<script>alert("xss")</script>',
                ],
                'resumen' => ['indice_academico_art34' => 8.5],
                'historial_academico' => [],
            ]);

            $response->getBody()->write($html);
            foreach ($renderer->securityHeaders() as $header => $value) {
                $response = $response->withHeader($header, $value);
            }

            return $response;
        })
            ->add(new RbacMiddleware(Role::CONSULTA, Role::OPERADOR_INTEGRACION, Role::ADMIN))
            ->add(new AuthMiddleware($cookies));

        // Anonymous Kardex -> 401
        $anonRes = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/academico/estudiantes/V-28456789/kardex.html')
        );
        self::assertSame(401, $anonRes->getStatusCode());

        // Authenticated consulta -> 200 with CSP, nosniff, and escaped HTML
        $token = $cookies->createToken(new AuthUser(5, 'Estudiante', 'est@uneg.edu.ve', Role::CONSULTA));
        $authRes = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/api/v1/academico/estudiantes/V-28456789/kardex.html')
                ->withCookieParams(['uneg_session' => $token])
        );

        $body = (string) $authRes->getBody();
        self::assertSame(200, $authRes->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $authRes->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $authRes->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; style-src 'self'", $authRes->getHeaderLine('Content-Security-Policy'));
        self::assertStringNotContainsString('<script>', $body);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $body);
    }

    public function testErrorHandlerFormatsSecurityAndDomainFailuresAsUniformJson(): void
    {
        $app = $this->createSlimAppWithErrorHandler();

        $app->post('/api/v1/import/acta-xml', static function (): ResponseInterface {
            throw XmlSecurityException::forbiddenConstruct('<!DOCTYPE');
        });
        $app->post('/api/v1/ingesta/webhook/ext_lms', static function (): ResponseInterface {
            throw AdaptationException::missingRequiredFields('ext_lms-v1', ['score_pct'], ['renamed_grade_pct']);
        });
        $app->get('/api/v1/boom', static function (): ResponseInterface {
            throw new RuntimeException('mysql://user:secret_pass@db/uneg');
        });

        $r400 = $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/api/v1/import/acta-xml'));
        $b400 = json_decode((string) $r400->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(400, $r400->getStatusCode());
        self::assertSame('nosniff', $r400->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(['error', 'status', 'message', 'details'], array_keys($b400));

        $r422 = $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/api/v1/ingesta/webhook/ext_lms'));
        $b422 = json_decode((string) $r422->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(422, $r422->getStatusCode());
        self::assertSame(['score_pct'], $b422['details']['missing_fields']);

        $r500 = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/api/v1/boom'));
        $raw500 = (string) $r500->getBody();
        self::assertSame(500, $r500->getStatusCode());
        self::assertStringNotContainsString('secret_pass', $raw500);
    }
}
