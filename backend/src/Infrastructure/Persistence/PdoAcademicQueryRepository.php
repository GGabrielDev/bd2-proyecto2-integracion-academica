<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Model\EstatusCace;
use App\Domain\Model\SedeUneg;
use App\Domain\Model\TipoUnidadCurricular;
use App\Domain\Policy\UnegScaleTable;
use InvalidArgumentException;

/**
 * Native PDO read repository implementing the 6 UNEG SQL+JSON queries
 * with explicit whitelists and EXPLAIN FORMAT=JSON inspection support.
 */
final class PdoAcademicQueryRepository extends AbstractPdoRepository
{
    /** @var array<string, string> */
    private const array KARDEX_SORT_WHITELIST = [
        'periodo_desc' => 'p.fecha_inicio DESC, a.codigo ASC',
        'periodo_asc' => 'p.fecha_inicio ASC, a.codigo ASC',
        'nota_desc' => 'c.nota_definitiva DESC, a.codigo ASC',
        'asignatura_asc' => 'a.codigo ASC, p.fecha_inicio DESC',
    ];

    /** @var array<string, string> */
    private const array BENEFICIO_SORT_WHITELIST = [
        'apellidos_asc' => 'e.apellidos ASC, e.nombres ASC',
        'cedula_asc' => 'e.cedula ASC',
    ];

    /** @var array<string, string> */
    private const array COMPETENCIA_SORT_WHITELIST = [
        'nota_desc' => 'c.nota_definitiva DESC, e.cedula ASC',
        'cedula_asc' => 'e.cedula ASC, a.codigo ASC',
    ];

    /** @var array<string, string> */
    private const array CATALOGO_SORT_WHITELIST = [
        'relevancia_desc' => 'relevancia DESC, a.codigo ASC',
        'codigo_asc' => 'a.codigo ASC',
        'nombre_asc' => 'a.nombre ASC',
        'creditos_desc' => 'a.creditos DESC, a.codigo ASC',
    ];

    /** @var list<string> */
    private const array ALLOWED_MODALIDADES_EVAL = [
        'presencial',
        'tutorial',
        'distancia',
        'extraordinaria',
    ];

    /** @var list<string> */
    private const array ALLOWED_MOMENTOS = [
        'inicial',
        'procesos',
        'integrador',
    ];

    /** @var list<string> */
    private const array ALLOWED_EVENT_STATES = [
        'integrado',
        'advertencia_adaptacion',
        'error_adaptacion',
        'dependencia_faltante',
        'omitido_precedencia',
    ];

    /** @var list<string> */
    private const array ALLOWED_ENTITY_TYPES = [
        'estudiante',
        'beneficio_socioeconomico',
        'asignatura',
        'periodo',
        'inscripcion',
        'calificacion',
        'acta_xml',
    ];

    private ?string $lastQuerySql = null;

    /** @var array<string, mixed> */
    private array $lastQueryParams = [];

    /**
     * Consulta 1: Kardex consolidado e Índice Académico (Art. 34) por cédula.
     *
     * @return array{estudiante: array<string, mixed>, registros: list<array<string, mixed>>, resumen: array<string, mixed>}|null
     */
    public function findKardexByCedula(
        string $cedula,
        ?string $periodoCodigo = null,
        string $sortBy = 'periodo_desc',
    ): ?array {
        $orderBy = $this->resolveMappedWhitelist($sortBy, self::KARDEX_SORT_WHITELIST, 'sortBy');
        $params = ['cedula' => $cedula];
        $joinSql = 'LEFT JOIN inscripciones i ON i.estudiante_id = e.id
            LEFT JOIN asignaturas a ON a.id = i.asignatura_id
            LEFT JOIN periodos_academicos p ON p.id = i.periodo_id';

        if ($periodoCodigo !== null && $periodoCodigo !== '') {
            $joinSql = 'LEFT JOIN (
                inscripciones i
                INNER JOIN asignaturas a ON a.id = i.asignatura_id
                INNER JOIN periodos_academicos p ON p.id = i.periodo_id AND p.codigo = :periodo_codigo
            ) ON i.estudiante_id = e.id';
            $params['periodo_codigo'] = $periodoCodigo;
        }

