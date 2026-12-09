<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Security\LoginRateLimiterInterface;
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
    /**
     * @param list<string> $trustedProxies
     */
    public function __construct(
        private readonly LoginRateLimiterInterface $rateLimiter,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly array $trustedProxies = [],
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
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));
        $ip = $this->resolveClientIp($remoteAddr, $request->getHeaderLine('X-Forwarded-For'));

        $body = $request->getParsedBody();
        $email = is_array($body) && is_string($body['email'] ?? null)
            ? strtolower(trim($body['email']))
            : '';

        return $ip . '|' . $email;
    }

    private function resolveClientIp(string $remoteAddr, string $forwardedFor): string
    {
        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }

        if ($forwardedFor === '' || !$this->isTrustedProxy($remoteAddr)) {
            return $remoteAddr;
        }

        $candidates = array_reverse(array_map('trim', explode(',', $forwardedFor)));
        foreach ($candidates as $candidate) {
            if ($candidate === '' || filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if (!$this->isTrustedProxy($candidate)) {
                return $candidate;
            }
        }

        return $remoteAddr;
    }

    private function isTrustedProxy(string $ip): bool
    {
        foreach ($this->trustedProxies as $cidrOrIp) {
            if ($this->ipMatchesCidr($ip, trim($cidrOrIp))) {
                return true;
            }
        }

        return false;
    }

    private function ipMatchesCidr(string $ip, string $cidrOrIp): bool
    {
        if ($cidrOrIp === '') {
            return false;
        }

        if (!str_contains($cidrOrIp, '/')) {
            return $ip === $cidrOrIp;
        }

        [$subnet, $maskStr] = explode('/', $cidrOrIp, 2);
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        if (!ctype_digit($maskStr)) {
            return false;
        }
        $mask = (int) $maskStr;
        if ($mask < 0 || $mask > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($mask, 8);
        $remainingBits = $mask % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $byteMask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $byteMask) === (ord($subnetBin[$fullBytes]) & $byteMask);
    }
}
