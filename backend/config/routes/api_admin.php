<?php

declare(strict_types=1);

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Middleware\LoginRateLimitMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Authentication endpoints (Argon2id + rate limiting) and admin-only RBAC configuration routes.
 */
return static function (App $app): void {
    $container = $app->getContainer();

    $loginRoute = $app->post('/api/v1/auth/login', [AuthController::class, 'login']);
    if ($container !== null && $container->has(LoginRateLimitMiddleware::class)) {
        $loginRoute->add($container->get(LoginRateLimitMiddleware::class));
    }

    $app->post('/api/v1/auth/logout', [AuthController::class, 'logout']);

    $meRoute = $app->get('/api/v1/auth/me', [AuthController::class, 'me']);
    if ($container !== null && $container->has('guard.rbac.consulta')) {
        $meRoute->add($container->get('guard.rbac.consulta'));
    }

    $adminGroup = $app->group('/api/v1', function (RouteCollectorProxy $proxy): void {
        $proxy->get('/sistemas-fuente', [AdminController::class, 'listSistemasFuente']);
        $proxy->post('/sistemas-fuente', [AdminController::class, 'upsertSistemaFuente']);
        $proxy->put('/sistemas-fuente', [AdminController::class, 'upsertSistemaFuente']);

        $proxy->get('/almacenamientos', [AdminController::class, 'listAlmacenamientos']);
        $proxy->post('/almacenamientos', [AdminController::class, 'upsertAlmacenamiento']);
        $proxy->put('/almacenamientos', [AdminController::class, 'upsertAlmacenamiento']);

        $proxy->get('/usuarios', [AdminController::class, 'listUsuarios']);
        $proxy->post('/usuarios', [AdminController::class, 'createUsuario']);
        $proxy->put('/usuarios/{id}', [AdminController::class, 'updateUsuario']);

        $proxy->get('/auditoria', [AdminController::class, 'listAuditoria']);
    });

    if ($container !== null && $container->has('guard.rbac.admin')) {
        $adminGroup->add($container->get('guard.rbac.admin'));
    }
};