        $sql = sprintf(
            "SELECT
                e.cedula, e.nombres, e.apellidos, e.email_institucional, e.sede,
                e.proyecto_carrera, e.nivel_estudio, e.tipo_alumno, e.cohorte, e.estado_academico,
                e.beneficio_tipo_virtual,
                p.codigo AS periodo_codigo, p.nombre AS periodo_nombre, p.tipo_lapso,
                a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre, a.tipo_unidad, a.creditos,
                i.seccion, i.intento_numero, i.modalidad_cursado, i.estado_inscripcion,
                c.id AS calificacion_id, c.nota_definitiva, c.nota_porcentual, c.tipo_resultado,
                c.escala_origen, c.estado_aprobacion, c.porcentaje_asistencia, c.version_actual,
                c.detalle_evaluacion_json->'$.evaluaciones' AS evaluaciones_json,
                c.detalle_evaluacion_json->'$.competencias' AS competencias_json,
                c.detalle_evaluacion_json->'$.alertas_reglamentarias' AS alertas_json,
                ROUND(
                    SUM(CASE WHEN c.nota_definitiva IS NOT NULL AND a.creditos > 0 THEN c.nota_definitiva * a.creditos ELSE 0 END) OVER ()
                    / NULLIF(SUM(CASE WHEN c.nota_definitiva IS NOT NULL AND a.creditos > 0 THEN a.creditos ELSE 0 END) OVER (), 0),
                    2
                ) AS indice_academico_art34
            FROM estudiantes e
            %s
            LEFT JOIN calificaciones c ON c.inscripcion_id = i.id
            WHERE e.cedula = :cedula
            ORDER BY %s",
            $joinSql,
            $orderBy
        );

        $rows = $this->executeTrackedQuery($sql, $params);
        if ($rows === []) {
            return null;
        }

        $first = $rows[0];
        $estudiante = [
            'cedula' => $first['cedula'],
            'nombres' => $first['nombres'],
            'apellidos' => $first['apellidos'],
            'email_institucional' => $first['email_institucional'],
            'sede' => $first['sede'],
            'proyecto_carrera' => $first['proyecto_carrera'],
            'nivel_estudio' => $first['nivel_estudio'],
            'tipo_alumno' => $first['tipo_alumno'],
            'cohorte' => (int) $first['cohorte'],
            'estado_academico' => $first['estado_academico'],
            'beneficio_tipo' => $first['beneficio_tipo_virtual'],
        ];

        $registros = [];
        $creditosCursados = 0;
        $creditosAprobados = 0;
        $unidadesCursadas = 0;
        $unidadesAprobadas = 0;

