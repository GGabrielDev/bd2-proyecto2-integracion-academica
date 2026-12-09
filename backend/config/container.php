<?php

declare(strict_types=1);

use DI\Container;
use DI\ContainerBuilder;

/**
 * Modular DI container factory loading all definitions from config/container/*.php.
 *
 * @param array<string, mixed> $overrides
 */
return static function (array $overrides = []): Container {
    $builder = new ContainerBuilder();
    $builder->useAutowiring(true);

    $definitionFiles = glob(__DIR__ . '/container/*.php') ?: [];
    sort($definitionFiles);

    foreach ($definitionFiles as $file) {
        $definitions = require $file;
        if (is_array($definitions)) {
            $builder->addDefinitions($definitions);
        }
    }

    if ($overrides !== []) {
        $builder->addDefinitions($overrides);
    }

    return $builder->build();
};
