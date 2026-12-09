<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\SessionCookieManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpUnauthorizedException;

/**
 * Verifies the signed session cookie and attaches AuthUser to the request.
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public const string AUTH_USER_ATTRIBUTE = 'auth_user';

    public function __construct(
        private readonly SessionCookieManager $cookieManager,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $cookies = $request->getCookieParams();
        $rawCookie = $cookies[$this->cookieManager->getCookieName()] ?? null;
        $user = is_string($rawCookie) ? $this->cookieManager->parseUserFromCookieValue($rawCookie) : null;

        if ($user === null) {
            throw new HttpUnauthorizedException($request, 'Autenticación requerida.');
        }

        return $handler->handle($request->withAttribute(self::AUTH_USER_ATTRIBUTE, $user));
    }
}
