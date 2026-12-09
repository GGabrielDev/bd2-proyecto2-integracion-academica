<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Application\DomainRules\SourceOfTruthPolicy;
use App\Application\DomainRules\UnegGradeConverter;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\EvaluacionItemDto;
use App\Domain\Model\FuenteExterna;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\TipoResultado;
use App\Domain\Model\TipoUnidadCurricular;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UnegDomainRulesTest extends TestCase
{
    private UnegGradeConverter $converter;
    private SourceOfTruthPolicy $policy;
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->converter = new UnegGradeConverter();
        $this->policy = new SourceOfTruthPolicy();
        $this->fixturesDir = dirname(__DIR__, 2) . '/Fixtures';
    }

    // --- VALID CASES (6) ---

    public function testConverts020And0100ScalesToUnegArt27(): void
    {
        $from20 = $this->converter->convertGrade(15.7, EscalaOrigen::ESCALA_0_20, TipoResultado::NUMERICA);
        self::assertSame(8, $from20['nota_definitiva']);
        self::assertEqualsWithDelta(78.5, $from20['nota_porcentual'], 0.01);
        self::assertSame(EstadoAprobacion::APROBADO, $from20['estado_aprobacion']);

        $from100 = $this->converter->convertGrade(78.5, EscalaOrigen::ESCALA_0_100, TipoResultado::NUMERICA);
        self::assertSame(8, $from100['nota_definitiva']);
        self::assertSame(EstadoAprobacion::APROBADO, $from100['estado_aprobacion']);
    }

    public function testConvertsDirect1To10ScaleAndWorkshopQualitativeGrades(): void
    {
        $direct = $this->converter->convertGrade(6, EscalaOrigen::ESCALA_1_10, TipoResultado::NUMERICA);
        self::assertSame(6, $direct['nota_definitiva']);
        self::assertSame(EstadoAprobacion::APROBADO, $direct['estado_aprobacion']);

        $tallerA = $this->converter->convertGrade(
            'A',
            EscalaOrigen::CUALITATIVA_TALLER,
            TipoResultado::A,
            TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO
        );
        self::assertNull($tallerA['nota_definitiva']);
        self::assertSame(TipoResultado::A, $tallerA['tipo_resultado']);
        self::assertSame(EstadoAprobacion::APROBADO, $tallerA['estado_aprobacion']);

        $tallerNa = $this->converter->convertGrade(
            'NA',
            EscalaOrigen::CUALITATIVA_TALLER,
            TipoResultado::NA,
            TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO
        );
        self::assertNull($tallerNa['nota_definitiva']);
        self::assertSame(EstadoAprobacion::REPROBADO, $tallerNa['estado_aprobacion']);
    }

    public function testCalculatesArt34AcademicIndexIncludingFailedNumericAndExcludingSpecialAndZeroCredit(): void
    {
        $summary = $this->converter->calculateAcademicIndexArt34([
            // 4 UC * 8 = 32
            ['creditos' => 4, 'nota_definitiva' => 8, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'aprobado'],
            // 3 UC * 4 (reprobada debe incluirse según Art. 34) = 12
            ['creditos' => 3, 'nota_definitiva' => 4, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'reprobado'],
            // Taller 0 UC aprobado 'A' (excluido del promedio, cuenta en unidades_aprobadas)
            ['creditos' => 0, 'nota_definitiva' => null, 'tipo_resultado' => 'A', 'estado_aprobacion' => 'aprobado'],
            // OB y NP excluidos del promedio Art. 34
            ['creditos' => 3, 'nota_definitiva' => null, 'tipo_resultado' => 'OB', 'estado_aprobacion' => 'observacion_ob'],
            ['creditos' => 2, 'nota_definitiva' => null, 'tipo_resultado' => 'NP', 'estado_aprobacion' => 'no_presento'],
        ]);

        // (32 + 12) / (4 + 3) = 44 / 7 = 6.29
        self::assertSame(5, $summary['unidades_cursadas']);
        self::assertSame(2, $summary['unidades_aprobadas']);
        self::assertSame(12, $summary['creditos_cursados']);
        self::assertSame(4, $summary['creditos_aprobados']);
        self::assertSame(6.29, $summary['indice_academico_art34']);
        self::assertNull($summary['mencion_proyectada']);
    }

    public function testGeneratesNonBlockingRegulatoryAlertsForWeightAndAttendance(): void
    {
        $items = [
            new EvaluacionItemDto('procesos', 'hetero_evaluacion', 'parcial', 'Parcial Sobrepoderado', 68.0, 0.35),
            new EvaluacionItemDto('inicial', 'auto_evaluacion', 'taller', 'Diagnóstico', 80.0, 0.25),
        ];

        $alertsPre = $this->converter->collectRegulatoryAlerts($items, 70.0, NivelEstudio::PREGRADO_PROFESIONAL);
        self::assertCount(2, $alertsPre);
        self::assertStringContainsString('0.35', $alertsPre[0]);
        self::assertStringContainsString('0.25', $alertsPre[0]);
        self::assertStringContainsString('75%', $alertsPre[1]);

        $alertsPost = $this->converter->collectRegulatoryAlerts([], 78.0, NivelEstudio::POSTGRADO);
        self::assertCount(1, $alertsPost);
        self::assertStringContainsString('80%', $alertsPost[0]);
    }

    public function testSourceOfTruthPolicyEnforcesOrderAndAuthoritativeWrites(): void
    {
        self::assertSame(
            [
                FuenteExterna::EXT_ADMISION,
                FuenteExterna::EXT_BIENESTAR,
                FuenteExterna::EXT_REGISTRO,
                FuenteExterna::EXT_LMS,
            ],
            $this->policy->syncOrder()
        );

        $admisionWrite = $this->policy->evaluateStudentWrite(FuenteExterna::EXT_ADMISION, false);
        self::assertTrue($admisionWrite['allowed']);
        self::assertSame('integrate', $admisionWrite['decision']);

        $bienestarEnrich = $this->policy->evaluateBenefitEnrichment(FuenteExterna::EXT_BIENESTAR, true);
        self::assertTrue($bienestarEnrich['allowed']);
        self::assertSame('integrate', $bienestarEnrich['decision']);
    }

    public function testSourceOfTruthPolicyDetectsMissingParentDependencies(): void
    {
        $bienestarMissing = $this->policy->evaluateBenefitEnrichment(FuenteExterna::EXT_BIENESTAR, false);
        self::assertFalse($bienestarMissing['allowed']);
        self::assertSame('dependencia_faltante', $bienestarMissing['decision']);

        $lmsMissing = $this->policy->evaluateGradeWrite(FuenteExterna::EXT_LMS, false);
        self::assertFalse($lmsMissing['allowed']);
        self::assertSame('dependencia_faltante', $lmsMissing['decision']);
    }

    // --- INVALID CASES (4) ---

    public function testRejectsOutOfRangeExternalScoresAndNonNumericInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->converter->convertGrade(25, EscalaOrigen::ESCALA_0_20, TipoResultado::NUMERICA);
    }

    public function testRejectsNonNumericStringForNumericGrade(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->converter->convertGrade('pendiente', EscalaOrigen::ESCALA_0_20, TipoResultado::NUMERICA);
    }

    public function testRejectsNumericGradeOnZeroCreditWorkshop(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->converter->convertGrade(
            8,
            EscalaOrigen::ESCALA_1_10,
            TipoResultado::NUMERICA,
            TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO
        );
    }

    public function testSourceOfTruthBlocksIdentityOverrideFromRegistroAndLms(): void
    {
        $overrideFixture = json_decode(
            (string) file_get_contents($this->fixturesDir . '/evolution/source-of-truth-override-attempt.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($overrideFixture);
        self::assertArrayHasKey('student_override_attempt', $overrideFixture);

        $registroOverride = $this->policy->evaluateStudentWrite(FuenteExterna::EXT_REGISTRO, true);
        self::assertFalse($registroOverride['allowed']);
        self::assertSame('omitido_precedencia', $registroOverride['decision']);

        $lmsOverride = $this->policy->evaluateStudentWrite(FuenteExterna::EXT_LMS, true);
        self::assertFalse($lmsOverride['allowed']);
        self::assertSame('omitido_precedencia', $lmsOverride['decision']);
    }

    // --- BOUNDARY CASES (6) ---

    #[DataProvider('art27BoundariesFixtureProvider')]
    public function testArt27BoundaryCasesFromFixture(
        string $escala,
        float $valorEntrada,
        float $porcentajeEsperado,
        int $notaEsperada,
        string $estadoEsperado
    ): void {
        $result = $this->converter->convertGrade($valorEntrada, $escala, TipoResultado::NUMERICA);

        self::assertEqualsWithDelta($porcentajeEsperado, (float) $result['nota_porcentual'], 0.01);
        self::assertSame($notaEsperada, $result['nota_definitiva']);
        self::assertSame($estadoEsperado, $result['estado_aprobacion']->value);
    }

    /**
     * @return array<string, array{string, float, float, int, string}>
     */
    public static function art27BoundariesFixtureProvider(): array
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/Fixtures/boundary/art27-limites-porcentaje.json');
        /** @var array{casos: list<array{id: string, escala: string, valor_entrada: float|int, porcentaje_esperado: float|int, nota_uneg_esperada: int, estado_aprobacion_esperado: string}>} $decoded */
        $decoded = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);

        $cases = [];
        foreach ($decoded['casos'] as $caso) {
            $cases[$caso['id']] = [
                $caso['escala'],
                (float) $caso['valor_entrada'],
                (float) $caso['porcentaje_esperado'],
                $caso['nota_uneg_esperada'],
                $caso['estado_aprobacion_esperado'],
            ];
        }

        return $cases;
    }

    public function testBoundaryObAndNpSpecialResultsAndRectificationTransition(): void
    {
        $ob = $this->converter->convertGrade('OB', EscalaOrigen::OBSERVACION, TipoResultado::OB);
        self::assertNull($ob['nota_definitiva']);
        self::assertSame(EstadoAprobacion::OBSERVACION_OB, $ob['estado_aprobacion']);

        $np = $this->converter->convertGrade('NP', EscalaOrigen::ESCALA_1_10, TipoResultado::NP);
        self::assertNull($np['nota_definitiva']);
        self::assertSame(EstadoAprobacion::NO_PRESENTO, $np['estado_aprobacion']);

        self::assertTrue($this->policy->canRectifyGrade(TipoResultado::OB, TipoResultado::NUMERICA));
        self::assertFalse($this->policy->canRectifyGrade(TipoResultado::A, TipoResultado::NUMERICA));
    }

    public function testBoundaryAttendanceExactlyAtMinimumDoesNotTriggerAlert(): void
    {
        $alertsPre = $this->converter->collectRegulatoryAlerts(
            [new EvaluacionItemDto('inicial', 'auto_evaluacion', 'parcial', 'Parcial Tope', 75.0, 0.25)],
            75.0,
            NivelEstudio::PREGRADO_PROFESIONAL
        );
        self::assertSame([], $alertsPre);

        $alertsPost = $this->converter->collectRegulatoryAlerts([], 80.0, NivelEstudio::POSTGRADO);
        self::assertSame([], $alertsPost);
    }

    public function testBoundaryArt34ReturnsNullIndexWhenOnlySpecialOrZeroCreditExist(): void
    {
        $summary = $this->converter->calculateAcademicIndexArt34([
            ['creditos' => 0, 'nota_definitiva' => null, 'tipo_resultado' => 'A', 'estado_aprobacion' => 'aprobado'],
            ['creditos' => 4, 'nota_definitiva' => null, 'tipo_resultado' => 'OB', 'estado_aprobacion' => 'observacion_ob'],
        ]);

        self::assertNull($summary['indice_academico_art34']);
        self::assertNull($summary['mencion_proyectada']);
        self::assertSame(2, $summary['unidades_cursadas']);
        self::assertSame(1, $summary['unidades_aprobadas']);
    }

    public function testBoundaryArt79ProjectedHonorsThresholds(): void
    {
        $cumLaude = $this->converter->calculateAcademicIndexArt34([
            ['creditos' => 10, 'nota_definitiva' => 9, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'aprobado'],
            ['creditos' => 3, 'nota_definitiva' => 10, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'aprobado'],
        ]);
        // (90 + 30) / 13 = 9.23
        self::assertSame(9.23, $cumLaude['indice_academico_art34']);
        self::assertSame('Cum Laude', $cumLaude['mencion_proyectada']);

        $magna = $this->converter->calculateAcademicIndexArt34([
            ['creditos' => 1, 'nota_definitiva' => 9, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'aprobado'],
            ['creditos' => 1, 'nota_definitiva' => 10, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'aprobado'],
        ]);
        // 9.50 >= 9.49 -> Magna Cum Laude
        self::assertSame(9.5, $magna['indice_academico_art34']);
        self::assertSame('Magna Cum Laude', $magna['mencion_proyectada']);

        $suma = $this->converter->calculateAcademicIndexArt34([
            ['creditos' => 4, 'nota_definitiva' => 10, 'tipo_resultado' => 'numerica', 'estado_aprobacion' => 'aprobado'],
        ]);
        self::assertSame('Suma Cum Laude', $suma['mencion_proyectada']);
    }

    public function testBoundarySourceOfTruthDisallowsNonAuthoritativeEnrollmentAndBenefitWrites(): void
    {
        self::assertSame(FuenteExterna::EXT_ADMISION, $this->policy->authoritativeSourceFor('estudiantes'));
        self::assertSame(FuenteExterna::EXT_REGISTRO, $this->policy->requiredParentDependency(FuenteExterna::EXT_LMS));
        self::assertTrue($this->policy->evaluateStudentWrite(FuenteExterna::EXT_ADMISION, true)['allowed']);
        self::assertTrue($this->policy->evaluateEnrollmentWrite(FuenteExterna::EXT_REGISTRO, true)['allowed']);
        self::assertSame('dependencia_faltante', $this->policy->evaluateEnrollmentWrite(FuenteExterna::EXT_REGISTRO, false)['decision']);
        self::assertTrue($this->policy->evaluateGradeWrite(FuenteExterna::EXT_LMS, true)['allowed']);
        self::assertTrue($this->policy->canRectifyGrade(TipoResultado::NP, TipoResultado::NUMERICA));
        self::assertTrue($this->policy->canRectifyGrade(TipoResultado::NUMERICA, TipoResultado::NUMERICA));
        self::assertSame('omitido_precedencia', $this->policy->evaluateBenefitEnrichment(FuenteExterna::EXT_ADMISION, true)['decision']);
        self::assertSame('omitido_precedencia', $this->policy->evaluateEnrollmentWrite(FuenteExterna::EXT_LMS, true)['decision']);
        self::assertSame('omitido_precedencia', $this->policy->evaluateGradeWrite(FuenteExterna::EXT_REGISTRO, true)['decision']);
    }

    public function testRejectsNanNumericScoreInUnegGradeConverter(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->converter->convertGrade(NAN, EscalaOrigen::ESCALA_0_100, TipoResultado::NUMERICA);
    }
}
