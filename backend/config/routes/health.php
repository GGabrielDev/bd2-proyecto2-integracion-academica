<?php

declare(strict_types=1);

use App\Domain\Contract\ArchiveStorageInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Slim\App;

return static function (App $app): void {
    $app->get('/api/v1/health', function (Request $request, Response $response): Response {
        $container = $this;
        /** @var array{db?: array<string, mixed>} $settings */
        $settings = $container->has('settings') ? $container->get('settings') : [];
        /** @var LoggerInterface|null $logger */
        $logger = $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null;

        $degraded = false;
        $checks = [
            'api' => ['status' => 'ok'],
            'database' => ['status' => 'not_configured'],
            'storage' => ['status' => 'not_configured'],
        ];

        $dbConfigured = !empty($settings['db']['host']) && !empty($settings['db']['database']);
        if ($dbConfigured) {
            try {
                /** @var PDO $pdo */
                $pdo = $container->get(PDO::class);
                $pdo->query('SELECT 1');
                $checks['database'] = ['status' => 'ok'];
            } catch (Throwable $exception) {
                $degraded = true;
                $checks['database'] = ['status' => 'unavailable'];
                $logger?->error('Database health check failed', [
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);
            }
        }

        if ($container->has(ArchiveStorageInterface::class)) {
            try {
                /** @var ArchiveStorageInterface $storage */
                $storage = $container->get(ArchiveStorageInterface::class);
                if ($storage->healthCheck()) {
                    $checks['storage'] = ['status' => 'ok'];
                } else {
                    $degraded = true;
                    $checks['storage'] = ['status' => 'unavailable'];
                }
            } catch (Throwable $exception) {
                $degraded = true;
                $checks['storage'] = ['status' => 'unavailable'];
                $logger?->error('ArchiveStorage health check failed', [
                    'exception_class' => $exception::class,
                    'exception_message' => $exception->getMessage(),
                ]);
            }
        }

        $statusCode = $degraded ? 503 : 200;
        $payload = [
            'status' => $degraded ? 'degraded' : 'ok',
            'service' => 'uneg-integracion-academica-api',
            'timestamp' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'checks' => $checks,
        ];

        $response->getBody()->write(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    });
};
