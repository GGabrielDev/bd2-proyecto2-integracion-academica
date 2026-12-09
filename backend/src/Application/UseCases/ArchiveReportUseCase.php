<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\Transformers\CsvFormulaSafeExporter;
use App\Application\Transformers\KardexHtmlRenderer;
use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\DomainException;
use App\Infrastructure\Persistence\PdoAcademicQueryRepository;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Generates, validates, archives, and retrieves UNEG reports via decoupled ArchiveStorageInterface.
 */
final class ArchiveReportUseCase
{
    public function __construct(
        private readonly PdoAcademicQueryRepository $queryRepo,
        private readonly PdoAdminRepository $adminRepo,
        private readonly ExportActaUseCase $exportActaUseCase,
        private readonly KardexHtmlRenderer $kardexHtmlRenderer,
        private readonly CsvFormulaSafeExporter $csvExporter,
        private readonly OpisJsonSchemaValidator $schemaValidator,
        private readonly ArchiveStorageFactory $storageFactory,
        private readonly ?ArchiveStorageInterface $storageOverride = null,
    ) {
    }

    /**
     * @param array<string, mixed> $parametros
     * @return array<string, mixed>
     */
    public function archive(
        string $tipoReporte,
        string $formato,
        array $parametros = [],
        ?int $usuarioId = null,
    ): array {
        $tipo = strtolower(trim($tipoReporte));
        $fmt = strtolower(trim($formato));

        if (!in_array($tipo, ['kardex', 'rendimiento_asignatura', 'auditoria_ingesta', 'acta_xml'], true)) {
            throw AdaptationException::invalidStructure('reportes', 'invalid_report_type', sprintf('Tipo de reporte no soportado: "%s".', $tipo));
        }
        if (!in_array($fmt, ['json', 'xml', 'csv', 'html'], true)) {
            throw AdaptationException::invalidStructure('reportes', 'invalid_report_format', sprintf('Formato de reporte no soportado: "%s".', $fmt));
        }

        [$content, $expectedMime] = $this->renderReportContent($tipo, $fmt, $parametros);
        [$storage, $almacenamientoId] = $this->resolveDefaultStorage();

        $uuid = CanonicalDtoHydrator::generateUuidV4();
        $storageKey = sprintf('reportes/%s/%s.%s', $tipo, $uuid, $fmt);
        $stored = $storage->put($storageKey, $content, $expectedMime);

        $reportId = $this->adminRepo->recordReporteArchivado(
            uuidReporte: $uuid,
            tipoReporte: $tipo,
            formato: $fmt,
            almacenamientoId: $almacenamientoId,
            storageKey: $stored->storageKey,
            mimeType: $stored->mimeType,
            tamanoBytes: $stored->sizeBytes,
            checksumSha256: $stored->checksumSha256,
            parametros: $parametros,
            generadoPor: $usuarioId,
        );

        $this->adminRepo->recordAuditoria(
            accion: 'reporte_archivado',
            entidad: 'reportes_archivados',
            referenciaId: $uuid,
            detalle: ['tipo' => $tipo, 'formato' => $fmt, 'storage_key' => $stored->storageKey],
            usuarioId: $usuarioId,
        );

        return [
            'id' => $reportId,
            'uuid_reporte' => $uuid,
            'tipo_reporte' => $tipo,
            'formato' => $fmt,
            'almacenamiento_id' => $almacenamientoId,
            'storage_key' => $stored->storageKey,
            'mime_type' => $stored->mimeType,
            'tamano_bytes' => $stored->sizeBytes,
            'checksum_sha256' => $stored->checksumSha256,
        ];
    }

