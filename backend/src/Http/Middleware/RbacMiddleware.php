<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\AuthUser;
use App\Http\Security\Role;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpUnauthorizedException;

/**
 * Enforces RBAC role membership on protected UNEG API routes.
 */
final class RbacMiddleware implements MiddlewareInterface
{
    /** @var list<Role> */
    private readonly array $allowedRoles;

    public function __construct(Role ...$allowedRoles)
    {
        $this->allowedRoles = array_values($allowedRoles);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $request->getAttribute(AuthMiddleware::AUTH_USER_ATTRIBUTE);
        if (!$user instanceof AuthUser) {
            throw new HttpUnauthorizedException($request, 'Autenticación requerida.');
        }

        if (!in_array($user->rol, $this->allowedRoles, true)) {
            throw new HttpForbiddenException($request, 'No posee permisos suficientes para acceder a este recurso.');
        }

        return $handler->handle($request);
    }
}
