<?php

declare(strict_types=1);

use Slim\App;

/**
 * Modular route loader registering every module under config/routes/*.php.
 */
return static function (App $app): void {
    $routeFiles = glob(__DIR__ . '/routes/*.php') ?: [];
    sort($routeFiles);

    foreach ($routeFiles as $file) {
        $registrar = require $file;
        if (is_callable($registrar)) {
            $registrar($app);
        }
    }
};
