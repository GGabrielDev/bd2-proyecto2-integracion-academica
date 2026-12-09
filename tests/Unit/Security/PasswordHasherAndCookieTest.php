<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use App\Http\Security\AuthUser;
use App\Http\Security\PasswordHasher;
use App\Http\Security\Role;
use App\Http\Security\SessionCookieManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PasswordHasherAndCookieTest extends TestCase
{
    public function testPasswordHasherUsesArgon2idAndVerifiesCorrectly(): void
    {
        $hasher = new PasswordHasher();
        $hash = $hasher->hash('Uneg2026!ClaveSegura');

        self::assertStringStartsWith('$argon2id$', $hash);
        self::assertTrue($hasher->verify('Uneg2026!ClaveSegura', $hash));
        self::assertFalse($hasher->verify('clave-incorrecta', $hash));
        self::assertFalse($hasher->needsRehash($hash));

        $this->expectException(InvalidArgumentException::class);
        $hasher->hash('');
    }

    public function testArgon2idDetectsLegacyBcryptHashNeedsRehash(): void
    {
        $hasher = new PasswordHasher();
        $bcryptHash = password_hash('legacy-secret', PASSWORD_BCRYPT);

        self::assertTrue($hasher->needsRehash($bcryptHash));
        self::assertTrue($hasher->verify('legacy-secret', $bcryptHash));
    }

    public function testSessionCookieIncludesHttpOnlySecureSameSiteLaxAndVerifiesUser(): void
    {
        $now = 1_700_000_000;
        $manager = new SessionCookieManager(
            secret: 'test-signing-secret-32-bytes-minimum!',
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $user = new AuthUser(
            id: 7,
            nombre: 'Operador Integración',
            email: 'operador@uneg.edu.ve',
            rol: Role::OPERADOR_INTEGRACION,
        );

        $setCookie = $manager->issueCookieHeader($user, 3600);
        self::assertStringContainsString('uneg_session=', $setCookie);
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringContainsString('Secure', $setCookie);
        self::assertStringContainsString('SameSite=Lax', $setCookie);
        self::assertStringContainsString('Max-Age=3600', $setCookie);

        preg_match('/uneg_session=([^;]+)/', $setCookie, $matches);
        self::assertNotEmpty($matches[1]);

        $parsed = $manager->parseUserFromCookieValue($matches[1]);
        self::assertInstanceOf(AuthUser::class, $parsed);
        self::assertSame(7, $parsed->id);
        self::assertSame('Operador Integración', $parsed->nombre);
        self::assertSame('operador@uneg.edu.ve', $parsed->email);
        self::assertSame(Role::OPERADOR_INTEGRACION, $parsed->rol);

        $cleared = $manager->clearCookieHeader();
        self::assertStringContainsString('Max-Age=0', $cleared);
        self::assertStringContainsString('HttpOnly', $cleared);
        self::assertStringContainsString('Secure', $cleared);
        self::assertStringContainsString('SameSite=Lax', $cleared);
    }

    public function testTamperedExpiredOrUnknownRoleSessionCookieIsRejected(): void
    {
        $now = 1_700_000_000;
        $manager = new SessionCookieManager(
            secret: 'test-signing-secret-32-bytes-minimum!',
            clock: static function () use (&$now): int {
                return $now;
            },
        );

        $user = new AuthUser(1, 'Admin UNEG', 'admin@uneg.edu.ve', Role::ADMIN);
        $token = $manager->createToken($user, 60);

        // Tamper signature
        $parts = explode('.', $token);
        self::assertCount(2, $parts);
        $tamperedSig = $parts[0] . '.' . strrev($parts[1]);
        self::assertNull($manager->parseUserFromCookieValue($tamperedSig));

        // Tamper payload with invalid role signed with wrong secret
        $badRolePayload = rtrim(strtr(base64_encode((string) json_encode([
            'uid' => 1,
            'name' => 'Attacker',
            'email' => 'evil@uneg.edu.ve',
            'rol' => 'superadmin',
            'exp' => $now + 300,
        ])), '+/', '-_'), '=');
        self::assertNull($manager->parseUserFromCookieValue($badRolePayload . '.' . $parts[1]));

        // Expire token
        $now += 61;
        self::assertNull($manager->parseUserFromCookieValue($token));
    }

    public function testSessionCookieCanDisableSecureFlagForNonTlsTesting(): void
    {
        $manager = new SessionCookieManager(
            secret: 'test-signing-secret-32-bytes-minimum!',
            secureCookie: false,
        );
        $user = new AuthUser(2, 'Consulta', 'c@uneg.edu.ve', Role::CONSULTA);

        $issued = $manager->issueCookieHeader($user, 600);
        self::assertStringContainsString('HttpOnly', $issued);
        self::assertStringContainsString('SameSite=Lax', $issued);
        self::assertStringNotContainsString('; Secure', $issued);

        $cleared = $manager->clearCookieHeader();
        self::assertStringNotContainsString('; Secure', $cleared);
    }
}
