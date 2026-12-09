<?php

declare(strict_types=1);

namespace Tests\Unit\Schemas;

use App\Domain\Exception\AdaptationException;
use App\Infrastructure\Validation\OpisJsonSchemaValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CanonicalSchemaValidatorTest extends TestCase
{
    private OpisJsonSchemaValidator $validator;
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->fixturesDir = dirname(__DIR__, 2) . '/Fixtures';
        $this->validator = new OpisJsonSchemaValidator(dirname(__DIR__, 3) . '/schemas');
    }

    // --- VALID CASES (8) ---

    public function testValidCanonicalEstudiantePerfilFixturePasses(): void
    {
        $result = $this->validator->validateEstudiantePerfil($this->loadJsonFixture('valid/canonical-estudiante-perfil.json'));

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
        self::assertSame([], $result['errors']);
    }

    public function testValidCanonicalEstudianteSinBeneficioFixturePasses(): void
    {
        $result = $this->validator->validateEstudiantePerfil(
            $this->loadJsonFixture('boundary/canonical-estudiante-sin-beneficio.json')
        );

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    public function testValidCanonicalCalificacionDetalleFixturePasses(): void
    {
        $result = $this->validator->validateCalificacionDetalle(
            $this->loadJsonFixture('valid/canonical-calificacion-detalle.json')
        );

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    public function testValidBoundaryAlertasReglamentariasDetallePasses(): void
    {
        $fixture = $this->loadJsonFixtureAsArray('boundary/alerta-reglamentaria-ponderacion-asistencia.json');
        $result = $this->validator->validateCalificacionDetalle($fixture['expected_canonical_detalle']);

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    #[DataProvider('specialGradeCanonicalProvider')]
    public function testValidSpecialGradeCanonicalFixturesPass(string $key): void
    {
        $fixture = $this->loadJsonFixtureAsArray('boundary/especiales-ob-np-taller.json');
        $result = $this->validator->validateCalificacionDetalle($fixture[$key]);

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function specialGradeCanonicalProvider(): array
    {
        return [
            'OB' => ['ob_canonical'],
            'NP' => ['np_canonical'],
            'Taller Aprobado A' => ['taller_aprobado_canonical'],
            'Taller No Aprobado NA' => ['taller_no_aprobado_canonical'],
        ];
    }

    public function testValidRectificacionObPostCanonicalPasses(): void
    {
        $fixture = $this->loadJsonFixtureAsArray('evolution/rectificacion-ob-a-definitiva.json');
        $result = $this->validator->validateCalificacionDetalle($fixture['canonical_post_rectificacion']);

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    public function testValidCanonicalReporteKardexFixturePasses(): void
    {
        $result = $this->validator->validateReporteKardex(
            $this->loadJsonFixture('valid/canonical-reporte-kardex.json')
        );

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    public function testValidUnicodePerfilAndEmptyExtPhpArrayNormalizeCorrectly(): void
    {
        $fixture = $this->loadJsonFixtureAsArray('boundary/unicode-diacriticos.json');
        $result = $this->validator->validateEstudiantePerfil($fixture['canonical_perfil']);

        self::assertTrue($result['valid'], json_encode($result['errors'], JSON_PRETTY_PRINT) ?: '');
    }

    // --- INVALID CASES (10) ---

    public function testInvalidEmptyCompetenciasInCalificacionDetalleFails(): void
    {
        $result = $this->validator->validateCalificacionDetalle(
            $this->loadJsonFixture('invalid/canonical-calificacion-empty-competencias.json')
        );

        self::assertFalse($result['valid']);
        self::assertNotEmpty($result['errors']);
    }

    public function testInvalidIllegalRootPropertyInCalificacionDetalleFails(): void
    {
        $result = $this->validator->validateCalificacionDetalle(
            $this->loadJsonFixture('invalid/canonical-calificacion-illegal-root-prop.json')
        );

        self::assertFalse($result['valid']);
        self::assertNotEmpty($result['errors']);
    }

    public function testInvalidBeneficioEnumInEstudiantePerfilFails(): void
    {
        $result = $this->validator->validateEstudiantePerfil(
            $this->loadJsonFixture('invalid/canonical-estudiante-perfil-invalid-beneficio.json')
        );

        self::assertFalse($result['valid']);
        self::assertNotEmpty($result['errors']);
    }

    public function testInvalidNota11InReporteKardexFails(): void
    {
        $result = $this->validator->validateReporteKardex(
            $this->loadJsonFixture('invalid/canonical-reporte-kardex-invalid-nota.json')
        );

        self::assertFalse($result['valid']);
        self::assertNotEmpty($result['errors']);
    }

    public function testAssertValidThrowsAdaptationExceptionWhenRequiredEvaluacionesMissing(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-calificacion-detalle.json');
        unset($payload['evaluaciones']);

        try {
            $this->validator->assertValid($payload, OpisJsonSchemaValidator::SCHEMA_CALIFICACION_DETALLE, 'ext_lms-v2');
            self::fail('Se esperaba AdaptationException cuando falta evaluaciones.');
        } catch (AdaptationException $e) {
            self::assertSame(422, $e->getHttpStatusHint());
            self::assertSame('canonical_schema_violation', $e->getReasonCode());
            self::assertArrayHasKey('validation_errors', $e->getDetails());
        }
    }

    public function testInvalidCalificacionNotaPorcentajeOutOfRangeFails(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-calificacion-detalle.json');
        $payload['evaluaciones'][0]['nota_porcentaje'] = 105.0;

        $result = $this->validator->validateCalificacionDetalle($payload);
        self::assertFalse($result['valid']);
    }

    public function testInvalidCalificacionTipoResultadoAndEscalaFails(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-calificacion-detalle.json');
        $payload['tipo_resultado'] = 'INVALID';
        $payload['escala_origen'] = '0-50';

        $result = $this->validator->validateCalificacionDetalle($payload);
        self::assertFalse($result['valid']);
    }

    public function testInvalidEstudiantePerfilSedeAndMissingSchemaVersionFail(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-estudiante-perfil.json');
        unset($payload['schema_version']);
        $payload['datos_ingreso']['sede_destino'] = 'Caracas';

        $result = $this->validator->validateEstudiantePerfil($payload);
        self::assertFalse($result['valid']);
    }

    public function testInvalidReporteKardexCedulaAndIndiceFail(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-reporte-kardex.json');
        $payload['estudiante']['cedula'] = '123';
        $payload['resumen']['indice_academico_art34'] = 10.5;

        $result = $this->validator->validateReporteKardex($payload);
        self::assertFalse($result['valid']);
    }

    public function testInvalidMalformedJsonAndRemoteSchemaUriAreRejectedWithoutNetwork(): void
    {
        try {
            $this->validator->validateCalificacionDetalle('{json_roto');
            self::fail('Se esperaba AdaptationException ante JSON malformado.');
        } catch (AdaptationException $e) {
            self::assertSame('malformed_json', $e->getReasonCode());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->validator->validate(['ok' => true], 'https://evil.example.com/remote.schema.json');
    }

    public function testThrowsWhenSchemasDirectoryDoesNotExist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OpisJsonSchemaValidator(dirname(__DIR__, 3) . '/non-existent-schemas-dir');
    }

    public function testResolvesShortAliasesRelativePathsAndStdClassObjects(): void
    {
        $obj = json_decode($this->loadJsonFixture('valid/canonical-calificacion-detalle.json'), false, 512, JSON_THROW_ON_ERROR);
        self::assertIsObject($obj);

        self::assertTrue($this->validator->validate($obj, 'calificacion-detalle')['valid']);
        self::assertTrue($this->validator->validate($obj, 'canonical/calificacion-detalle.schema.json')['valid']);
        self::assertSame(
            OpisJsonSchemaValidator::SCHEMA_ESTUDIANTE_PERFIL,
            $this->validator->resolveSchemaUri('estudiante-perfil')
        );
        self::assertSame(
            OpisJsonSchemaValidator::SCHEMA_REPORTE_KARDEX,
            $this->validator->resolveSchemaUri('reporte-kardex')
        );
    }

    public function testThrowsAdaptationExceptionWhenArrayContainsNonEncodableNanFloat(): void
    {
        $this->expectException(AdaptationException::class);
        $this->validator->validate(['nota' => NAN], 'calificacion-detalle');
    }

    // --- BOUNDARY CASES (4) ---

    public function testBoundaryCalificacionEvaluacionRangesAndCompetenciaPattern(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-calificacion-detalle.json');
        $payload['competencias'] = ['db', str_repeat('a', 40)];
        $payload['evaluaciones'] = [
            [
                'momento' => 'inicial',
                'instrumento' => 'auto_evaluacion',
                'tipo' => 'taller',
                'titulo' => 'X',
                'nota_porcentaje' => 0.0,
                'ponderacion' => 0.0,
            ],
            [
                'momento' => 'integrador',
                'instrumento' => 'hetero_evaluacion',
                'tipo' => 'extraordinaria',
                'titulo' => str_repeat('T', 120),
                'nota_porcentaje' => 100.0,
                'ponderacion' => 1.0,
            ],
        ];

        $validResult = $this->validator->validateCalificacionDetalle($payload);
        self::assertTrue($validResult['valid'], json_encode($validResult['errors'], JSON_PRETTY_PRINT) ?: '');

        $payload['competencias'] = ['x'];
        $invalidResult = $this->validator->validateCalificacionDetalle($payload);
        self::assertFalse($invalidResult['valid']);
    }

    public function testBoundaryExtSchemaMax50PropertiesAllowed51Rejected(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-calificacion-detalle.json');
        $ext50 = [];
        for ($i = 1; $i <= 50; $i++) {
            $ext50["extra_key_$i"] = $i;
        }
        $payload['ext'] = $ext50;

        self::assertTrue($this->validator->validateCalificacionDetalle($payload)['valid']);

        $payload['ext']['extra_key_51'] = 51;
        self::assertFalse($this->validator->validateCalificacionDetalle($payload)['valid']);
    }

    public function testBoundaryReporteKardexCohorteCreditosAndIndiceLimits(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-reporte-kardex.json');
        $payload['estudiante']['cohorte'] = 1982;
        $payload['resumen']['indice_academico_art34'] = 1.0;
        $payload['historial_academico'][0]['creditos'] = 20;

        self::assertTrue($this->validator->validateReporteKardex($payload)['valid']);

        $payload['resumen']['indice_academico_art34'] = null;
        self::assertTrue($this->validator->validateReporteKardex($payload)['valid']);

        $payload['estudiante']['cohorte'] = 1981;
        self::assertFalse($this->validator->validateReporteKardex($payload)['valid']);
    }

    public function testBoundaryEstudiantePerfilBeneficioHoursAndCoverageLimits(): void
    {
        $payload = $this->loadJsonFixtureAsArray('valid/canonical-estudiante-perfil.json');
        $payload['beneficio_socioeconomico']['horas_semanales'] = 40;
        $payload['beneficio_socioeconomico']['porcentaje_cobertura'] = 0.0;

        self::assertTrue($this->validator->validateEstudiantePerfil($payload)['valid']);

        $payload['beneficio_socioeconomico']['horas_semanales'] = 41;
        self::assertFalse($this->validator->validateEstudiantePerfil($payload)['valid']);
    }

    private function loadJsonFixture(string $relativePath): string
    {
        $path = $this->fixturesDir . '/' . $relativePath;
        $contents = file_get_contents($path);
        self::assertIsString($contents, 'No se pudo leer fixture: ' . $path);

        return $contents;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonFixtureAsArray(string $relativePath): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($this->loadJsonFixture($relativePath), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
