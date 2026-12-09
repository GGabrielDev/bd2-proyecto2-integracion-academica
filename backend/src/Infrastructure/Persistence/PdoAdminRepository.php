<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use InvalidArgumentException;

/**
 * Native PDO administration repository for RBAC users, source systems,
 * decoupled ArchiveStorage profiles (.env references only), archived reports, and audit logs.
 */
final class PdoAdminRepository extends AbstractPdoRepository
{
    /** @var list<string> */
    private const array ALLOWED_ROLES = ['admin', 'operador_integracion', 'consulta'];

    /** @var list<string> */
    private const array ALLOWED_DRIVERS = ['local_mount', 's3_compatible', 'remote_http'];

    /** @var list<string> */
    private const array ALLOWED_DOMAINS = ['estudiantes', 'beneficios_estudiantiles', 'inscripciones', 'calificaciones'];

    /** @var list<string> */
    private const array ALLOWED_REPORT_TYPES = ['kardex', 'rendimiento_asignatura', 'auditoria_ingesta', 'acta_xml'];

    /** @var list<string> */
    private const array ALLOWED_REPORT_FORMATS = ['json', 'xml', 'csv', 'html'];

    /** @var array<string, string> */
    private const array USUARIO_SORT_WHITELIST = [
        'id_asc' => 'id ASC',
        'nombre_asc' => 'nombre ASC',
        'creado_desc' => 'creado_en DESC',
    ];

    /** @var array<string, string> */
    private const array AUDITORIA_SORT_WHITELIST = [
        'fecha_desc' => 'ae.creado_en DESC, ae.id DESC',
        'fecha_asc' => 'ae.creado_en ASC, ae.id ASC',
    ];

