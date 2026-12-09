<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Exception\AdaptationException;
use App\Http\Security\PasswordHasher;
use App\Infrastructure\Persistence\PdoAdminRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Admin-only RBAC endpoints for managing source systems, decoupled storage profiles,
 * users, and security/precedence audit logs.
 */
final class AdminController extends AbstractApiController
{
    public function __construct(
        private readonly PdoAdminRepository $adminRepo,
        private readonly PasswordHasher $passwordHasher,
    ) {
    }

    public function listSistemasFuente(Request $request, Response $response): Response
    {
        $soloActivos = $this->queryBool($request, 'solo_activos', false);

        return $this->json($response, ['items' => $this->adminRepo->listSistemasFuente($soloActivos)]);
    }

    public function upsertSistemaFuente(Request $request, Response $response): Response
    {
        $body = $this->parseJsonBody($request);
        foreach (['codigo', 'nombre', 'dominio_autoritativo', 'version_activa', 'endpoint_base'] as $req) {
            if (!is_string($body[$req] ?? null) || trim($body[$req]) === '') {
                throw AdaptationException::missingRequiredFields('sistemas_fuente', [$req]);
            }
        }

        $configJson = is_array($body['config_json'] ?? null) ? $body['config_json'] : [];
        $prioridad = (int) ($body['prioridad_precedencia'] ?? 1);
        $activo = (bool) ($body['activo'] ?? true);

        $id = $this->wrapValidation(fn (): int => $this->adminRepo->upsertSistemaFuente(
            trim((string) $body['codigo']),
            trim((string) $body['nombre']),
            trim((string) $body['dominio_autoritativo']),
            trim((string) $body['version_activa']),
            trim((string) $body['endpoint_base']),
            $configJson,
            $prioridad,
            $activo,
        ));

        return $this->json($response, [
            'id' => $id,
            'codigo' => trim((string) $body['codigo']),
        ], 200);
    }

    public function listAlmacenamientos(Request $request, Response $response): Response
    {
        $soloActivos = $this->queryBool($request, 'solo_activos', false);

        return $this->json($response, ['items' => $this->adminRepo->listAlmacenamientos($soloActivos)]);
    }

    public function upsertAlmacenamiento(Request $request, Response $response): Response
    {
        $body = $this->parseJsonBody($request);
        foreach (['codigo', 'nombre', 'driver', 'base_uri'] as $req) {
            if (!is_string($body[$req] ?? null) || trim($body[$req]) === '') {
                throw AdaptationException::missingRequiredFields('almacenamientos', [$req]);
            }
        }

        $configJson = is_array($body['config_json'] ?? null) ? $body['config_json'] : [];
        $esPredeterminado = (bool) ($body['es_predeterminado'] ?? false);
        $activo = (bool) ($body['activo'] ?? true);

        $id = $this->wrapValidation(fn (): int => $this->adminRepo->upsertAlmacenamiento(
            trim((string) $body['codigo']),
            trim((string) $body['nombre']),
            trim((string) $body['driver']),
            trim((string) $body['base_uri']),
            $configJson,
            $esPredeterminado,
            $activo,
        ));

        return $this->json($response, [
            'id' => $id,
            'codigo' => trim((string) $body['codigo']),
        ], 200);
    }

    public function listUsuarios(Request $request, Response $response): Response
    {
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $rol = $this->queryNullableString($request, 'rol');
        $sort = $this->queryString($request, 'sort', 'id_asc');

        $items = $this->wrapValidation(fn (): array => $this->adminRepo->listUsuarios($limit, $offset, $rol, null, $sort));

        return $this->json($response, [
            'total' => count($items),
            'items' => $items,
        ]);
    }

    public function createUsuario(Request $request, Response $response): Response
    {
        $body = $this->parseJsonBody($request);
        foreach (['nombre', 'email', 'password', 'rol'] as $req) {
            if (!is_string($body[$req] ?? null) || trim($body[$req]) === '') {
                throw AdaptationException::missingRequiredFields('usuarios', [$req]);
            }
        }

        $hash = $this->passwordHasher->hash((string) $body['password']);
        $activo = (bool) ($body['activo'] ?? true);

        $id = $this->wrapValidation(fn (): int => $this->adminRepo->createUsuario(
            trim((string) $body['nombre']),
            strtolower(trim((string) $body['email'])),
            $hash,
            trim((string) $body['rol']),
            $activo,
        ));

        return $this->json($response, [
            'id' => $id,
            'email' => strtolower(trim((string) $body['email'])),
            'rol' => trim((string) $body['rol']),
        ], 201);
    }

    /**
     * @param array<string, string> $args
     */
    public function updateUsuario(Request $request, Response $response, array $args): Response
    {
        $rawId = $args['id'] ?? '';
        if (!ctype_digit((string) $rawId) || (int) $rawId < 1) {
            throw AdaptationException::invalidStructure('usuarios', 'invalid_id', 'ID de usuario inválido.');
        }

        $body = $this->parseJsonBody($request);
        foreach (['nombre', 'rol'] as $req) {
            if (!is_string($body[$req] ?? null) || trim($body[$req]) === '') {
                throw AdaptationException::missingRequiredFields('usuarios', [$req]);
            }
        }
        $activo = (bool) ($body['activo'] ?? true);

        $updated = $this->wrapValidation(fn (): bool => $this->adminRepo->updateUsuario(
            (int) $rawId,
            trim((string) $body['nombre']),
            trim((string) $body['rol']),
            $activo,
        ));

        if (!$updated && $this->adminRepo->findUsuarioById((int) $rawId) === null) {
            throw $this->notFound(sprintf('Usuario %s no encontrado.', $rawId), 'user_not_found');
        }

        return $this->json($response, ['id' => (int) $rawId, 'updated' => true]);
    }

    public function listAuditoria(Request $request, Response $response): Response
    {
        $limit = $this->queryInt($request, 'limit', 50, 1, 200);
        $offset = $this->queryInt($request, 'offset', 0, 0, 10000);
        $accion = $this->queryNullableString($request, 'accion');
        $entidad = $this->queryNullableString($request, 'entidad');
        $sort = $this->queryString($request, 'sort', 'fecha_desc');

        $items = $this->wrapValidation(fn (): array => $this->adminRepo->listAuditoriaEventos(
            $limit,
            $offset,
            $accion,
            $entidad,
            $sort,
        ));

        return $this->json($response, [
            'total' => count($items),
            'items' => $items,
        ]);
    }
}
