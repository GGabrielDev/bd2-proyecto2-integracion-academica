<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Security\AuthUser;
use App\Http\Security\PasswordHasher;
use App\Http\Security\Role;
use App\Http\Security\SessionCookieManager;
use App\Infrastructure\Persistence\PdoAdminRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpUnauthorizedException;

/**
 * Handles Argon2id authentication, signed HttpOnly session cookies, and current user inspection.
 */
final class AuthController extends AbstractApiController
{
    public function __construct(
        private readonly PdoAdminRepository $adminRepo,
        private readonly PasswordHasher $passwordHasher,
        private readonly SessionCookieManager $cookieManager,
    ) {
    }

    public function login(Request $request, Response $response): Response
    {
        $body = $this->parseJsonBody($request);
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || $password === '') {
            throw new HttpBadRequestException($request, 'Se requieren "email" y "password".');
        }

        $userRow = $this->adminRepo->findUsuarioByEmail($email);
        if (
            $userRow === null
            || ((int) ($userRow['activo'] ?? 0)) !== 1
            || !$this->passwordHasher->verify($password, (string) ($userRow['password_hash'] ?? ''))
        ) {
            return $this->json($response, [
                'error' => true,
                'status' => 401,
                'message' => 'Credenciales inválidas.',
                'details' => ['reason' => 'invalid_credentials'],
            ], 401);
        }

        $role = Role::from((string) $userRow['rol']);
        $authUser = new AuthUser(
            id: (int) $userRow['id'],
            nombre: (string) $userRow['nombre'],
            email: (string) $userRow['email'],
            rol: $role,
        );

        $serverParams = $request->getServerParams();
        $ip = is_string($serverParams['REMOTE_ADDR'] ?? null) ? $serverParams['REMOTE_ADDR'] : null;
        $this->adminRepo->recordAuditoria(
            accion: 'auth_login_ok',
            entidad: 'usuarios',
            referenciaId: (string) $authUser->id,
            detalle: ['email' => $authUser->email, 'rol' => $authUser->rol->value],
            usuarioId: $authUser->id,
            ipOrigen: $ip,
        );

        $cookieHeader = $this->cookieManager->issueCookieHeader($authUser);

        return $this->json($response, [
            'authenticated' => true,
            'user' => [
                'id' => $authUser->id,
                'nombre' => $authUser->nombre,
                'email' => $authUser->email,
                'rol' => $authUser->rol->value,
            ],
        ])->withHeader('Set-Cookie', $cookieHeader);
    }

    public function logout(Request $request, Response $response): Response
    {
        return $this->json($response, ['authenticated' => false])
            ->withHeader('Set-Cookie', $this->cookieManager->clearCookieHeader());
    }

    public function me(Request $request, Response $response): Response
    {
        $user = $this->authUser($request);
        if ($user === null) {
            throw new HttpUnauthorizedException($request, 'Autenticación requerida.');
        }

        return $this->json($response, [
            'authenticated' => true,
            'user' => [
                'id' => $user->id,
                'nombre' => $user->nombre,
                'email' => $user->email,
                'rol' => $user->rol->value,
            ],
        ]);
    }
}