    /**
     * @return array{report: array<string, mixed>, content: string}
     */
    public function download(string $uuidReporte): array
    {
        $report = $this->adminRepo->findReporteByUuid($uuidReporte);
        if ($report === null) {
            throw new class(sprintf('Reporte archivado "%s" no encontrado.', $uuidReporte)) extends DomainException {
                public function __construct(string $message)
                {
                    parent::__construct($message, 'report_not_found');
                }

                public function getHttpStatusHint(): int
                {
                    return 404;
                }
            };
        }

        $storage = $this->storageOverride;
        if ($storage === null) {
            $profile = $this->adminRepo->findAlmacenamientoByCodigo((string) $report['almacenamiento_codigo']);
            $storage = $profile !== null
                ? $this->storageFactory->createFromProfile($profile)
                : $this->storageFactory->createDefault();
        }

        $content = $storage->get((string) $report['storage_key']);
        $actualSha = hash('sha256', $content);
        if (!hash_equals((string) $report['checksum_sha256'], $actualSha)) {
            throw new class('El archivo recuperado no coincide con el checksum SHA-256 registrado.') extends DomainException {
                public function __construct(string $message)
                {
                    parent::__construct($message, 'checksum_mismatch');
                }

                public function getHttpStatusHint(): int
                {
                    return 500;
                }
            };
        }

        return [
            'report' => $report,
            'content' => $content,
        ];
    }

    /**
     * Builds canonical reporte-kardex payload matching schemas/canonical/reporte-kardex.schema.json.
     *
     * @return array<string, mixed>|null
     */
    public function buildCanonicalKardex(string $cedula, ?string $periodoCodigo = null): ?array
    {
        $raw = $this->queryRepo->findKardexByCedula($cedula, $periodoCodigo);
        if ($raw === null) {
            return null;
        }

        $est = $raw['estudiante'];
        $res = $raw['resumen'];
        $historial = [];

        foreach ($raw['registros'] as $item) {
            $competencias = array_values(array_filter(
                (array) ($item['competencias'] ?? []),
                static fn (mixed $c): bool => is_string($c) && $c !== ''
            ));
            if ($competencias === []) {
                $competencias = ['general'];
            }

            $entry = [
                'lapso' => (string) $item['periodo_codigo'],
                'tipo_lapso' => (string) $item['tipo_lapso'],
                'asignatura_codigo' => (string) $item['asignatura_codigo'],
                'asignatura_nombre' => (string) $item['asignatura_nombre'],
                'tipo_unidad' => (string) $item['tipo_unidad'],
                'creditos' => (int) $item['creditos'],
                'seccion' => (string) $item['seccion'],
                'intento_numero' => (int) $item['intento_numero'],
                'nota_definitiva' => $item['nota_definitiva'],
                'nota_porcentual' => $item['nota_porcentual'],
                'tipo_resultado' => (string) ($item['tipo_resultado'] ?? 'OB'),
                'estado_aprobacion' => (string) ($item['estado_aprobacion'] ?? 'en_curso'),
                'porcentaje_asistencia' => $item['porcentaje_asistencia'],
                'version_calificacion' => (int) ($item['version_actual'] ?? 1),
                'competencias' => $competencias,
            ];

            $alertas = (array) ($item['alertas_reglamentarias'] ?? []);
            if ($alertas !== []) {
                $entry['alertas_reglamentarias'] = array_values($alertas);
            }

            $historial[] = $entry;
        }

        return [
            'schema_version' => '1.0',
            'generado_en' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            'estudiante' => [
                'cedula' => (string) $est['cedula'],
                'nombre_completo' => trim((string) $est['nombres'] . ' ' . (string) $est['apellidos']),
                'sede' => (string) $est['sede'],
                'proyecto_carrera' => (string) $est['proyecto_carrera'],
                'nivel_estudio' => (string) $est['nivel_estudio'],
                'tipo_alumno' => (string) $est['tipo_alumno'],
                'cohorte' => (int) $est['cohorte'],
                'estado_academico' => (string) $est['estado_academico'],
                'beneficio_socioeconomico_tipo' => $est['beneficio_tipo'],
            ],
            'resumen' => [
                'unidades_cursadas' => (int) ($res['unidades_cursadas'] ?? count($historial)),
                'unidades_aprobadas' => (int) ($res['unidades_aprobadas'] ?? 0),
                'creditos_cursados' => (int) ($res['total_creditos_cursados'] ?? 0),
                'creditos_aprobados' => (int) ($res['total_creditos_aprobados'] ?? 0),
                'indice_academico_art34' => $res['indice_academico_art34'],
                'mencion_proyectada' => $res['reconocimiento_art79'],
            ],
            'historial_academico' => $historial,
        ];
    }

