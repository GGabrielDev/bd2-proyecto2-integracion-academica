<?php

declare(strict_types=1);

use App\Domain\Policy\SourceOfTruthPolicy;
use App\Http\ErrorHandler;
use App\Http\JsonStderrLogger;
use App\Infrastructure\Database\PdoFactory;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;

return [
    'settings' => static function (): array {
        $env = static function (string $key, string $default = ''): string {
            if (array_key_exists($key, $_ENV)) {
                return (string) $_ENV[$key];
            }
            $value = getenv($key);

            return $value !== false ? $value : $default;
        };

        $appEnv = strtolower($env('APP_ENV', 'production'));
        $appDebug = filter_var($env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN);

        return [
            'app_env' => $appEnv,
            'app_debug' => $appDebug,
            'production_mode' => $appEnv === 'production' || !$appDebug,
            'external_api_base_url' => $env('EXTERNAL_API_BASE_URL', 'http://localhost'),
            'db' => [
                'host' => $env('DB_HOST'),
                'port' => (int) $env('DB_PORT', '3306'),
                'database' => $env('DB_DATABASE'),
                'username' => $env('DB_USERNAME'),
                'password' => $env('DB_PASSWORD'),
                'charset' => $env('DB_CHARSET', 'utf8mb4'),
            ],
        ];
    },

    LoggerInterface::class => static fn (): LoggerInterface => new JsonStderrLogger(),

    ResponseFactoryInterface::class => static fn (): ResponseFactoryInterface => new ResponseFactory(),

    PDO::class => static function (ContainerInterface $container): PDO {
        /** @var array{db: array<string, mixed>} $settings */
        $settings = $container->get('settings');

        return PdoFactory::createFromConfig($settings['db']);
    },

    SourceOfTruthPolicy::class => static fn (): SourceOfTruthPolicy => new SourceOfTruthPolicy(),

    ErrorHandler::class => static function (ContainerInterface $container): ErrorHandler {
        /** @var array{production_mode: bool} $settings */
        $settings = $container->get('settings');

        return new ErrorHandler(
            responseFactory: $container->get(ResponseFactoryInterface::class),
            logger: $container->get(LoggerInterface::class),
            productionMode: $settings['production_mode'],
        );
    },
];
