<?php

declare(strict_types=1);

namespace Tests\Unit\Transformers;

use App\Application\Transformers\CsvFormulaSafeExporter;
use PHPUnit\Framework\TestCase;

final class CsvFormulaSafeExporterTest extends TestCase
{
    public function testExportActaProducesValidUtf8CsvWithHeadersAndSpecialOutcomes(): void
    {
        $exporter = new CsvFormulaSafeExporter();

        $acta = [
            'lapso' => '2026-I',
            'sede' => 'Puerto Ordaz',
            'asignatura' => [
                'codigo' => 'DHU-0001',
                'nombre' => 'Taller de Ecología y Medio Ambiente',
            ],
            'registros' => [
                [
                    'cedula' => 'V-28456789',
                    'tipo_resultado' => 'A',
                    'nota_definitiva' => null,
                    'nota_porcentual' => null,
                    'porcentaje_asistencia' => 90.0,
                    'estado_aprobacion' => 'aprobado',
                    'detalle' => ['modalidad_evaluacion' => 'presencial'],
                ],
                [
                    'cedula' => 'V-30111222',
                    'tipo_resultado' => 'OB',
                    'nota_definitiva' => null,
                    'nota_porcentual' => 42.0,
                    'porcentaje_asistencia' => 82.0,
                    'estado_aprobacion' => 'observacion_ob',
                    'detalle' => ['modalidad_evaluacion' => 'tutorial'],
                ],
            ],
        ];

        $csv = $exporter->exportActa($acta);
        $lines = preg_split("/\r\n|\n|\r/", trim($csv));
        self::assertIsArray($lines);
        self::assertCount(3, $lines);
        self::assertSame(
            ['lapso', 'sede', 'asignatura_codigo', 'asignatura_nombre', 'cedula', 'tipo_resultado', 'nota_definitiva', 'nota_porcentual', 'porcentaje_asistencia', 'estado_aprobacion', 'modalidad'],
            str_getcsv($lines[0], ',', '"', '')
        );
        self::assertSame(
            ['2026-I', 'Puerto Ordaz', 'DHU-0001', 'Taller de Ecología y Medio Ambiente', 'V-28456789', 'A', '', '', '90.00', 'aprobado', 'presencial'],
            str_getcsv($lines[1], ',', '"', '')
        );

        $headers = $exporter->responseHeaders('acta_2026.csv');
        self::assertSame('text/csv; charset=UTF-8', $headers['Content-Type']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('attachment; filename="acta_2026.csv"', $headers['Content-Disposition']);
    }

    public function testNeutralizesAllHostileFormulaInjectionPayloads(): void
    {
        $exporter = new CsvFormulaSafeExporter();
        $fixtureRaw = file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/hostile/csv-formula-injection.json');
        self::assertIsString($fixtureRaw);

        /** @var array{raw_values: list<string>, expected_neutralized_prefix: string} $fixture */
        $fixture = json_decode($fixtureRaw, true, 512, JSON_THROW_ON_ERROR);
        $prefix = $fixture['expected_neutralized_prefix'];

        $rows = [];
        foreach ($fixture['raw_values'] as $index => $payload) {
            $sanitized = $exporter->sanitizeCell($payload);
            self::assertStringStartsWith($prefix, $sanitized);
            self::assertSame($prefix . $payload, $sanitized);
            $rows[] = [(string) $index, $payload];
        }

        $csv = $exporter->export(['idx', 'observacion'], $rows);
        $stream = fopen('php://memory', 'wb+');
        self::assertIsResource($stream);
        fwrite($stream, $csv);
        rewind($stream);

        $parsedRows = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            $parsedRows[] = $row;
        }
        fclose($stream);

        self::assertCount(1 + count($fixture['raw_values']), $parsedRows);
        foreach ($fixture['raw_values'] as $index => $payload) {
            self::assertSame($prefix . $payload, $parsedRows[$index + 1][1]);
        }

        // Verify raw CSV output never starts an unquoted/unprefixed formula field
        self::assertStringContainsString("'=CMD('calc')", $csv);
        self::assertStringContainsString("'+SUM(A1:A2)", $csv);
        self::assertStringContainsString("'-2+3", $csv);
        self::assertStringContainsString("'@SUM", $csv);
    }

    public function testBoundaryValuesSafeStringsNumbersNullsAndLeadingWhitespaceBeforeFormula(): void
    {
        $exporter = new CsvFormulaSafeExporter();

        self::assertSame('', $exporter->sanitizeCell(null));
        self::assertSame('', $exporter->sanitizeCell(''));
        self::assertSame('Bases de Datos II', $exporter->sanitizeCell('Bases de Datos II'));
        self::assertSame('8', $exporter->sanitizeCell(8));
        self::assertSame('78.5', $exporter->sanitizeCell(78.5));
        self::assertSame("' =1+1", $exporter->sanitizeCell(' =1+1'));
        self::assertSame("'\t=1+1", $exporter->sanitizeCell("\t=1+1"));
        self::assertSame("'\r+1", $exporter->sanitizeCell("\r+1"));
    }

    public function testSanitizesFilenameInResponseHeadersAgainstHeaderInjection(): void
    {
        $exporter = new CsvFormulaSafeExporter();

        $headers = $exporter->responseHeaders("../evil\r\nX-Injected: true;\"name\".csv");
        self::assertStringNotContainsString("\r", $headers['Content-Disposition']);
        self::assertStringNotContainsString("\n", $headers['Content-Disposition']);
        self::assertStringNotContainsString('..', $headers['Content-Disposition']);
        self::assertSame('attachment; filename="evilX-Injectedtruename.csv"', $headers['Content-Disposition']);
    }
}
