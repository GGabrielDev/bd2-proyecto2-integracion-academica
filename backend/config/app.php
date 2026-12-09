<?php

declare(strict_types=1);

use App\Http\ErrorHandler;
use Slim\App;
use Slim\Factory\AppFactory;

/**
 * Builds and configures the modular Slim 4 application instance.
 *
 * @param array<string, mixed> $containerOverrides
 */
return static function (array $containerOverrides = []): App {
    $containerFactory = require __DIR__ . '/container.php';
    $container = $containerFactory($containerOverrides);

    AppFactory::setContainer($container);
    $app = AppFactory::create();

    $app->addBodyParsingMiddleware();
    $app->addRoutingMiddleware();

    /** @var array{app_debug?: bool, production_mode?: bool} $settings */
    $settings = $container->get('settings');
    $displayErrorDetails = ($settings['app_debug'] ?? false) && !($settings['production_mode'] ?? true);

    $errorMiddleware = $app->addErrorMiddleware($displayErrorDetails, true, true);
    $errorMiddleware->setDefaultErrorHandler($container->get(ErrorHandler::class));

    $routeLoader = require __DIR__ . '/routes.php';
    $routeLoader($app);

    return $app;
};