        foreach ($rows as $row) {
            if ($row['asignatura_codigo'] === null) {
                continue;
            }
            $unidadesCursadas++;
            $creditos = (int) $row['creditos'];
            if ($row['nota_definitiva'] !== null && $creditos > 0) {
                $creditosCursados += $creditos;
                if ($row['estado_aprobacion'] === 'aprobado') {
                    $creditosAprobados += $creditos;
                    $unidadesAprobadas++;
                }
            } elseif ($row['tipo_resultado'] === 'A' && $row['estado_aprobacion'] === 'aprobado') {
                $creditosAprobados += $creditos;
                $unidadesAprobadas++;
            }

            $registros[] = [
                'periodo_codigo' => $row['periodo_codigo'],
                'periodo_nombre' => $row['periodo_nombre'],
                'tipo_lapso' => $row['tipo_lapso'],
                'asignatura_codigo' => $row['asignatura_codigo'],
                'asignatura_nombre' => $row['asignatura_nombre'],
                'tipo_unidad' => $row['tipo_unidad'],
                'creditos' => $creditos,
                'seccion' => $row['seccion'],
                'intento_numero' => (int) $row['intento_numero'],
                'modalidad_cursado' => $row['modalidad_cursado'],
                'estado_inscripcion' => $row['estado_inscripcion'],
                'calificacion_id' => $row['calificacion_id'] !== null ? (int) $row['calificacion_id'] : null,
                'nota_definitiva' => $row['nota_definitiva'] !== null ? (int) $row['nota_definitiva'] : null,
                'nota_porcentual' => $row['nota_porcentual'] !== null ? (float) $row['nota_porcentual'] : null,
                'tipo_resultado' => $row['tipo_resultado'],
                'escala_origen' => $row['escala_origen'],
                'estado_aprobacion' => $row['estado_aprobacion'],
                'porcentaje_asistencia' => $row['porcentaje_asistencia'] !== null ? (float) $row['porcentaje_asistencia'] : null,
                'version_actual' => $row['version_actual'] !== null ? (int) $row['version_actual'] : null,
                'evaluaciones' => is_string($row['evaluaciones_json']) ? (json_decode($row['evaluaciones_json'], true) ?? []) : [],
                'competencias' => is_string($row['competencias_json']) ? (json_decode($row['competencias_json'], true) ?? []) : [],
                'alertas_reglamentarias' => is_string($row['alertas_json']) ? (json_decode($row['alertas_json'], true) ?? []) : [],
            ];
        }

        $indice = $first['indice_academico_art34'] !== null ? (float) $first['indice_academico_art34'] : null;

