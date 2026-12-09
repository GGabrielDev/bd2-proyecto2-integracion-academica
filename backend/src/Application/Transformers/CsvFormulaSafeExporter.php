<?php

declare(strict_types=1);

namespace App\Application\Transformers;

use RuntimeException;

/**
 * Exports tabular UNEG data to UTF-8 CSV while neutralizing spreadsheet formula injection.
 */
final class CsvFormulaSafeExporter
{
    /** @var list<string> */
    private const array DANGEROUS_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public function sanitizeCell(string|int|float|bool|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        $cell = (string) $value;
        if ($cell === '') {
            return '';
        }

        $firstChar = $cell[0];
        if (in_array($firstChar, self::DANGEROUS_PREFIXES, true)) {
            return "'" . $cell;
        }

        $trimmedLeft = ltrim($cell, ' ');
        if ($trimmedLeft !== '' && in_array($trimmedLeft[0], self::DANGEROUS_PREFIXES, true)) {
            return "'" . $cell;
        }

        return $cell;
    }

    /**
     * @param list<string> $headers
     * @param list<list<string|int|float|bool|null>> $rows
     */
    public function export(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'wb+');
        if (!is_resource($stream)) {
            throw new RuntimeException('No se pudo abrir flujo temporal para CSV.');
        }

        try {
            fputcsv(
                $stream,
                array_map(fn (string $header): string => $this->sanitizeCell($header), $headers),
                ',',
                '"',
                ''
            );

            foreach ($rows as $row) {
                fputcsv(
                    $stream,
                    array_map(fn (string|int|float|bool|null $cell): string => $this->sanitizeCell($cell), $row),
                    ',',
                    '"',
                    ''
                );
            }

            rewind($stream);
            $csv = stream_get_contents($stream);

            return $csv === false ? '' : $csv;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, mixed> $actaData
     */
    public function exportActa(array $actaData): string
    {
        $headers = [
            'lapso',
            'sede',
            'asignatura_codigo',
            'asignatura_nombre',
            'cedula',
            'tipo_resultado',
            'nota_definitiva',
            'nota_porcentual',
            'porcentaje_asistencia',
            'estado_aprobacion',
            'modalidad',
        ];

        $lapso = (string) ($actaData['lapso'] ?? '');
        $sede = (string) ($actaData['sede'] ?? '');
        $asignatura = is_array($actaData['asignatura'] ?? null) ? $actaData['asignatura'] : [];
        $codigo = (string) ($asignatura['codigo'] ?? '');
        $nombre = (string) ($asignatura['nombre'] ?? '');

        $rows = [];
        foreach ((array) ($actaData['registros'] ?? []) as $registro) {
            if (!is_array($registro)) {
                continue;
            }
            $detalle = is_array($registro['detalle'] ?? null) ? $registro['detalle'] : [];

            $rows[] = [
                $lapso,
                $sede,
                $codigo,
                $nombre,
                (string) ($registro['cedula'] ?? ''),
                (string) ($registro['tipo_resultado'] ?? ''),
                isset($registro['nota_definitiva']) ? (string) ((int) $registro['nota_definitiva']) : '',
                isset($registro['nota_porcentual']) ? number_format((float) $registro['nota_porcentual'], 2, '.', '') : '',
                isset($registro['porcentaje_asistencia']) ? number_format((float) $registro['porcentaje_asistencia'], 2, '.', '') : '',
                (string) ($registro['estado_aprobacion'] ?? ''),
                (string) ($detalle['modalidad_evaluacion'] ?? ''),
            ];
        }

        return $this->export($headers, $rows);
    }

    /**
     * @return array<string, string>
     */
    public function responseHeaders(string $filename = 'acta-academica.csv'): array
    {
        $base = basename(str_replace(["\r", "\n"], '', $filename));
        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '', $base) ?? 'export.csv';
        if ($safeFilename === '' || $safeFilename === '.' || $safeFilename === '..') {
            $safeFilename = 'export.csv';
        }

        return [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $safeFilename),
        ];
    }
}
