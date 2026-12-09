<?php

declare(strict_types=1);

namespace App\Application\UseCases;

use App\Application\Transformers\CsvFormulaSafeExporter;
use App\Application\Transformers\JsonXmlActaTransformer;
use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Persistence\PdoAcademicQueryRepository;

/**
 * Exports nominal UNEG course actas in JSON, XSD-validated XML, or formula-safe UTF-8 CSV.
 */
final class ExportActaUseCase
{
    public function __construct(
        private readonly PdoAcademicQueryRepository $queryRepo,
        private readonly JsonXmlActaTransformer $xmlTransformer,
        private readonly CsvFormulaSafeExporter $csvExporter,
    ) {
    }

    /**
     * @return array{content: string, content_type: string, headers: array<string, string>, acta: array<string, mixed>}
     */
    public function execute(string $asignaturaCodigo, string $periodoCodigo, string $format = 'json'): array
    {
        $normalizedFormat = strtolower(trim($format));
        if (!in_array($normalizedFormat, ['json', 'xml', 'csv'], true)) {
            throw AdaptationException::invalidStructure(
                source: 'export_acta',
                reasonCode: 'invalid_export_format',
                message: sprintf('Formato de exportación no soportado "%s" (permitidos: json, xml, csv).', $format),
            );
        }

        $rows = $this->queryRepo->findActaNominal($asignaturaCodigo, $periodoCodigo);
        if ($rows === []) {
            throw new class(sprintf('No existen calificaciones registradas para %s en el lapso %s.', $asignaturaCodigo, $periodoCodigo)) extends \App\Domain\Exception\DomainException {
                public function __construct(string $message)
                {
                    parent::__construct($message, 'acta_not_found');
                }

                public function getHttpStatusHint(): int
                {
                    return 404;
                }
            };
        }

        $first = $rows[0];
        $registros = [];
        foreach ($rows as $row) {
            $detalle = is_string($row['detalle_evaluacion_json'])
                ? (json_decode($row['detalle_evaluacion_json'], true) ?? [])
                : (is_array($row['detalle_evaluacion_json']) ? $row['detalle_evaluacion_json'] : []);

            $registros[] = [
                'cedula' => (string) $row['cedula'],
                'tipo_resultado' => (string) $row['tipo_resultado'],
                'nota_definitiva' => $row['nota_definitiva'] !== null ? (int) $row['nota_definitiva'] : null,
                'nota_porcentual' => $row['nota_porcentual'] !== null ? (float) $row['nota_porcentual'] : null,
                'porcentaje_asistencia' => $row['porcentaje_asistencia'] !== null ? (float) $row['porcentaje_asistencia'] : null,
                'estado_aprobacion' => (string) $row['estado_aprobacion'],
                'detalle' => $detalle,
            ];
        }

        $acta = [
            'schema_version' => '1.0',
            'fuente_origen' => 'hub-uneg-v1',
            'lapso' => (string) $first['periodo_codigo'],
            'sede' => (string) $first['sede'],
            'asignatura' => [
                'codigo' => (string) $first['asignatura_codigo'],
                'nombre' => (string) $first['asignatura_nombre'],
                'tipo_unidad' => (string) $first['tipo_unidad'],
                'creditos' => (int) $first['creditos'],
                'departamento' => (string) $first['departamento'],
            ],
            'registros' => $registros,
        ];

        return match ($normalizedFormat) {
            'xml' => [
                'content' => $this->xmlTransformer->toXml($acta, true),
                'content_type' => 'application/xml; charset=UTF-8',
                'headers' => [
                    'Content-Type' => 'application/xml; charset=UTF-8',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Disposition' => sprintf('attachment; filename="acta-%s-%s.xml"', $asignaturaCodigo, $periodoCodigo),
                ],
                'acta' => $acta,
            ],
            'csv' => [
                'content' => $this->csvExporter->exportActa($acta),
                'content_type' => 'text/csv; charset=UTF-8',
                'headers' => $this->csvExporter->responseHeaders(sprintf('acta-%s-%s.csv', $asignaturaCodigo, $periodoCodigo)),
                'acta' => $acta,
            ],
            default => [
                'content' => json_encode($acta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'content_type' => 'application/json',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'X-Content-Type-Options' => 'nosniff',
                ],
                'acta' => $acta,
            ],
        };
    }
}
