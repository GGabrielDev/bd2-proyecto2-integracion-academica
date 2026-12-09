<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\InMemoryLoginRateLimiter;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Enforces brute-force rate limiting on /api/v1/auth/login returning uniform 429 JSON.
 */
final class LoginRateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly InMemoryLoginRateLimiter $rateLimiter,
        private readonly ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $key = $this->resolveKey($request);

        if ($this->rateLimiter->isBlocked($key)) {
            $retryAfter = $this->rateLimiter->retryAfterSeconds($key);
            $payload = [
                'error' => true,
                'status' => 429,
                'message' => 'Demasiados intentos fallidos de inicio de sesión. Intente nuevamente más tarde.',
                'details' => [
                    'reason' => 'rate_limit_exceeded',
                    'retry_after_seconds' => $retryAfter,
                ],
            ];

            $response = $this->responseFactory->createResponse(429);
            $response->getBody()->write(
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );

            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Retry-After', (string) $retryAfter);
        }

        $response = $handler->handle($request);

        if ($response->getStatusCode() === 401) {
            $this->rateLimiter->recordFailure($key);
        } elseif ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $this->rateLimiter->reset($key);
        }

        return $response;
    }

    private function resolveKey(ServerRequestInterface $request): string
    {
        $serverParams = $request->getServerParams();
        $forwardedFor = $request->getHeaderLine('X-Forwarded-For');
        $ip = $forwardedFor !== ''
            ? trim(explode(',', $forwardedFor)[0])
            : (string) ($serverParams['REMOTE_ADDR'] ?? 'unknown');

        $body = $request->getParsedBody();
        $email = is_array($body) && is_string($body['email'] ?? null)
            ? strtolower(trim($body['email']))
            : '';

        return $ip . '|' . $email;
    }
}
