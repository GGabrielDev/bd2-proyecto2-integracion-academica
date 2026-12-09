<?php

declare(strict_types=1);

namespace Tests\Unit\Transformers;

use App\Application\Transformers\JsonXmlActaTransformer;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\XmlSecurityException;
use App\Infrastructure\Xml\HardenedXmlParser;
use PHPUnit\Framework\TestCase;

final class JsonXmlActaTransformerTest extends TestCase
{
    private function readFixture(string $relativePath): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/tests/Fixtures/' . $relativePath);
        self::assertIsString($contents, 'Missing fixture: ' . $relativePath);

        return $contents;
    }

    public function testRoundTripNumericActaXmlToJsonAndBackToXmlPreservesAllData(): void
    {
        $transformer = new JsonXmlActaTransformer();
        $xmlInput = $this->readFixture('valid/acta-academica-uneg.xml');

        $array1 = $transformer->fromXml($xmlInput);
        self::assertSame('2026-I', $array1['lapso']);
        self::assertSame('Puerto Ordaz', $array1['sede']);
        self::assertSame('ext_lms-v2', $array1['fuente_origen']);
        self::assertSame('1.0', $array1['schema_version']);
        self::assertSame('INF-4214', $array1['asignatura']['codigo']);
        self::assertSame('regular', $array1['asignatura']['tipo_unidad']);
        self::assertSame(4, $array1['asignatura']['creditos']);
        self::assertCount(1, $array1['registros']);

        $reg = $array1['registros'][0];
        self::assertSame('V-28456789', $reg['cedula']);
        self::assertSame('numerica', $reg['tipo_resultado']);
        self::assertSame(8, $reg['nota_definitiva']);
        self::assertEqualsWithDelta(78.50, $reg['nota_porcentual'], 0.001);
        self::assertEqualsWithDelta(92.50, $reg['porcentaje_asistencia'], 0.001);
        self::assertSame('aprobado', $reg['estado_aprobacion']);
        self::assertSame('presencial', $reg['detalle']['modalidad_evaluacion']);
        self::assertSame(['modelado-json', 'sql-avanzado'], $reg['detalle']['competencias']);
        self::assertCount(2, $reg['detalle']['evaluaciones']);
        self::assertSame(0.15, $reg['detalle']['evaluaciones'][0]['ponderacion']);

        $xmlRoundTrip = $transformer->toXml($array1);
        (new HardenedXmlParser())->validateActaUneg($xmlRoundTrip);

        $array2 = $transformer->fromXml($xmlRoundTrip);
        self::assertSame($array1, $array2);
    }

    public function testRoundTripSpecialOutcomesObNpAWithoutOptionalGrades(): void
    {
        $transformer = new JsonXmlActaTransformer();
        $xmlInput = $this->readFixture('valid/acta-academica-uneg-especiales.xml');

        $array1 = $transformer->fromXml($xmlInput);
        self::assertSame('DHU-0001', $array1['asignatura']['codigo']);
        self::assertSame('taller_desarrollo_humano', $array1['asignatura']['tipo_unidad']);
        self::assertSame(0, $array1['asignatura']['creditos']);
        self::assertCount(3, $array1['registros']);

        // Registro 0: A
        self::assertSame('A', $array1['registros'][0]['tipo_resultado']);
        self::assertNull($array1['registros'][0]['nota_definitiva']);
        self::assertNull($array1['registros'][0]['nota_porcentual']);

        // Registro 1: OB
        self::assertSame('OB', $array1['registros'][1]['tipo_resultado']);
        self::assertNull($array1['registros'][1]['nota_definitiva']);
        self::assertEqualsWithDelta(42.0, $array1['registros'][1]['nota_porcentual'], 0.001);

        // Registro 2: NP with regulatory alert
        self::assertSame('NP', $array1['registros'][2]['tipo_resultado']);
        self::assertSame(
            ['Asistencia inferior al mínimo reglamentario de 75% en pregrado.'],
            $array1['registros'][2]['detalle']['alertas_reglamentarias']
        );

        $xmlRoundTrip = $transformer->toXml($array1);
        $array2 = $transformer->fromXml($xmlRoundTrip);
        self::assertSame($array1, $array2);
    }

    public function testJsonStringRoundTripWithUnicodeAndXmlSpecialCharsEscapedViaDomTextNode(): void
    {
        $transformer = new JsonXmlActaTransformer();

        $acta = [
            'lapso' => '2026-I',
            'sede' => 'Puerto Ordaz',
            'fuente_origen' => 'acta_xml',
            'schema_version' => '1.0',
            'asignatura' => [
                'codigo' => 'INF-4300',
                'tipo_unidad' => 'regular',
                'nombre' => 'Programación & Diseño <Seguro> "UNEG"',
                'creditos' => 3,
                'departamento' => 'Ciencia y Tecnología',
            ],
            'registros' => [
                [
                    'cedula' => 'V-29111333',
                    'tipo_resultado' => 'numerica',
                    'nota_definitiva' => 9,
                    'nota_porcentual' => 88.5,
                    'porcentaje_asistencia' => 95.0,
                    'estado_aprobacion' => 'aprobado',
                    'detalle' => [
                        'modalidad_evaluacion' => 'presencial',
                        'competencias' => ['seguridad-web'],
                        'evaluaciones' => [
                            [
                                'momento' => 'procesos',
                                'instrumento' => 'hetero_evaluacion',
                                'tipo' => 'parcial',
                                'ponderacion' => 0.25,
                                'titulo' => 'Taller <script> & "XML"',
                                'nota_porcentaje' => 88.5,
                            ],
                        ],
                        'alertas_reglamentarias' => [],
                    ],
                ],
            ],
        ];

        $jsonInput = json_encode($acta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $xml = $transformer->jsonToXml($jsonInput);
        self::assertStringNotContainsString('<script>', $xml);
        self::assertStringContainsString('&lt;script&gt;', $xml);

        $jsonOutput = $transformer->xmlToJson($xml);
        $decoded = json_decode($jsonOutput, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($acta, $decoded);
    }

    public function testToXmlRejectsMissingRequiredActaFieldsWithAdaptationException(): void
    {
        $transformer = new JsonXmlActaTransformer();

        $this->expectException(AdaptationException::class);
        $transformer->toXml([
            'lapso' => '2026-I',
            // missing sede, asignatura, registros
        ]);
    }

    public function testFromXmlRejectsXxeAndInvalidXsdPayloads(): void
    {
        $transformer = new JsonXmlActaTransformer();

        try {
            $transformer->fromXml($this->readFixture('hostile/xxe-doctype-entity.xml'));
            self::fail('Expected XmlSecurityException for XXE payload.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(400, $exception->getHttpStatusHint());
        }

        try {
            $transformer->fromXml($this->readFixture('invalid/acta-xml-nota-14.xml'));
            self::fail('Expected XmlSecurityException for invalid XSD payload.');
        } catch (XmlSecurityException $exception) {
            self::assertSame(422, $exception->getHttpStatusHint());
        }
    }

    public function testOptionalPonderacionAndAsistenciaOmittedCleanlyOnRoundTrip(): void
    {
        $transformer = new JsonXmlActaTransformer();

        $acta = [
            'lapso' => 'CIVA-2026',
            'sede' => 'Guasipati',
            'fuente_origen' => 'acta_xml',
            'schema_version' => '1.0',
            'asignatura' => [
                'codigo' => 'MAT-1101',
                'tipo_unidad' => 'regular',
                'nombre' => 'Matemática I',
                'creditos' => 4,
                'departamento' => 'Ciencias Básicas',
            ],
            'registros' => [
                [
                    'cedula' => 'V-25123456',
                    'tipo_resultado' => 'NA',
                    'nota_definitiva' => null,
                    'nota_porcentual' => null,
                    'porcentaje_asistencia' => null,
                    'estado_aprobacion' => 'reprobado',
                    'detalle' => [
                        'modalidad_evaluacion' => 'extraordinaria',
                        'competencias' => ['calculo-basico'],
                        'evaluaciones' => [
                            [
                                'momento' => 'integrador',
                                'instrumento' => 'hetero_evaluacion',
                                'tipo' => 'extraordinaria',
                                'ponderacion' => null,
                                'titulo' => 'Evaluación Extraordinaria',
                                'nota_porcentaje' => 30.0,
                            ],
                        ],
                        'alertas_reglamentarias' => [],
                    ],
                ],
            ],
        ];

        $xml = $transformer->toXml($acta);
        self::assertStringNotContainsString('<notaDefinitiva>', $xml);
        self::assertStringNotContainsString('<notaPorcentual>', $xml);
        self::assertStringNotContainsString('<porcentajeAsistencia>', $xml);
        self::assertStringNotContainsString('ponderacion=', $xml);
        self::assertStringNotContainsString('<alertasReglamentarias>', $xml);

        self::assertSame($acta, $transformer->fromXml($xml));
    }
}