    /**
     * @param array<string, mixed> $parametros
     * @return array{0: string, 1: string}
     */
    private function renderReportContent(string $tipo, string $formato, array $parametros): array
    {
        if ($tipo === 'kardex') {
            $cedula = trim((string) ($parametros['cedula'] ?? ''));
            if ($cedula === '') {
                throw AdaptationException::missingRequiredFields('reportes', ['parametros.cedula']);
            }
            $canonical = $this->buildCanonicalKardex($cedula, isset($parametros['periodo_codigo']) ? (string) $parametros['periodo_codigo'] : null);
            if ($canonical === null) {
                throw new class(sprintf('Estudiante con cédula "%s" no encontrado.', $cedula)) extends DomainException {
                    public function __construct(string $message)
                    {
                        parent::__construct($message, 'student_not_found');
                    }

                    public function getHttpStatusHint(): int
                    {
                        return 404;
                    }
                };
            }
            $this->schemaValidator->assertValid($canonical, OpisJsonSchemaValidator::SCHEMA_REPORTE_KARDEX, 'reportes');

            if ($formato === 'html') {
                return [$this->kardexHtmlRenderer->render($canonical), 'text/html; charset=UTF-8'];
            }

            return [json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json'];
        }

        if ($tipo === 'acta_xml') {
            $asignatura = trim((string) ($parametros['asignatura'] ?? ''));
            $lapso = trim((string) ($parametros['lapso'] ?? ''));
            if ($asignatura === '' || $lapso === '') {
                throw AdaptationException::missingRequiredFields('reportes', ['parametros.asignatura', 'parametros.lapso']);
            }
            $exported = $this->exportActaUseCase->execute($asignatura, $lapso, $formato === 'html' ? 'json' : $formato);

            return [$exported['content'], $exported['content_type']];
        }

        if ($tipo === 'rendimiento_asignatura') {
            $periodo = trim((string) ($parametros['periodo_codigo'] ?? '2026-I'));
            $rows = $this->queryRepo->getRendimientoEvaluacionesAgregado($periodo);
            if ($formato === 'csv') {
                $csv = $this->csvExporter->export(
                    ['asignatura_codigo', 'asignatura_nombre', 'momento', 'tipo_evaluacion', 'total_registros', 'promedio_porcentual_componente'],
                    array_map(static fn (array $r): array => [
                        $r['asignatura_codigo'],
                        $r['asignatura_nombre'],
                        $r['momento'],
                        $r['tipo_evaluacion'],
                        $r['total_registros'],
                        $r['promedio_porcentual_componente'],
                    ], $rows)
                );

                return [$csv, 'text/csv; charset=UTF-8'];
            }

            return [json_encode(['periodo_codigo' => $periodo, 'items' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json'];
        }

        $rows = $this->queryRepo->getReporteOperativoIngesta();
        if ($formato === 'csv') {
            $csv = $this->csvExporter->export(
                ['sistema_fuente', 'version_contrato', 'estado', 'motivo_error', 'total_eventos', 'ultimo_evento'],
                array_map(static fn (array $r): array => [
                    $r['sistema_fuente'],
                    $r['version_contrato'],
                    $r['estado'],
                    $r['motivo_error'],
                    $r['total_eventos'],
                    $r['ultimo_evento'],
                ], $rows)
            );

            return [$csv, 'text/csv; charset=UTF-8'];
        }

        return [json_encode(['items' => $rows], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json'];
    }

    /**
     * @return array{0: ArchiveStorageInterface, 1: int}
     */
    private function resolveDefaultStorage(): array
    {
        $profile = $this->adminRepo->findDefaultAlmacenamiento();
        if ($profile === null) {
            throw AdaptationException::invalidStructure('almacenamientos', 'default_storage_missing', 'No existe un perfil de almacenamiento predeterminado activo.');
        }

        $storage = $this->storageOverride ?? $this->storageFactory->createFromProfile($profile);

        return [$storage, (int) $profile['id']];
    }
}