    /**
     * @return array<string, mixed>|null
     */
    public function findUsuarioByEmail(string $email): ?array
    {
        $row = $this->prepareAndExecute(
            'SELECT id, nombre, email, password_hash, rol, activo, creado_en, actualizado_en
             FROM usuarios
             WHERE email = :email
             LIMIT 1',
            ['email' => $email]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUsuarioById(int $id): ?array
    {
        $row = $this->prepareAndExecute(
            'SELECT id, nombre, email, rol, activo, creado_en, actualizado_en
             FROM usuarios
             WHERE id = :id
             LIMIT 1',
            ['id' => $id]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listUsuarios(
        int $limit = 50,
        int $offset = 0,
        ?string $rol = null,
        ?bool $activo = null,
        string $sortBy = 'id_asc',
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $orderBy = $this->resolveMappedWhitelist($sortBy, self::USUARIO_SORT_WHITELIST, 'sortBy');

        $params = ['limit' => $limit, 'offset' => $offset];
        $clauses = ['1 = 1'];

        if ($rol !== null && $rol !== '') {
            $this->assertInWhitelist($rol, self::ALLOWED_ROLES, 'rol');
            $clauses[] = 'rol = :rol';
            $params['rol'] = $rol;
        }

        if ($activo !== null) {
            $clauses[] = 'activo = :activo';
            $params['activo'] = $activo;
        }

        $sql = sprintf(
            'SELECT id, nombre, email, rol, activo, creado_en, actualizado_en
             FROM usuarios
             WHERE %s
             ORDER BY %s
             LIMIT :limit OFFSET :offset',
            implode(' AND ', $clauses),
            $orderBy
        );

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->prepareAndExecute($sql, $params)->fetchAll();

        return $rows;
    }

    public function createUsuario(
        string $nombre,
        string $email,
        string $passwordHash,
        string $rol = 'consulta',
        bool $activo = true,
    ): int {
        $this->assertInWhitelist($rol, self::ALLOWED_ROLES, 'rol');
        $hashInfo = password_get_info($passwordHash);
        if (($hashInfo['algoName'] ?? 'unknown') === 'unknown') {
            throw new InvalidArgumentException('password_hash debe corresponder a un hash Argon2id/password_hash válido.');
        }

        $this->prepareAndExecute(
            'INSERT INTO usuarios (nombre, email, password_hash, rol, activo)
             VALUES (:nombre, :email, :password_hash, :rol, :activo)',
            [
                'nombre' => $nombre,
                'email' => $email,
                'password_hash' => $passwordHash,
                'rol' => $rol,
                'activo' => $activo,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    public function updateUsuario(int $id, string $nombre, string $rol, bool $activo): bool
    {
        $this->assertInWhitelist($rol, self::ALLOWED_ROLES, 'rol');

        $stmt = $this->prepareAndExecute(
            'UPDATE usuarios
             SET nombre = :nombre, rol = :rol, activo = :activo
             WHERE id = :id',
            [
                'nombre' => $nombre,
                'rol' => $rol,
                'activo' => $activo,
                'id' => $id,
            ]
        );

        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSistemasFuente(bool $soloActivos = false): array
    {
        $where = $soloActivos ? 'WHERE activo = 1' : '';

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->prepareAndExecute(
            sprintf(
                'SELECT id, codigo, nombre, dominio_autoritativo, version_activa,
                        endpoint_base, config_json, prioridad_precedencia, activo
                 FROM sistemas_fuente
                 %s
                 ORDER BY prioridad_precedencia ASC, id ASC',
                $where
            )
        )->fetchAll();

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findSistemaFuenteByCodigo(string $codigo): ?array
    {
        $row = $this->prepareAndExecute(
            'SELECT id, codigo, nombre, dominio_autoritativo, version_activa,
                    endpoint_base, config_json, prioridad_precedencia, activo
             FROM sistemas_fuente
             WHERE codigo = :codigo
             LIMIT 1',
            ['codigo' => $codigo]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $configJson
     */
    public function upsertSistemaFuente(
        string $codigo,
        string $nombre,
        string $dominioAutoritativo,
        string $versionActiva,
        string $endpointBase,
        array $configJson,
        int $prioridadPrecedencia = 1,
        bool $activo = true,
    ): int {
        $this->assertInWhitelist($dominioAutoritativo, self::ALLOWED_DOMAINS, 'dominio_autoritativo');
        $this->assertNoPlaintextSecretsOrOsPaths($configJson, $endpointBase);

        $this->prepareAndExecute(
            'INSERT INTO sistemas_fuente (
                codigo, nombre, dominio_autoritativo, version_activa, endpoint_base,
                config_json, prioridad_precedencia, activo
            ) VALUES (
                :codigo, :nombre, :dominio_autoritativo, :version_activa, :endpoint_base,
                :config_json, :prioridad_precedencia, :activo
            ) AS new_sf
            ON DUPLICATE KEY UPDATE
                nombre = new_sf.nombre,
                dominio_autoritativo = new_sf.dominio_autoritativo,
                version_activa = new_sf.version_activa,
                endpoint_base = new_sf.endpoint_base,
                config_json = new_sf.config_json,
                prioridad_precedencia = new_sf.prioridad_precedencia,
                activo = new_sf.activo',
            [
                'codigo' => $codigo,
                'nombre' => $nombre,
                'dominio_autoritativo' => $dominioAutoritativo,
                'version_activa' => $versionActiva,
                'endpoint_base' => $endpointBase,
                'config_json' => $this->encodeJsonObject($configJson),
                'prioridad_precedencia' => $prioridadPrecedencia,
                'activo' => $activo,
            ]
        );

        $id = $this->prepareAndExecute(
            'SELECT id FROM sistemas_fuente WHERE codigo = :codigo LIMIT 1',
            ['codigo' => $codigo]
        )->fetchColumn();

        return (int) $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAlmacenamientos(bool $soloActivos = false): array
    {
        $where = $soloActivos ? 'WHERE activo = 1' : '';

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->prepareAndExecute(
            sprintf(
                'SELECT id, codigo, nombre, driver, base_uri, config_json, es_predeterminado, activo, creado_en
                 FROM almacenamientos
                 %s
                 ORDER BY es_predeterminado DESC, id ASC',
                $where
            )
        )->fetchAll();

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAlmacenamientoByCodigo(string $codigo): ?array
    {
        $row = $this->prepareAndExecute(
            'SELECT id, codigo, nombre, driver, base_uri, config_json, es_predeterminado, activo, creado_en
             FROM almacenamientos
             WHERE codigo = :codigo
             LIMIT 1',
            ['codigo' => $codigo]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findDefaultAlmacenamiento(): ?array
    {
        $row = $this->prepareAndExecute(
            'SELECT id, codigo, nombre, driver, base_uri, config_json, es_predeterminado, activo, creado_en
             FROM almacenamientos
             WHERE activo = 1 AND es_predeterminado = 1
             LIMIT 1'
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $configJson
     */
    public function upsertAlmacenamiento(
        string $codigo,
        string $nombre,
        string $driver,
        string $baseUri,
        array $configJson,
        bool $esPredeterminado = false,
        bool $activo = true,
    ): int {
        $this->assertInWhitelist($driver, self::ALLOWED_DRIVERS, 'driver');
        $this->assertNoPlaintextSecretsOrOsPaths($configJson, $baseUri);

        return $this->runInTransaction(function () use (
            $codigo,
            $nombre,
            $driver,
            $baseUri,
            $configJson,
            $esPredeterminado,
            $activo,
        ): int {
            if ($esPredeterminado) {
                $this->prepareAndExecute('UPDATE almacenamientos SET es_predeterminado = 0 WHERE es_predeterminado = 1');
            }

            $this->prepareAndExecute(
                'INSERT INTO almacenamientos (
                    codigo, nombre, driver, base_uri, config_json, es_predeterminado, activo
                ) VALUES (
                    :codigo, :nombre, :driver, :base_uri, :config_json, :es_predeterminado, :activo
                ) AS new_alm
                ON DUPLICATE KEY UPDATE
                    nombre = new_alm.nombre,
                    driver = new_alm.driver,
                    base_uri = new_alm.base_uri,
                    config_json = new_alm.config_json,
                    es_predeterminado = new_alm.es_predeterminado,
                    activo = new_alm.activo',
                [
                    'codigo' => $codigo,
                    'nombre' => $nombre,
                    'driver' => $driver,
                    'base_uri' => $baseUri,
                    'config_json' => $this->encodeJsonObject($configJson),
                    'es_predeterminado' => $esPredeterminado,
                    'activo' => $activo,
                ]
            );

            $id = $this->prepareAndExecute(
                'SELECT id FROM almacenamientos WHERE codigo = :codigo LIMIT 1',
                ['codigo' => $codigo]
            )->fetchColumn();

            return (int) $id;
        });
    }

    /**
     * @param array<string, mixed>|null $parametros
     */
    public function recordReporteArchivado(
        string $uuidReporte,
        string $tipoReporte,
        string $formato,
        int $almacenamientoId,
        string $storageKey,
        string $mimeType,
        int $tamanoBytes,
        string $checksumSha256,
        ?array $parametros = null,
        ?int $generadoPor = null,
    ): int {
        $this->assertInWhitelist($tipoReporte, self::ALLOWED_REPORT_TYPES, 'tipo_reporte');
        $this->assertInWhitelist($formato, self::ALLOWED_REPORT_FORMATS, 'formato');
        $this->assertNotAbsoluteOsPath($storageKey, 'storage_key');

        $this->prepareAndExecute(
            'INSERT INTO reportes_archivados (
                uuid_reporte, tipo_reporte, formato, almacenamiento_id, storage_key,
                mime_type, tamano_bytes, checksum_sha256, parametros_json, generado_por
            ) VALUES (
                :uuid_reporte, :tipo_reporte, :formato, :almacenamiento_id, :storage_key,
                :mime_type, :tamano_bytes, :checksum_sha256, :parametros_json, :generado_por
            )',
            [
                'uuid_reporte' => $uuidReporte,
                'tipo_reporte' => $tipoReporte,
                'formato' => $formato,
                'almacenamiento_id' => $almacenamientoId,
                'storage_key' => $storageKey,
                'mime_type' => $mimeType,
                'tamano_bytes' => max(0, $tamanoBytes),
                'checksum_sha256' => $checksumSha256,
                'parametros_json' => $parametros !== null ? $this->encodeJsonObject($parametros) : null,
                'generado_por' => $generadoPor,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findReporteByUuid(string $uuidReporte): ?array
    {
        $row = $this->prepareAndExecute(
            'SELECT ra.*, al.codigo AS almacenamiento_codigo, al.driver AS almacenamiento_driver
             FROM reportes_archivados ra
             INNER JOIN almacenamientos al ON al.id = ra.almacenamiento_id
             WHERE ra.uuid_reporte = :uuid_reporte
             LIMIT 1',
            ['uuid_reporte' => $uuidReporte]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listReportesArchivados(
        int $limit = 50,
        int $offset = 0,
        ?string $tipoReporte = null,
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $params = ['limit' => $limit, 'offset' => $offset];
        $where = '';

        if ($tipoReporte !== null && $tipoReporte !== '') {
            $this->assertInWhitelist($tipoReporte, self::ALLOWED_REPORT_TYPES, 'tipo_reporte');
            $where = 'WHERE ra.tipo_reporte = :tipo_reporte';
            $params['tipo_reporte'] = $tipoReporte;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->prepareAndExecute(
            sprintf(
                'SELECT ra.id, ra.uuid_reporte, ra.tipo_reporte, ra.formato, ra.almacenamiento_id,
                        ra.storage_key, ra.mime_type, ra.tamano_bytes, ra.checksum_sha256,
                        ra.parametros_json, ra.generado_por, ra.creado_en
                 FROM reportes_archivados ra
                 %s
                 ORDER BY ra.creado_en DESC, ra.id DESC
                 LIMIT :limit OFFSET :offset',
                $where
            ),
            $params
        )->fetchAll();

        return $rows;
    }

    /**
     * @param array<string, mixed>|null $detalle
     */
    public function recordAuditoria(
        string $accion,
        ?string $entidad = null,
        ?string $referenciaId = null,
        ?array $detalle = null,
        ?int $usuarioId = null,
        ?string $ipOrigen = null,
    ): int {
        $this->prepareAndExecute(
            'INSERT INTO auditoria_eventos (usuario_id, accion, entidad, referencia_id, detalle_json, ip_origen)
             VALUES (:usuario_id, :accion, :entidad, :referencia_id, :detalle_json, :ip_origen)',
            [
                'usuario_id' => $usuarioId,
                'accion' => substr($accion, 0, 80),
                'entidad' => $entidad !== null ? substr($entidad, 0, 60) : null,
                'referencia_id' => $referenciaId !== null ? substr($referenciaId, 0, 120) : null,
                'detalle_json' => $detalle !== null ? $this->encodeJsonObject($detalle) : null,
                'ip_origen' => $ipOrigen !== null ? substr($ipOrigen, 0, 45) : null,
            ]
        );

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAuditoriaEventos(
        int $limit = 50,
        int $offset = 0,
        ?string $accion = null,
        ?string $entidad = null,
        string $sortBy = 'fecha_desc',
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $orderBy = $this->resolveMappedWhitelist($sortBy, self::AUDITORIA_SORT_WHITELIST, 'sortBy');

        $params = ['limit' => $limit, 'offset' => $offset];
        $clauses = ['1 = 1'];

        if ($accion !== null && $accion !== '') {
            $clauses[] = 'ae.accion = :accion';
            $params['accion'] = $accion;
        }
        if ($entidad !== null && $entidad !== '') {
            $clauses[] = 'ae.entidad = :entidad';
            $params['entidad'] = $entidad;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->prepareAndExecute(
            sprintf(
                'SELECT ae.id, ae.usuario_id, u.email AS usuario_email, ae.accion, ae.entidad,
                        ae.referencia_id, ae.detalle_json, ae.ip_origen, ae.creado_en
                 FROM auditoria_eventos ae
                 LEFT JOIN usuarios u ON u.id = ae.usuario_id
                 WHERE %s
                 ORDER BY %s
                 LIMIT :limit OFFSET :offset',
                implode(' AND ', $clauses),
                $orderBy
            ),
            $params
        )->fetchAll();

        return $rows;
    }

    /**
     * Rejects plaintext credentials and OS-rigid filesystem paths inside config_json or base URIs.
     *
     * @param array<mixed> $configJson
     */
    private function assertNoPlaintextSecretsOrOsPaths(array $configJson, string $baseUri): void
    {
        $this->assertNotAbsoluteOsPath($baseUri, 'base_uri / endpoint_base');

        $walk = function (mixed $node) use (&$walk): void {
            if (!is_array($node)) {
                return;
            }

            foreach ($node as $key => $value) {
                if (is_string($key)
                    && !str_ends_with(strtolower($key), '_env')
                    && preg_match('/(?:secret|token|password|passwd|pwd|api_key|access_key|private_key|secret_key)/i', $key) === 1
                ) {
                    throw new InvalidArgumentException(
                        sprintf('Prohibido almacenar secretos en texto plano ("%s"); usar referencia *_env hacia .env.', $key)
                    );
                }

                if (is_string($value)) {
                    $this->assertNotAbsoluteOsPath($value, (string) $key);
                } elseif (is_array($value)) {
                    $walk($value);
                }
            }
        };

        $walk($configJson);
    }

    private function assertNotAbsoluteOsPath(string $value, string $field): void
    {
        if (preg_match('#^(?:/(?:var|mnt|etc|home|root|srv|tmp|usr)/|[A-Za-z]:[\\\\/])#', $value) === 1) {
            throw new InvalidArgumentException(
                sprintf('Prohibido almacenar rutas absolutas del sistema operativo en %s ("%s").', $field, $value)
            );
        }

        if (preg_match('#://[^/@\s]+:[^/@\s]+@#', $value) === 1) {
            throw new InvalidArgumentException(
                sprintf('Prohibido almacenar credenciales embebidas en URI para %s.', $field)
            );
        }
    }
}
