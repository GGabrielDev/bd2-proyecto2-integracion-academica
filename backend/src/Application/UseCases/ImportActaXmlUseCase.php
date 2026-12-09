<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\Adapters\ExtLmsXmlAdapter;
use App\Application\Transformers\JsonXmlActaTransformer;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\XmlSecurityException;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\TipoResultado;
use App\Infrastructure\Persistence\Ingestion\PdoBatchEventStore;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use App\Infrastructure\Xml\HardenedXmlParser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Imports institutional UNEG XML actas (XSD-validated) or heterogeneous external XML reports
 * with strict anti-XXE enforcement, Draft 2020-12 validation, and transactional grade history.
 */
final class ImportActaXmlUseCase
{
    public function __construct(
        private readonly PdoIngestionRepository $ingestionRepo,
        private readonly HardenedXmlParser $xmlParser,
        private readonly ExtLmsXmlAdapter $extLmsXmlAdapter,
        private readonly JsonXmlActaTransformer $xmlTransformer,
        private readonly OpisJsonSchemaValidator $schemaValidator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(string $rawXml): array
    {
        $fuente = $this->ingestionRepo->findFuenteByCodigo('ext_lms');
        if ($fuente === null) {
            throw AdaptationException::invalidStructure('acta_xml', 'source_unavailable', 'Fuente ext_lms no configurada.');
        }

        $dom = $this->xmlParser->parse($rawXml);
        $rootName = $dom->documentElement?->localName ?? '';

        $uuidLote = CanonicalDtoHydrator::generateUuidV4();
        $loteId = $this->ingestionRepo->beginBatch($uuidLote, (int) $fuente['id'], 'acta_xml-1.0', 0);

        try {
            if ($rootName === 'externalAcademicReport') {
                $adapted = $this->extLmsXmlAdapter->adapt($rawXml);
                $dtosWithWarnings = [];
                foreach ((array) ($adapted->canonicalData['registros'] ?? []) as $reg) {
                    if (!is_array($reg)) {
                        continue;
                    }
                    $dtosWithWarnings[] = [
                        'dto' => CanonicalDtoHydrator::toCalificacionDto($reg),
                        'warnings' => $adapted->warnings,
                        'raw' => $reg,
                    ];
                }
            } elseif ($rootName === 'actaAcademica') {
                $dtosWithWarnings = $this->parseInstitutionalActa($rawXml);
            } else {
                throw AdaptationException::invalidStructure(
                    source: 'acta_xml',
                    reasonCode: 'unexpected_xml_root',
                    message: sprintf('Elemento raíz XML no soportado: <%s>.', $rootName),
                );
            }
        } catch (XmlSecurityException|AdaptationException $exception) {
            $this->logger->error('Error al importar acta XML', [
                'lote_uuid' => $uuidLote,
                'root' => $rootName,
                'message' => $exception->getMessage(),
            ]);
            $this->ingestionRepo->recordEvent(
                $loteId,
                'acta_xml',
                $rootName !== '' ? $rootName : 'xml',
                'acta_xml-1.0',
                'error_adaptacion',
                $exception->getReasonCode(),
                ['root' => $rootName, 'bytes' => strlen($rawXml)],
                ['message' => $exception->getMessage(), 'details' => $exception->getDetails()],
            );
            $this->ingestionRepo->finishBatch($loteId, 1, 0, 0, 1, 'fallido');
            throw $exception;
        } catch (Throwable $exception) {
            $this->logger->error('Error inesperado al importar acta XML.', [
                'lote_uuid' => $uuidLote,
                'root' => $rootName,
                'exception_class' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->ingestionRepo->recordEvent(
                $loteId,
                'acta_xml',
                $rootName !== '' ? $rootName : 'xml',
                'acta_xml-1.0',
                'error_adaptacion',
                'xml_import_failed',
                ['root' => $rootName, 'bytes' => strlen($rawXml)],
                PdoBatchEventStore::sanitizeUnexpectedErrorDetails(
                    $exception,
                    'xml_import_failed',
                    'Error interno al procesar o reconciliar el acta XML.',
                ),
            );
            $this->ingestionRepo->finishBatch($loteId, 1, 0, 0, 1, 'fallido');
            throw $exception;
        }

        $batchItems = [];
        foreach ($dtosWithWarnings as $entry) {
            /** @var CalificacionDto $dto */
            $dto = $entry['dto'];
            $batchItems[] = [
                'clave_natural' => sprintf('%s|%s|%s', $dto->cedula, $dto->asignaturaCodigo, $dto->periodoCodigo),
                'raw' => $entry['raw'],
                'dto' => $dto,
                'warnings' => $entry['warnings'],
            ];
        }

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'acta_xml-1.0',
            'acta_xml',
            $batchItems,
            function (array $entry) use ($loteId, $fuente): string {
                /** @var CalificacionDto $dto */
                $dto = $entry['dto'];
                /** @var list<string> $warnings */
                $warnings = $entry['warnings'];
                $raw = is_array($entry['raw'] ?? null) ? $entry['raw'] : [];

                $res = $this->ingestionRepo->upsertCalificacion(
                    $loteId,
                    (int) $fuente['id'],
                    'ext_lms',
                    $dto,
                    $raw,
                    $warnings,
                    'Importación de acta XML UNEG',
                    'acta_xml',
                );

                return $res['status'];
            },
        );

        if (($summary['estado_lote'] ?? '') === 'fallido') {
            throw AdaptationException::invalidStructure(
                source: 'acta_xml',
                reasonCode: 'batch_total_adaptation_failure',
                message: 'Ningún registro del acta XML pudo integrarse.',
                extraDetails: array_merge(['lote_uuid' => $uuidLote], $summary),
            );
        }

        return array_merge([
            'formato_origen' => $rootName,
            'lote_id' => $loteId,
            'lote_uuid' => $uuidLote,
        ], $summary);
    }

    /**
     * @return list<array{dto: CalificacionDto, warnings: list<string>, raw: array<string, mixed>}>
     */
    private function parseInstitutionalActa(string $rawXml): array
    {
        $acta = $this->xmlTransformer->fromXml($rawXml);
        $lapso = (string) ($acta['lapso'] ?? '');
        $asignaturaCodigo = (string) ($acta['asignatura']['codigo'] ?? '');
        $fuenteOrigen = (string) ($acta['fuente_origen'] ?? 'acta_xml-v1');
        if (preg_match('/^[a-z_]+-v[0-9]+$/', $fuenteOrigen) !== 1) {
            $fuenteOrigen = 'acta_xml-v1';
        }

        $entries = [];
        foreach ((array) ($acta['registros'] ?? []) as $reg) {
            if (!is_array($reg)) {
                continue;
            }

            $tipoResultado = TipoResultado::from((string) $reg['tipo_resultado']);
            $escalaOrigen = match ($tipoResultado) {
                TipoResultado::OB => EscalaOrigen::OBSERVACION,
                TipoResultado::A, TipoResultado::NA => EscalaOrigen::CUALITATIVA_TALLER,
                default => isset($reg['nota_porcentual']) ? EscalaOrigen::ESCALA_0_100 : EscalaOrigen::ESCALA_1_10,
            };

            $detalleRaw = is_array($reg['detalle'] ?? null) ? $reg['detalle'] : [];
            $evaluaciones = [];
            foreach ((array) ($detalleRaw['evaluaciones'] ?? []) as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                if (($ev['ponderacion'] ?? null) === null) {
                    unset($ev['ponderacion']);
                }
                $evaluaciones[] = $ev;
            }

            $detalle = [
                'schema_version' => '1.0',
                'fuente_version' => $fuenteOrigen,
                'escala_origen' => $escalaOrigen->value,
                'tipo_resultado' => $tipoResultado->value,
                'nota_original' => $reg['nota_porcentual'] ?? $reg['nota_definitiva'] ?? $tipoResultado->value,
                'modalidad_evaluacion' => (string) ($detalleRaw['modalidad_evaluacion'] ?? 'presencial'),
                'competencias' => array_values((array) ($detalleRaw['competencias'] ?? [])),
                'evaluaciones' => $evaluaciones,
            ];

            $alertas = (array) ($detalleRaw['alertas_reglamentarias'] ?? []);
            if ($alertas !== []) {
                $detalle['alertas_reglamentarias'] = array_values($alertas);
            }

            $this->schemaValidator->assertValid($detalle, OpisJsonSchemaValidator::SCHEMA_CALIFICACION_DETALLE, 'acta_xml');

            $dto = new CalificacionDto(
                cedula: (string) $reg['cedula'],
                asignaturaCodigo: $asignaturaCodigo,
                periodoCodigo: $lapso,
                notaDefinitiva: isset($reg['nota_definitiva']) ? (int) $reg['nota_definitiva'] : null,
                notaPorcentual: isset($reg['nota_porcentual']) ? (float) $reg['nota_porcentual'] : null,
                tipoResultado: $tipoResultado,
                escalaOrigen: $escalaOrigen,
                estadoAprobacion: EstadoAprobacion::from((string) $reg['estado_aprobacion']),
                porcentajeAsistencia: isset($reg['porcentaje_asistencia']) ? (float) $reg['porcentaje_asistencia'] : null,
                detalleEvaluacionJson: $detalle,
            );

            $entries[] = [
                'dto' => $dto,
                'warnings' => [],
                'raw' => $reg,
            ];
        }

        return $entries;
    }
}