        return [
            'estudiante' => $estudiante,
            'registros' => $registros,
            'resumen' => [
                'indice_academico_art34' => $indice,
                'reconocimiento_art79' => $indice !== null ? UnegScaleTable::projectedHonor($indice) : null,
                'total_creditos_cursados' => $creditosCursados,
                'total_creditos_aprobados' => $creditosAprobados,
                'total_asignaturas' => count($registros),
                'unidades_cursadas' => $unidadesCursadas,
                'unidades_aprobadas' => $unidadesAprobadas,
            ],
        ];
    }

    /**
     * Consulta 2: Estudiantes filtrados por columna VIRTUAL indexada beneficio_tipo_virtual.
     *
     * @return list<array<string, mixed>>
     */
    public function findEstudiantesByBeneficio(
        string $tipoBeneficio,
        ?string $sede = null,
        string $estadoAcademico = 'activo',
        int $limit = 50,
        int $offset = 0,
        string $sortBy = 'apellidos_asc',
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $orderBy = $this->resolveMappedWhitelist($sortBy, self::BENEFICIO_SORT_WHITELIST, 'sortBy');

        if (EstatusCace::tryFrom($estadoAcademico) === null) {
            throw new InvalidArgumentException(sprintf('Estatus CACE inválido: "%s".', $estadoAcademico));
        }

        $params = [
            'tipo_beneficio' => $tipoBeneficio,
            'estado_academico' => $estadoAcademico,
            'limit' => $limit,
            'offset' => $offset,
        ];
        $sedeClause = '';

        if ($sede !== null && $sede !== '') {
            if (SedeUneg::tryFrom($sede) === null) {
                throw new InvalidArgumentException(sprintf('Sede UNEG inválida: "%s".', $sede));
            }
            $sedeClause = ' AND e.sede = :sede';
            $params['sede'] = $sede;
        }

        $sql = sprintf(
            "SELECT
                e.cedula, e.nombres, e.apellidos, e.sede, e.proyecto_carrera, e.estado_academico,
                e.beneficio_tipo_virtual AS tipo_beneficio,
                e.perfil_json->>'$.beneficio_socioeconomico.lapso_vigencia' AS lapso_vigencia,
                CAST(JSON_EXTRACT(e.perfil_json, '$.beneficio_socioeconomico.porcentaje_cobertura') AS DECIMAL(5,2)) AS porcentaje_cobertura,
                CAST(JSON_EXTRACT(e.perfil_json, '$.beneficio_socioeconomico.horas_semanales') AS UNSIGNED) AS horas_semanales
            FROM estudiantes e
            WHERE e.beneficio_tipo_virtual = :tipo_beneficio
              AND e.estado_academico = :estado_academico%s
            ORDER BY %s
            LIMIT :limit OFFSET :offset",
            $sedeClause,
            $orderBy
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * Consulta 3: Calificaciones filtradas por competencia usando Índice Multivaluado MEMBER OF y modalidad VIRTUAL.
     *
     * @return list<array<string, mixed>>
     */
    public function findCalificacionesByCompetencia(
        string $periodoCodigo,
        string $competencia,
        ?string $modalidad = null,
        int $limit = 50,
        int $offset = 0,
        string $sortBy = 'nota_desc',
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $orderBy = $this->resolveMappedWhitelist($sortBy, self::COMPETENCIA_SORT_WHITELIST, 'sortBy');

        $params = [
            'periodo_codigo' => $periodoCodigo,
            'competencia' => $competencia,
            'limit' => $limit,
            'offset' => $offset,
        ];
        $modalidadClause = '';

        if ($modalidad !== null && $modalidad !== '') {
            $this->assertInWhitelist($modalidad, self::ALLOWED_MODALIDADES_EVAL, 'modalidad');
            $modalidadClause = ' AND c.modalidad_eval_virtual = :modalidad';
            $params['modalidad'] = $modalidad;
        }

        $sql = sprintf(
            "SELECT
                e.cedula, a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre,
                p.codigo AS periodo,
                c.nota_definitiva, c.nota_porcentual, c.tipo_resultado, c.estado_aprobacion,
                c.modalidad_eval_virtual AS modalidad,
                c.detalle_evaluacion_json->'$.competencias' AS competencias
            FROM calificaciones c
            INNER JOIN inscripciones i ON i.id = c.inscripcion_id
            INNER JOIN estudiantes e ON e.id = i.estudiante_id
            INNER JOIN asignaturas a ON a.id = i.asignatura_id
            INNER JOIN periodos_academicos p ON p.id = i.periodo_id
            WHERE p.codigo = :periodo_codigo
              AND :competencia MEMBER OF (CAST(c.detalle_evaluacion_json->'$.competencias' AS CHAR(40) ARRAY))%s
            ORDER BY %s
            LIMIT :limit OFFSET :offset",
            $modalidadClause,
            $orderBy
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * Consulta 4 (Pública): Búsqueda FULLTEXT sobre el catálogo de unidades curriculares.
     *
     * @return list<array<string, mixed>>
     */
    public function searchCatalogoUnidadesCurriculares(
        string $termino = '',
        ?string $tipoUnidad = null,
        bool $soloActivas = true,
        int $limit = 50,
        int $offset = 0,
        string $sortBy = 'relevancia_desc',
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $trimmed = trim($termino);

        if ($trimmed === '' && $sortBy === 'relevancia_desc') {
            $sortBy = 'codigo_asc';
        }
        $orderBy = $this->resolveMappedWhitelist($sortBy, self::CATALOGO_SORT_WHITELIST, 'sortBy');

        $params = [
            'limit' => $limit,
            'offset' => $offset,
        ];
        $whereParts = [];

        if ($soloActivas) {
            $whereParts[] = 'a.activa = 1';
        }

        if ($tipoUnidad !== null && $tipoUnidad !== '') {
            if (TipoUnidadCurricular::tryFrom($tipoUnidad) === null) {
                throw new InvalidArgumentException(sprintf('Tipo de unidad curricular inválido: "%s".', $tipoUnidad));
            }
            $whereParts[] = 'a.tipo_unidad = :tipo_unidad';
            $params['tipo_unidad'] = $tipoUnidad;
        }

        $relevanciaExpr = '1.0 AS relevancia';
        if ($trimmed !== '') {
            $relevanciaExpr = 'MATCH(a.nombre, a.descripcion) AGAINST (:termino_select IN NATURAL LANGUAGE MODE) AS relevancia';
            $whereParts[] = 'MATCH(a.nombre, a.descripcion) AGAINST (:termino_where IN NATURAL LANGUAGE MODE)';
            $params['termino_select'] = $trimmed;
            $params['termino_where'] = $trimmed;
        } elseif ($sortBy === 'relevancia_desc') {
            $orderBy = self::CATALOGO_SORT_WHITELIST['codigo_asc'];
        }

        $whereSql = $whereParts !== [] ? 'WHERE ' . implode(' AND ', $whereParts) : '';

        $sql = sprintf(
            'SELECT
                a.id, a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre,
                a.descripcion, a.tipo_unidad, a.creditos, a.area_conocimiento, a.departamento, a.activa,
                %s
             FROM asignaturas a
             %s
             ORDER BY %s
             LIMIT :limit OFFSET :offset',
            $relevanciaExpr,
            $whereSql,
            $orderBy
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * Consulta 5 (Pública): Estadística agregada con JSON_TABLE sin datos nominales.
     *
     * @return list<array<string, mixed>>
     */
    public function getRendimientoEvaluacionesAgregado(
        string $periodoCodigo,
        ?string $asignaturaCodigo = null,
        ?string $momento = null,
    ): array {
        $params = ['periodo_codigo' => $periodoCodigo];
        $extraWhere = '';

        if ($asignaturaCodigo !== null && $asignaturaCodigo !== '') {
            $extraWhere .= ' AND a.codigo = :asignatura_codigo';
            $params['asignatura_codigo'] = $asignaturaCodigo;
        }

        if ($momento !== null && $momento !== '') {
            $this->assertInWhitelist($momento, self::ALLOWED_MOMENTOS, 'momento');
            $extraWhere .= ' AND jt.momento = :momento';
            $params['momento'] = $momento;
        }

        $sql = sprintf(
            "SELECT
                a.codigo AS asignatura_codigo,
                a.nombre AS asignatura_nombre,
                jt.momento,
                jt.tipo_evaluacion,
                COUNT(*) AS total_registros,
                ROUND(AVG(jt.nota_porcentaje), 2) AS promedio_porcentual_componente,
                MIN(jt.nota_porcentaje) AS minimo_porcentual,
                MAX(jt.nota_porcentaje) AS maximo_porcentual
            FROM calificaciones c
            INNER JOIN inscripciones i ON i.id = c.inscripcion_id
            INNER JOIN asignaturas a ON a.id = i.asignatura_id
            INNER JOIN periodos_academicos p ON p.id = i.periodo_id,
            JSON_TABLE(
                c.detalle_evaluacion_json,
                '$.evaluaciones[*]' COLUMNS (
                    momento VARCHAR(20) PATH '$.momento',
                    tipo_evaluacion VARCHAR(40) PATH '$.tipo',
                    nota_porcentaje DECIMAL(5,2) PATH '$.nota_porcentaje'
                )
            ) AS jt
            WHERE p.codigo = :periodo_codigo%s
            GROUP BY a.codigo, a.nombre, jt.momento, jt.tipo_evaluacion
            ORDER BY a.codigo ASC, promedio_porcentual_componente DESC",
            $extraWhere
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * Public aggregated summary by competency without nominal student columns.
     *
     * @return list<array<string, mixed>>
     */
    public function getEstadisticasCompetenciasAgregado(?string $periodoCodigo = null): array
    {
        $params = [];
        $whereSql = '';
        if ($periodoCodigo !== null && $periodoCodigo !== '') {
            $whereSql = 'WHERE p.codigo = :periodo_codigo';
            $params['periodo_codigo'] = $periodoCodigo;
        }

        $sql = sprintf(
            "SELECT
                jt.competencia,
                COUNT(*) AS total_calificaciones,
                ROUND(AVG(c.nota_definitiva), 2) AS promedio_nota_uneg,
                SUM(CASE WHEN c.estado_aprobacion = 'aprobado' THEN 1 ELSE 0 END) AS total_aprobadas
            FROM calificaciones c
            INNER JOIN inscripciones i ON i.id = c.inscripcion_id
            INNER JOIN periodos_academicos p ON p.id = i.periodo_id,
            JSON_TABLE(
                c.detalle_evaluacion_json,
                '$.competencias[*]' COLUMNS (
                    competencia VARCHAR(40) PATH '$'
                )
            ) AS jt
            %s
            GROUP BY jt.competencia
            ORDER BY total_calificaciones DESC, jt.competencia ASC",
            $whereSql
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * Consulta 6: Reporte operativo de ingesta, advertencias de adaptación y errores.
     *
     * @return list<array<string, mixed>>
     */
    public function getReporteOperativoIngesta(
        ?string $desdeFecha = null,
        ?string $sistemaFuente = null,
        ?string $estado = null,
    ): array {
        $params = [];
        $clauses = ['1 = 1'];

        if ($desdeFecha !== null && $desdeFecha !== '') {
            $clauses[] = 'il.iniciado_en >= :desde_fecha';
            $params['desde_fecha'] = $desdeFecha;
        }

        if ($sistemaFuente !== null && $sistemaFuente !== '') {
            $clauses[] = 'sf.codigo = :sistema_fuente';
            $params['sistema_fuente'] = $sistemaFuente;
        }

        if ($estado !== null && $estado !== '') {
            $this->assertInWhitelist($estado, self::ALLOWED_EVENT_STATES, 'estado');
            $clauses[] = 'ie.estado = :estado';
            $params['estado'] = $estado;
        }

        $sql = sprintf(
            'SELECT
                sf.codigo AS sistema_fuente,
                ie.version_contrato,
                ie.estado,
                ie.motivo_error,
                COUNT(*) AS total_eventos,
                MAX(ie.creado_en) AS ultimo_evento
             FROM ingesta_eventos ie
             INNER JOIN ingesta_lotes il ON il.id = ie.lote_id
             INNER JOIN sistemas_fuente sf ON sf.id = il.sistema_fuente_id
             WHERE %s
             GROUP BY sf.codigo, ie.version_contrato, ie.estado, ie.motivo_error
             ORDER BY sf.codigo ASC, total_eventos DESC',
            implode(' AND ', $clauses)
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPeriodosAcademicos(bool $soloActivos = true): array
    {
        $where = $soloActivos ? 'WHERE activo = 1' : '';

        return $this->executeTrackedQuery(
            sprintf(
                'SELECT id, codigo, nombre, tipo_lapso, fecha_inicio, fecha_fin, activo
                 FROM periodos_academicos
                 %s
                 ORDER BY fecha_inicio DESC',
                $where
            )
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findCalificacionHistorial(int $calificacionId): array
    {
        return $this->executeTrackedQuery(
            'SELECT id, calificacion_id, version_numero, nota_anterior, tipo_resultado_anterior,
                    nota_nueva, tipo_resultado_nueva, detalle_anterior_json, motivo, evento_id, registrado_en
             FROM calificacion_historial
             WHERE calificacion_id = :calificacion_id
             ORDER BY version_numero DESC',
            ['calificacion_id' => $calificacionId]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listIngestaLotes(
        int $limit = 50,
        int $offset = 0,
        ?string $sistemaFuente = null,
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $params = ['limit' => $limit, 'offset' => $offset];
        $where = '';

        if ($sistemaFuente !== null && $sistemaFuente !== '') {
            $where = 'WHERE sf.codigo = :sistema_fuente';
            $params['sistema_fuente'] = $sistemaFuente;
        }

        $sql = sprintf(
            'SELECT il.id, il.uuid_lote, sf.codigo AS sistema_fuente, il.version_contrato,
                    il.estado_lote, il.total_recibidos, il.total_integrados,
                    il.total_advertencias, il.total_errores, il.snapshot_storage_key,
                    il.snapshot_sha256, il.iniciado_en, il.finalizado_en
             FROM ingesta_lotes il
             INNER JOIN sistemas_fuente sf ON sf.id = il.sistema_fuente_id
             %s
             ORDER BY il.iniciado_en DESC, il.id DESC
             LIMIT :limit OFFSET :offset',
            $where
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listIngestaEventos(
        int $limit = 50,
        int $offset = 0,
        ?int $loteId = null,
        ?string $estado = null,
        ?string $entidadTipo = null,
    ): array {
        [$limit, $offset] = $this->validatePagination($limit, $offset);
        $params = ['limit' => $limit, 'offset' => $offset];
        $clauses = ['1 = 1'];

        if ($loteId !== null) {
            $clauses[] = 'ie.lote_id = :lote_id';
            $params['lote_id'] = $loteId;
        }
        if ($estado !== null && $estado !== '') {
            $this->assertInWhitelist($estado, self::ALLOWED_EVENT_STATES, 'estado');
            $clauses[] = 'ie.estado = :estado';
            $params['estado'] = $estado;
        }
        if ($entidadTipo !== null && $entidadTipo !== '') {
            $this->assertInWhitelist($entidadTipo, self::ALLOWED_ENTITY_TYPES, 'entidad_tipo');
            $clauses[] = 'ie.entidad_tipo = :entidad_tipo';
            $params['entidad_tipo'] = $entidadTipo;
        }

        $sql = sprintf(
            'SELECT ie.id, ie.lote_id, ie.entidad_tipo, ie.clave_natural, ie.version_contrato,
                    ie.estado, ie.motivo_error, ie.checksum_payload_sha256,
                    ie.payload_raw_json, ie.errores_json, ie.creado_en
             FROM ingesta_eventos ie
             WHERE %s
             ORDER BY ie.creado_en DESC, ie.id DESC
             LIMIT :limit OFFSET :offset',
            implode(' AND ', $clauses)
        );

        return $this->executeTrackedQuery($sql, $params);
    }

    /**
     * Retrieves nominal grade records for an academic act export (JSON/XML/CSV).
     *
     * @return list<array<string, mixed>>
     */
    public function findActaNominal(string $asignaturaCodigo, string $periodoCodigo): array
    {
        return $this->executeTrackedQuery(
            'SELECT
                p.codigo AS periodo_codigo,
                a.codigo AS asignatura_codigo, a.nombre AS asignatura_nombre,
                a.tipo_unidad, a.creditos, a.departamento,
                e.cedula, e.nombres, e.apellidos, e.sede,
                c.nota_definitiva, c.nota_porcentual, c.tipo_resultado,
                c.escala_origen, c.estado_aprobacion, c.porcentaje_asistencia,
                c.detalle_evaluacion_json
             FROM calificaciones c
             INNER JOIN inscripciones i ON i.id = c.inscripcion_id
             INNER JOIN estudiantes e ON e.id = i.estudiante_id
             INNER JOIN asignaturas a ON a.id = i.asignatura_id
             INNER JOIN periodos_academicos p ON p.id = i.periodo_id
             WHERE a.codigo = :asignatura_codigo
               AND p.codigo = :periodo_codigo
             ORDER BY e.cedula ASC',
            [
                'asignatura_codigo' => $asignaturaCodigo,
                'periodo_codigo' => $periodoCodigo,
            ]
        );
    }

    /**
     * Executes EXPLAIN FORMAT=JSON on the exact SQL and parameters of the last query run.
     *
     * @return array<string, mixed>
     */
    public function explainLastQuery(): array
    {
        if ($this->lastQuerySql === null) {
            throw new InvalidArgumentException('No hay ninguna consulta ejecutada previamente para explicar.');
        }

        $stmt = $this->prepareAndExecute('EXPLAIN FORMAT=JSON ' . $this->lastQuerySql, $this->lastQueryParams);
        $rawExplain = $stmt->fetchColumn();

        if (!is_string($rawExplain) || $rawExplain === '') {
            return [];
        }

        return $this->decodeJsonObject($rawExplain);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function executeTrackedQuery(string $sql, array $params = []): array
    {
        $this->lastQuerySql = $sql;
        $this->lastQueryParams = $params;

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->prepareAndExecute($sql, $params)->fetchAll();

        return $rows;
    }
}
