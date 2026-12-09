<?php

declare(strict_types=1);

namespace App\Http\Security;

use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * Issues and verifies HMAC-SHA256 session cookies with HttpOnly, Secure, and SameSite=Lax flags.
 */
final class SessionCookieManager
{
    public const string DEFAULT_COOKIE_NAME = 'uneg_session';
    public const int DEFAULT_TTL_SECONDS = 3600;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly string $secret,
        private readonly string $cookieName = self::DEFAULT_COOKIE_NAME,
        private readonly int $defaultTtlSeconds = self::DEFAULT_TTL_SECONDS,
        ?callable $clock = null,
        private readonly bool $secureCookie = true,
    ) {
        if (strlen($secret) < 16) {
            throw new InvalidArgumentException('El secreto de firma de sesión debe tener al menos 16 caracteres.');
        }

        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function getCookieName(): string
    {
        return $this->cookieName;
    }

    public function createToken(AuthUser $user, ?int $ttlSeconds = null): string
    {
        $ttl = $ttlSeconds ?? $this->defaultTtlSeconds;
        $payload = [
            'uid' => $user->id,
            'name' => $user->nombre,
            'email' => $user->email,
            'rol' => $user->rol->value,
            'exp' => ($this->clock)() + $ttl,
        ];

        $encodedPayload = $this->base64UrlEncode(
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $signature = $this->sign($encodedPayload);

        return $encodedPayload . '.' . $signature;
    }

    public function issueCookieHeader(AuthUser $user, ?int $ttlSeconds = null): string
    {
        $ttl = $ttlSeconds ?? $this->defaultTtlSeconds;
        $token = $this->createToken($user, $ttl);

        return sprintf(
            '%s=%s; Path=/; Max-Age=%d; HttpOnly%s; SameSite=Lax',
            $this->cookieName,
            $token,
            $ttl,
            $this->secureCookie ? '; Secure' : ''
        );
    }

    public function clearCookieHeader(): string
    {
        return sprintf(
            '%s=; Path=/; Max-Age=0; HttpOnly%s; SameSite=Lax',
            $this->cookieName,
            $this->secureCookie ? '; Secure' : ''
        );
    }

    public function parseUserFromCookieValue(?string $cookieValue): ?AuthUser
    {
        if ($cookieValue === null || $cookieValue === '') {
            return null;
        }

        $parts = explode('.', $cookieValue);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $providedSignature] = $parts;
        if ($encodedPayload === '' || $providedSignature === '') {
            return null;
        }

        $expectedSignature = $this->sign($encodedPayload);
        if (!hash_equals($expectedSignature, $providedSignature)) {
            return null;
        }

        $decodedJson = $this->base64UrlDecode($encodedPayload);
        if ($decodedJson === null) {
            return null;
        }

        try {
            $data = json_decode($decodedJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $exp = $data['exp'] ?? null;
        if (!is_int($exp) || $exp <= ($this->clock)()) {
            return null;
        }

        $rolValue = $data['rol'] ?? null;
        $role = is_string($rolValue) ? Role::tryFrom($rolValue) : null;
        if ($role === null) {
            return null;
        }

        $id = $data['uid'] ?? null;
        $nombre = $data['name'] ?? null;
        $email = $data['email'] ?? null;
        if (!is_int($id) || !is_string($nombre) || !is_string($email)) {
            return null;
        }

        return new AuthUser($id, $nombre, $email, $role);
    }

    private function sign(string $encodedPayload): string
    {
        return $this->base64UrlEncode(hash_hmac('sha256', $encodedPayload, $this->secret, true));
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder > 0) {
            $encoded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
