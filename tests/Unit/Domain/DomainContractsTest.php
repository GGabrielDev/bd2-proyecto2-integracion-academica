<?php

declare(strict_types=1);

namespace Tests\Unit\Domain;

use App\Domain\Contract\AdaptationResult;
use App\Domain\Contract\ArchiveStorageInterface;
use App\Domain\Contract\ContractAdapterInterface;
use App\Domain\Contract\HttpSourceResponse;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Domain\Contract\StoredArchive;
use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\StorageException;
use App\Domain\Exception\XmlSecurityException;
use App\Domain\Model\AsignaturaDto;
use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\EstatusCace;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\EvaluacionItemDto;
use App\Domain\Model\FuenteExterna;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\PeriodoAcademicoDto;
use App\Domain\Model\SedeUneg;
use App\Domain\Model\TipoAlumno;
use App\Domain\Model\TipoResultado;
use App\Domain\Model\TipoUnidadCurricular;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Domain\Policy\UnegScaleTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DomainContractsTest extends TestCase
{
    public function testDomainDirectoryHasZeroFrameworkDependencies(): void
    {
        $domainDir = dirname(__DIR__, 3) . '/backend/src/Domain';
        self::assertDirectoryExists($domainDir);

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($domainDir));
        $checkedFiles = 0;

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $checkedFiles++;
            $contents = file_get_contents($file->getPathname());
            self::assertIsString($contents);

            self::assertDoesNotMatchRegularExpression('/\buse\s+Slim\\\\/i', $contents, $file->getFilename());
            self::assertDoesNotMatchRegularExpression('/\buse\s+GuzzleHttp\\\\/i', $contents, $file->getFilename());
            self::assertDoesNotMatchRegularExpression('/\buse\s+PDO\b|\bnew\s+\\\\?PDO\b/i', $contents, $file->getFilename());
            self::assertDoesNotMatchRegularExpression('/\buse\s+DI\\\\/i', $contents, $file->getFilename());
        }

        self::assertGreaterThan(0, $checkedFiles);
    }

    #[DataProvider('art27BoundaryProvider')]
    public function testUnegScaleTableArt27Boundaries(float $percentage, int $expectedGrade, bool $expectedPassing): void
    {
        $grade = UnegScaleTable::fromPercentage($percentage);

        self::assertSame($expectedGrade, $grade);
        self::assertSame($expectedPassing, UnegScaleTable::isPassingGrade($grade));
    }

    /**
     * @return array<string, array{float, int, bool}>
     */
    public static function art27BoundaryProvider(): array
    {
        return [
            'zero percent' => [0.00, 1, false],
            'upper band 1' => [14.99, 1, false],
            'lower band 2' => [15.00, 2, false],
            'just below passing' => [54.99, 5, false],
            'exact passing threshold' => [55.00, 6, true],
            'mid passing' => [78.50, 8, true],
            'upper band 9' => [94.99, 9, true],
            'lower band 10' => [95.00, 10, true],
            'hundred percent' => [100.00, 10, true],
        ];
    }

    public function testUnegScaleTableRejectsOutOfRangePercentages(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UnegScaleTable::fromPercentage(100.01);
    }

    public function testUnegScaleTableRejectsNegativePercentages(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UnegScaleTable::fromPercentage(-0.01);
    }

    public function testUnegScaleTableNormalizesExternalScalesToPercentage(): void
    {
        self::assertEqualsWithDelta(78.5, UnegScaleTable::normalizeToPercentage(15.7, EscalaOrigen::ESCALA_0_20), 0.001);
        self::assertEqualsWithDelta(54.95, UnegScaleTable::normalizeToPercentage(10.99, EscalaOrigen::ESCALA_0_20), 0.001);
        self::assertEqualsWithDelta(55.0, UnegScaleTable::normalizeToPercentage(11.0, EscalaOrigen::ESCALA_0_20), 0.001);
        self::assertEqualsWithDelta(92.5, UnegScaleTable::normalizeToPercentage(92.5, EscalaOrigen::ESCALA_0_100), 0.001);
    }

    public function testUnegScaleTableHonorsArt79(): void
    {
        self::assertNull(UnegScaleTable::projectedHonor(9.22));
        self::assertSame('Cum Laude', UnegScaleTable::projectedHonor(9.23));
        self::assertSame('Magna Cum Laude', UnegScaleTable::projectedHonor(9.49));
        self::assertSame('Suma Cum Laude', UnegScaleTable::projectedHonor(9.80));
    }

    public function testSourceOfTruthPolicyEnforcesPrecedenceAndSyncOrder(): void
    {
        $policy = new SourceOfTruthPolicy();

        self::assertSame(
            [
                FuenteExterna::EXT_ADMISION,
                FuenteExterna::EXT_BIENESTAR,
                FuenteExterna::EXT_REGISTRO,
                FuenteExterna::EXT_LMS,
            ],
            $policy->syncOrder()
        );

        self::assertTrue($policy->canModifyStudentIdentity(FuenteExterna::EXT_ADMISION));
        self::assertFalse($policy->canModifyStudentIdentity(FuenteExterna::EXT_BIENESTAR));
        self::assertFalse($policy->canModifyStudentIdentity(FuenteExterna::EXT_REGISTRO));
        self::assertFalse($policy->canModifyStudentIdentity(FuenteExterna::EXT_LMS));

        self::assertTrue($policy->canModifyBenefit(FuenteExterna::EXT_BIENESTAR));
        self::assertFalse($policy->canModifyBenefit(FuenteExterna::EXT_ADMISION));

        self::assertTrue($policy->canModifyEnrollment(FuenteExterna::EXT_REGISTRO));
        self::assertTrue($policy->canModifyGrade(FuenteExterna::EXT_LMS));

        self::assertNull($policy->requiredParentDependency(FuenteExterna::EXT_ADMISION));
        self::assertSame(FuenteExterna::EXT_ADMISION, $policy->requiredParentDependency(FuenteExterna::EXT_BIENESTAR));
        self::assertSame(FuenteExterna::EXT_ADMISION, $policy->requiredParentDependency(FuenteExterna::EXT_REGISTRO));
        self::assertSame(FuenteExterna::EXT_REGISTRO, $policy->requiredParentDependency(FuenteExterna::EXT_LMS));
    }

    public function testCanonicalEnumsAndDtosRepresentUnegDomain(): void
    {
        self::assertCount(10, EstatusCace::cases());
        self::assertCount(4, SedeUneg::cases());

        $estudiante = new EstudianteDto(
            cedula: 'V-28456789',
            nombres: 'María Gabriela',
            apellidos: 'Rondón Salazar',
            emailInstitucional: 'mg.rondon@uneg.edu.ve',
            sede: SedeUneg::PUERTO_ORDAZ,
            proyectoCarrera: 'Ingeniería en Informática',
            nivelEstudio: NivelEstudio::PREGRADO_PROFESIONAL,
            tipoAlumno: TipoAlumno::REGULAR,
            cohorte: 2024,
            estadoAcademico: EstatusCace::ACTIVO,
            perfilJson: ['schema_version' => '1.0', 'fuente_version' => 'ext_admision-v1', 'ext' => []],
            fuenteVersion: 'ext_admision-v1',
        );

        self::assertSame('V-28456789', $estudiante->cedula);
        self::assertSame(SedeUneg::PUERTO_ORDAZ, $estudiante->sede);

        $beneficio = new BeneficioSocioeconomicoDto(
            cedula: 'V-28456789',
            tipo: 'beca_excelencia',
            lapsoVigencia: '2026-I',
            porcentajeCobertura: 100.0,
            horasSemanales: 0,
            actividadSocialCumplida: true,
            fuente: 'ext_bienestar-v1',
        );
        self::assertSame('beca_excelencia', $beneficio->tipo);

        $asignatura = new AsignaturaDto(
            codigo: 'DHU-0001',
            nombre: 'Taller de Ecología',
            descripcion: 'Taller 0 UC',
            tipoUnidad: TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO,
            creditos: 0,
            areaConocimiento: 'Desarrollo Humano',
            departamento: 'Formación General',
            activa: true,
        );
        self::assertSame(0, $asignatura->creditos);

        $periodo = new PeriodoAcademicoDto(
            codigo: '2026-I',
            nombre: 'Semestre 2026-I',
            tipoLapso: 'semestre_regular',
            fechaInicio: '2026-03-16',
            fechaFin: '2026-07-10',
            activo: true,
        );
        self::assertSame('2026-I', $periodo->codigo);

        $inscripcion = new InscripcionDto(
            cedula: 'V-28456789',
            asignaturaCodigo: 'INF-4214',
            periodoCodigo: '2026-I',
            seccion: '01',
            intentoNumero: 1,
            modalidadCursado: 'presencial',
            estadoInscripcion: 'inscrito',
            fechaInscripcion: '2026-03-16',
        );
        self::assertSame(1, $inscripcion->intentoNumero);

        $item = new EvaluacionItemDto(
            momento: 'integrador',
            instrumento: 'hetero_evaluacion',
            tipo: 'actividad_integradora',
            titulo: 'Proyecto Integrador',
            notaPorcentaje: 78.0,
            ponderacion: 0.35,
        );

        $calificacion = new CalificacionDto(
            cedula: 'V-28456789',
            asignaturaCodigo: 'INF-4214',
            periodoCodigo: '2026-I',
            notaDefinitiva: 8,
            notaPorcentual: 78.5,
            tipoResultado: TipoResultado::NUMERICA,
            escalaOrigen: EscalaOrigen::ESCALA_0_20,
            estadoAprobacion: EstadoAprobacion::APROBADO,
            porcentajeAsistencia: 92.5,
            detalleEvaluacionJson: [
                'schema_version' => '1.0',
                'competencias' => ['modelado-json'],
                'evaluaciones' => [$item->toArray()],
            ],
        );
        self::assertSame(8, $calificacion->notaDefinitiva);
    }

    public function testDomainExceptionsExposeStructuredMetadataAndContractsExist(): void
    {
        self::assertTrue(interface_exists(ContractAdapterInterface::class));
        self::assertTrue(interface_exists(ArchiveStorageInterface::class));
        self::assertTrue(interface_exists(SourceHttpClientInterface::class));

        $result = new AdaptationResult(
            sourceVersion: 'ext_lms-v1',
            canonicalData: ['nota_definitiva' => 8],
            warnings: ['Atributo opcional proctoring_score preservado en $.ext'],
            unexpectedKeys: ['proctoring_score'],
            preservedInExt: ['proctoring_score' => 99],
        );
        self::assertTrue($result->hasWarnings());

        $stored = new StoredArchive(
            storageKey: 'snapshots/2026/lote.json',
            mimeType: 'application/json',
            sizeBytes: 128,
            checksumSha256: str_repeat('a', 64),
        );
        self::assertSame(128, $stored->sizeBytes);

        $httpResponse = new HttpSourceResponse(
            statusCode: 200,
            headers: ['Content-Type' => 'application/json'],
            body: '{"ok":true}',
            contentType: 'application/json',
        );
        self::assertSame(200, $httpResponse->statusCode);

        $adaptEx = AdaptationException::missingRequiredFields(
            source: 'ext_lms-v1',
            missingFields: ['score_pct'],
            unexpectedKeys: ['renamed_grade_pct'],
        );
        self::assertSame('missing_required_field', $adaptEx->getReasonCode());
        self::assertSame(
            [
                'source' => 'ext_lms-v1',
                'reason' => 'missing_required_field',
                'missing_fields' => ['score_pct'],
                'unexpected_keys' => ['renamed_grade_pct'],
            ],
            $adaptEx->getDetails()
        );

        $xmlEx = XmlSecurityException::forbiddenConstruct('<!DOCTYPE');
        self::assertSame(400, $xmlEx->getHttpStatusHint());
        self::assertSame('xxe_forbidden_construct', $xmlEx->getReasonCode());

        $xmlTooLarge = XmlSecurityException::payloadTooLarge(3000000, 2097152);
        self::assertSame(413, $xmlTooLarge->getHttpStatusHint());

        $storageEx = StorageException::checksumMismatch('local_mount', 'kardex.json');
        self::assertSame('checksum_mismatch', $storageEx->getReasonCode());
    }
}
