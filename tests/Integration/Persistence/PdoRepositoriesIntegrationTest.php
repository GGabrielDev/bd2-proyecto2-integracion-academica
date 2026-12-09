<?php

declare(strict_types=1);

namespace Tests\Integration\Persistence;

use App\Domain\Exception\AdaptationException;
use App\Domain\Model\AsignaturaDto;
use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\EstatusCace;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\PeriodoAcademicoDto;
use App\Domain\Model\SedeUneg;
use App\Domain\Model\TipoAlumno;
use App\Domain\Model\TipoResultado;
use App\Domain\Model\TipoUnidadCurricular;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use InvalidArgumentException;
use RuntimeException;

/**
 * 14 TDD integration tests (6V / 5I / 3L) for PDO repositories, Source of Truth reconciliation,
 * batch isolation, OB -> definitive grade history, and admin security hygiene.
 */
final class PdoRepositoriesIntegrationTest extends MysqlIntegrationTestCase
{
    private PdoIngestionRepository $ingestionRepo;
    private PdoAdminRepository $adminRepo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ingestionRepo = new PdoIngestionRepository($this->pdo, new SourceOfTruthPolicy());
        $this->adminRepo = new PdoAdminRepository($this->pdo);
    }

    public function testValid1UpsertEstudianteIsIdempotentByCedulaAndPreservesBienestarBenefit(): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $bienestarId = $this->lookupSourceId('ext_bienestar');

        $lote1 = $this->ingestionRepo->beginBatch('11111111-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 1);
        $dto = $this->makeEstudianteDto('V-28456789', 'María Gabriela', 'Rondón Salazar');
        $res1 = $this->ingestionRepo->upsertEstudiante($lote1, $admisionId, 'ext_admision', $dto, ['student_dni' => 'V-28456789']);
        self::assertSame('integrado', $res1['status']);
        $studentId = $res1['estudiante_id'];

        $loteBien = $this->ingestionRepo->beginBatch('11111111-1111-4111-8111-111111111112', $bienestarId, 'ext_bienestar-v1', 1);
        $beneficio = new BeneficioSocioeconomicoDto('V-28456789', 'beca_excelencia', '2026-I', 100.0, 0, true, 'ext_bienestar-v1');
        $this->ingestionRepo->enrichBeneficioSocioeconomico($loteBien, 'ext_bienestar', $beneficio, ['citizen_id' => 'V-28456789']);

        $lote2 = $this->ingestionRepo->beginBatch('11111111-1111-4111-8111-111111111113', $admisionId, 'ext_admision-v1', 1);
        $updatedDto = $this->makeEstudianteDto('V-28456789', 'María Gabriela', 'Rondón de Pérez', EstatusCace::ACTIVO);
        $res2 = $this->ingestionRepo->upsertEstudiante($lote2, $admisionId, 'ext_admision', $updatedDto, ['student_dni' => 'V-28456789']);

        self::assertSame($studentId, $res2['estudiante_id']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM estudiantes')->fetchColumn());

        $row = $this->pdo->query("SELECT apellidos, beneficio_tipo_virtual FROM estudiantes WHERE cedula = 'V-28456789'")->fetch();
        self::assertSame('Rondón de Pérez', $row['apellidos']);
        self::assertSame('beca_excelencia', $row['beneficio_tipo_virtual']);
    }

    public function testValid2ExtBienestarEnrichesOnlyBeneficioJsonAndUpdatesVirtualColumn(): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $bienestarId = $this->lookupSourceId('ext_bienestar');

        $loteAdm = $this->ingestionRepo->beginBatch('22222222-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 1);
        $this->ingestionRepo->upsertEstudiante(
            $loteAdm,
            $admisionId,
            'ext_admision',
            $this->makeEstudianteDto('V-28456789', 'María Gabriela', 'Rondón Salazar', EstatusCace::REGIMEN_CONDICIONAL),
            ['student_dni' => 'V-28456789']
        );

        $loteBien = $this->ingestionRepo->beginBatch('22222222-1111-4111-8111-111111111112', $bienestarId, 'ext_bienestar-v1', 1);
        $beneficio = new BeneficioSocioeconomicoDto('V-28456789', 'preparador', '2026-I', 75.0, 12, true, 'ext_bienestar-v1');
        $res = $this->ingestionRepo->enrichBeneficioSocioeconomico($loteBien, 'ext_bienestar', $beneficio, ['citizen_id' => 'V-28456789']);

        self::assertSame('integrado', $res['status']);
        $row = $this->pdo->query(
            "SELECT nombres, apellidos, sede, proyecto_carrera, estado_academico, beneficio_tipo_virtual,
                    JSON_UNQUOTE(JSON_EXTRACT(perfil_json, '$.beneficio_socioeconomico.horas_semanales')) AS horas
             FROM estudiantes WHERE cedula = 'V-28456789'"
        )->fetch();

        self::assertSame('María Gabriela', $row['nombres']);
        self::assertSame('Rondón Salazar', $row['apellidos']);
        self::assertSame('Puerto Ordaz', $row['sede']);
        self::assertSame('regimen_condicional', $row['estado_academico']);
        self::assertSame('preparador', $row['beneficio_tipo_virtual']);
        self::assertSame('12', (string) $row['horas']);
    }

    public function testValid3OrderedFourSourceSyncPersistsCompleteAcademicChainAndBatchMetadata(): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $bienestarId = $this->lookupSourceId('ext_bienestar');
        $registroId = $this->lookupSourceId('ext_registro');
        $lmsId = $this->lookupSourceId('ext_lms');

        $l1 = $this->ingestionRepo->beginBatch('33333333-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 1);
        $this->ingestionRepo->upsertEstudiante($l1, $admisionId, 'ext_admision', $this->makeEstudianteDto('V-28456789', 'María', 'Rondón'), ['dni' => 'V-28456789']);
        $this->ingestionRepo->finishBatch($l1, 1, 1, 0, 0);

        $l2 = $this->ingestionRepo->beginBatch('33333333-1111-4111-8111-111111111112', $bienestarId, 'ext_bienestar-v1', 1);
        $this->ingestionRepo->enrichBeneficioSocioeconomico($l2, 'ext_bienestar', new BeneficioSocioeconomicoDto('V-28456789', 'beca_basica', '2026-I', 50.0, 0, true, 'ext_bienestar-v1'), ['citizen_id' => 'V-28456789']);
        $this->ingestionRepo->finishBatch($l2, 1, 1, 0, 0);

        $l3 = $this->ingestionRepo->beginBatch('33333333-1111-4111-8111-111111111113', $registroId, 'ext_registro-v1', 3);
        $this->ingestionRepo->upsertPeriodoAcademico($l3, 'ext_registro', new PeriodoAcademicoDto('2026-II', 'Semestre 2026-II', 'semestre_regular', '2026-09-14', '2026-12-18', true), ['term' => '2026-II']);
        $this->ingestionRepo->upsertAsignatura($l3, 'ext_registro', new AsignaturaDto('INF-4299', 'Integración de Datos', 'Curso de integración SQL+JSON', TipoUnidadCurricular::REGULAR, 4, 'Ingeniería en Informática', 'Ciencia y Tecnología', true), ['course' => 'INF-4299']);
        $this->ingestionRepo->upsertInscripcion($l3, $registroId, 'ext_registro', new InscripcionDto('V-28456789', 'INF-4299', '2026-II', '01', 1, 'presencial', 'inscrito', '2026-09-14'), ['enrollment' => 'V-28456789']);
        $this->ingestionRepo->finishBatch($l3, 3, 3, 0, 0);

        $l4 = $this->ingestionRepo->beginBatch('33333333-1111-4111-8111-111111111114', $lmsId, 'ext_lms-v2', 1);
        $calRes = $this->ingestionRepo->upsertCalificacion($l4, $lmsId, 'ext_lms', $this->makeCalificacionDto('V-28456789', 'INF-4299', '2026-II', 9, 88.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO), ['grade' => 88.0]);
        $this->ingestionRepo->finishBatch($l4, 1, 1, 0, 0);

        self::assertSame('integrado', $calRes['status']);
        self::assertSame(1, $calRes['version_actual']);
        self::assertFalse($calRes['history_recorded']);

        $batch = $this->ingestionRepo->findBatchByUuid('33333333-1111-4111-8111-111111111114');
        self::assertNotNull($batch);
        self::assertSame('completado', $batch['estado_lote']);
        self::assertSame(1, (int) $batch['total_integrados']);
    }

    public function testValid4ObToDefinitiveGradeTransitionRecordsImmutableHistoryInSameTransaction(): void
    {
        $this->seedSingleEnrollment('V-28456789', 'INF-4214', '2026-I');
        $lmsId = $this->lookupSourceId('ext_lms');

        $loteOb = $this->ingestionRepo->beginBatch('44444444-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v1', 1);
        $obDto = $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', null, 48.0, TipoResultado::OB, EstadoAprobacion::OBSERVACION_OB, EscalaOrigen::OBSERVACION);
        $resOb = $this->ingestionRepo->upsertCalificacion($loteOb, $lmsId, 'ext_lms', $obDto, ['result_kind' => 'OB']);
        self::assertSame(1, $resOb['version_actual']);

        $loteRect = $this->ingestionRepo->beginBatch('44444444-1111-4111-8111-111111111112', $lmsId, 'ext_lms-v1', 1);
        $defDto = $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', 8, 78.5, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO, EscalaOrigen::ESCALA_0_100);
        $resRect = $this->ingestionRepo->upsertCalificacion(
            $loteRect,
            $lmsId,
            'ext_lms',
            $defDto,
            ['result_kind' => 'numeric', 'score_pct' => 78.5],
            [],
            'Cierre de Nota de Observación OB a definitiva 8 (Art. 21)'
        );

        self::assertSame(2, $resRect['version_actual']);
        self::assertTrue($resRect['history_recorded']);

        $histRow = $this->pdo->query(
            sprintf('SELECT * FROM calificacion_historial WHERE calificacion_id = %d', $resRect['calificacion_id'])
        )->fetch();
        self::assertIsArray($histRow);
        self::assertSame(1, (int) $histRow['version_numero']);
        self::assertNull($histRow['nota_anterior']);
        self::assertSame('OB', $histRow['tipo_resultado_anterior']);
        self::assertSame(8, (int) $histRow['nota_nueva']);
        self::assertSame('numerica', $histRow['tipo_resultado_nueva']);
        self::assertSame($resRect['evento_id'], (int) $histRow['evento_id']);
        self::assertStringContainsString('OB', (string) $histRow['motivo']);
    }

    public function testValid5AdminRepositoryManagesUsersSourcesStorageProfilesAndReports(): void
    {
        $hash = password_hash('ClaveSegura2026!', PASSWORD_ARGON2ID);
        $userId = $this->adminRepo->createUsuario('Nuevo Operador', 'nuevo.op@uneg.local', $hash, 'operador_integracion', true);
        self::assertGreaterThan(0, $userId);

        $found = $this->adminRepo->findUsuarioByEmail('nuevo.op@uneg.local');
        self::assertNotNull($found);
        self::assertSame('operador_integracion', $found['rol']);

        $usersList = $this->adminRepo->listUsuarios(20, 0, 'operador_integracion', true);
        self::assertNotEmpty($usersList);
        self::assertArrayNotHasKey('password_hash', $usersList[0]);

        $almacenId = $this->adminRepo->upsertAlmacenamiento(
            's3_secundario',
            'S3 Secundario',
            's3_compatible',
            's3://bucket-env',
            ['endpoint_env' => 'ARCHIVE_S3_ENDPOINT', 'secret_env' => 'ARCHIVE_S3_SECRET_KEY'],
            false,
            true
        );
        self::assertGreaterThan(0, $almacenId);

        $repId = $this->adminRepo->recordReporteArchivado(
            '55555555-5555-4555-8555-555555555555',
            'kardex',
            'json',
            $almacenId,
            'kardex/2026/v-28456789.json',
            'application/json',
            1024,
            str_repeat('a', 64),
            ['cedula' => 'V-28456789'],
            $userId
        );
        self::assertGreaterThan(0, $repId);

        $report = $this->adminRepo->findReporteByUuid('55555555-5555-4555-8555-555555555555');
        self::assertNotNull($report);
        self::assertSame('kardex/2026/v-28456789.json', $report['storage_key']);
    }

    public function testValid6RegulatoryAlertsAndAdaptationWarningsPersistWithoutBlockingGrade(): void
    {
        $this->seedSingleEnrollment('V-28456789', 'INF-4214', '2026-I');
        $lmsId = $this->lookupSourceId('ext_lms');
        $loteId = $this->ingestionRepo->beginBatch('66666666-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v2', 1);

        $dto = new CalificacionDto(
            cedula: 'V-28456789',
            asignaturaCodigo: 'INF-4214',
            periodoCodigo: '2026-I',
            notaDefinitiva: 7,
            notaPorcentual: 72.0,
            tipoResultado: TipoResultado::NUMERICA,
            escalaOrigen: EscalaOrigen::ESCALA_0_20,
            estadoAprobacion: EstadoAprobacion::APROBADO,
            porcentajeAsistencia: 68.0,
            detalleEvaluacionJson: [
                'schema_version' => '1.0',
                'fuente_version' => 'ext_lms-v2',
                'escala_origen' => '0-20',
                'tipo_resultado' => 'numerica',
                'nota_original' => 14.4,
                'modalidad_evaluacion' => 'presencial',
                'competencias' => ['modelado-json'],
                'evaluaciones' => [['momento' => 'integrador', 'instrumento' => 'hetero_evaluacion', 'tipo' => 'proyecto', 'titulo' => 'Final', 'nota_porcentaje' => 72.0, 'ponderacion' => 0.35]],
                'alertas_reglamentarias' => ['Ponderación 0.35 excede 0.25 (Art. 10)', 'Asistencia 68.0% < 75.0%'],
                'ext' => ['proctoring_score' => 99],
            ],
        );

        $res = $this->ingestionRepo->upsertCalificacion(
            $loteId,
            $lmsId,
            'ext_lms',
            $dto,
            ['proctoring_score' => 99],
            ['Atributo opcional proctoring_score preservado en $.ext']
        );

        self::assertSame('advertencia_adaptacion', $res['status']);
        $savedGrade = (int) $this->pdo->query('SELECT nota_definitiva FROM calificaciones')->fetchColumn();
        self::assertSame(7, $savedGrade);
        $auditCount = (int) $this->pdo->query("SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'alerta_reglamentaria'")->fetchColumn();
        self::assertSame(1, $auditCount);
    }

    public function testInvalid1SecondarySourcesCannotOverwriteExtAdmisionMasterIdentity(): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $registroId = $this->lookupSourceId('ext_registro');
        $lmsId = $this->lookupSourceId('ext_lms');

        $lAdm = $this->ingestionRepo->beginBatch('77777777-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 1);
        $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeEstudianteDto('V-28456789', 'María', 'Rondón'), ['dni' => 'V-28456789']);

        // Intento directo de ext_lms de sobrescribir estudiante
        $lLms = $this->ingestionRepo->beginBatch('77777777-1111-4111-8111-111111111112', $lmsId, 'ext_lms-v2', 1);
        $hijackDto = $this->makeEstudianteDto('V-28456789', 'Hack', 'Sobrescrito', EstatusCace::EXPULSADO);
        $resLms = $this->ingestionRepo->upsertEstudiante($lLms, $lmsId, 'ext_lms', $hijackDto, ['dni' => 'V-28456789']);
        self::assertSame('omitido_precedencia', $resLms['status']);

        // Intento de ext_registro con student_override_attempt junto con inscripción legítima
        $overrideFixture = $this->loadJsonFixture('evolution/source-of-truth-override-attempt.json');
        $lReg = $this->ingestionRepo->beginBatch('77777777-1111-4111-8111-111111111113', $registroId, 'ext_registro-v1', 1);
        $resReg = $this->ingestionRepo->upsertInscripcion(
            $lReg,
            $registroId,
            'ext_registro',
            new InscripcionDto('V-28456789', 'INF-4214', '2026-I', '01', 1, 'presencial', 'inscrito', '2026-03-16'),
            $overrideFixture,
            [],
            $overrideFixture['student_override_attempt']
        );
        self::assertSame('integrado', $resReg['status']);

        $student = $this->pdo->query("SELECT nombres, apellidos, sede, estado_academico FROM estudiantes WHERE cedula = 'V-28456789'")->fetch();
        self::assertSame('María', $student['nombres']);
        self::assertSame('Rondón', $student['apellidos']);
        self::assertSame('Puerto Ordaz', $student['sede']);
        self::assertSame('activo', $student['estado_academico']);

        $conflicts = (int) $this->pdo->query("SELECT COUNT(*) FROM auditoria_eventos WHERE accion = 'source_of_truth_conflict'")->fetchColumn();
        self::assertSame(2, $conflicts);
    }

    public function testInvalid2NonBienestarSourceCannotModifyBeneficioSocioeconomico(): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $lAdm = $this->ingestionRepo->beginBatch('88888888-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 1);
        $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeEstudianteDto('V-28456789', 'María', 'Rondón'), ['dni' => 'V-28456789']);

        $beneficio = new BeneficioSocioeconomicoDto('V-28456789', 'beca_excelencia', '2026-I', 100.0, 0, true, 'ext_admision-v1');
        $res = $this->ingestionRepo->enrichBeneficioSocioeconomico($lAdm, 'ext_admision', $beneficio, ['tipo' => 'beca_excelencia']);

        self::assertSame('omitido_precedencia', $res['status']);
        $virtual = $this->pdo->query("SELECT beneficio_tipo_virtual FROM estudiantes WHERE cedula = 'V-28456789'")->fetchColumn();
        self::assertNull($virtual);
    }

    public function testInvalid3DependenciaFaltanteIsIsolatedWithoutInventingProvisionalRows(): void
    {
        $bienestarId = $this->lookupSourceId('ext_bienestar');
        $registroId = $this->lookupSourceId('ext_registro');
        $lmsId = $this->lookupSourceId('ext_lms');

        $lBien = $this->ingestionRepo->beginBatch('99999999-1111-4111-8111-111111111111', $bienestarId, 'ext_bienestar-v1', 1);
        $resBien = $this->ingestionRepo->enrichBeneficioSocioeconomico(
            $lBien,
            'ext_bienestar',
            new BeneficioSocioeconomicoDto('V-99999999', 'beca_basica', '2026-I', 50.0, 0, true, 'ext_bienestar-v1'),
            ['citizen_id' => 'V-99999999']
        );
        self::assertSame('dependencia_faltante', $resBien['status']);

        $lReg = $this->ingestionRepo->beginBatch('99999999-1111-4111-8111-111111111112', $registroId, 'ext_registro-v1', 1);
        $resReg = $this->ingestionRepo->upsertInscripcion(
            $lReg,
            $registroId,
            'ext_registro',
            new InscripcionDto('V-99999999', 'INF-4214', '2026-I', '01', 1, 'presencial', 'inscrito', '2026-03-16'),
            ['student_dni' => 'V-99999999']
        );
        self::assertSame('dependencia_faltante', $resReg['status']);

        $lLms = $this->ingestionRepo->beginBatch('99999999-1111-4111-8111-111111111113', $lmsId, 'ext_lms-v2', 1);
        $resLms = $this->ingestionRepo->upsertCalificacion(
            $lLms,
            $lmsId,
            'ext_lms',
            $this->makeCalificacionDto('V-99999999', 'INF-4214', '2026-I', 8, 80.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO),
            ['student_dni' => 'V-99999999']
        );
        self::assertSame('dependencia_faltante', $resLms['status']);

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM estudiantes')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM inscripciones')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn());
        self::assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM ingesta_eventos WHERE estado = 'dependencia_faltante' AND motivo_error = 'dependencia_faltante'")->fetchColumn());
    }

    public function testInvalid4BatchIsolatesAdaptationErrorsAndDependenciaFaltanteWithoutAbortingValidItems(): void
    {
        $this->seedSingleEnrollment('V-28456789', 'INF-4214', '2026-I');
        $lmsId = $this->lookupSourceId('ext_lms');
        $loteId = $this->ingestionRepo->beginBatch('aaaaaaaa-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v1', 3);

        $items = [
            [
                'clave_natural' => 'V-28456789|INF-4214|2026-I',
                'raw' => ['student_dni' => 'V-28456789', 'score_pct' => 82.0],
                'action' => 'valid',
            ],
            [
                'clave_natural' => 'V-28456789|INF-4215|2026-I',
                'raw' => ['student_dni' => 'V-28456789', 'renamed_grade_pct' => 75.0],
                'action' => 'adaptation_error',
            ],
            [
                'clave_natural' => 'V-00000001|INF-4214|2026-I',
                'raw' => ['student_dni' => 'V-00000001', 'score_pct' => 90.0],
                'action' => 'missing_dep',
            ],
        ];

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'ext_lms-v1',
            'calificacion',
            $items,
            function (array $item) use ($loteId, $lmsId): string {
                if ($item['action'] === 'adaptation_error') {
                    throw AdaptationException::missingRequiredFields('ext_lms-v1', ['score_pct'], ['renamed_grade_pct']);
                }

                $cedula = $item['action'] === 'valid' ? 'V-28456789' : 'V-00000001';
                $dto = $this->makeCalificacionDto($cedula, 'INF-4214', '2026-I', 8, 82.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO);
                $res = $this->ingestionRepo->upsertCalificacion($loteId, $lmsId, 'ext_lms', $dto, $item['raw']);

                return $res['status'];
            }
        );

        self::assertSame('parcial_con_errores', $summary['estado_lote']);
        self::assertSame(1, $summary['total_integrados']);
        self::assertSame(2, $summary['total_errores']);
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM ingesta_eventos WHERE estado = 'error_adaptacion'")->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM ingesta_eventos WHERE estado = 'dependencia_faltante'")->fetchColumn());
    }

    public function testInvalid5AdminRepositoryRejectsPlaintextSecretsOsPathsAndInvalidSortWhitelist(): void
    {
        try {
            $this->adminRepo->upsertAlmacenamiento(
                'bad_s3',
                'Bad S3',
                's3_compatible',
                's3://bucket',
                ['secret_access_key' => 'plaintext_secret_123']
            );
            self::fail('Debe rechazar secretos planos en almacenamientos.config_json.');
        } catch (InvalidArgumentException) {
            // Esperado
        }

        try {
            $this->adminRepo->upsertAlmacenamiento(
                'bad_path',
                'Bad Path',
                'local_mount',
                '/mnt/acervo-archivos',
                ['base_path_env' => 'ARCHIVE_LOCAL_BASE_PATH']
            );
            self::fail('Debe rechazar rutas absolutas del SO en base_uri.');
        } catch (InvalidArgumentException) {
            // Esperado
        }

        $this->expectException(InvalidArgumentException::class);
        $this->adminRepo->listAuditoriaEventos(10, 0, null, null, 'DROP TABLE usuarios');
    }

    public function testBoundary1IdempotentGradeResyncDoesNotDuplicateHistoryRow(): void
    {
        $this->seedSingleEnrollment('V-28456789', 'INF-4214', '2026-I');
        $lmsId = $this->lookupSourceId('ext_lms');

        $l1 = $this->ingestionRepo->beginBatch('bbbbbbbb-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v2', 1);
        $dto1 = $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', 8, 78.5, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO);
        $res1 = $this->ingestionRepo->upsertCalificacion($l1, $lmsId, 'ext_lms', $dto1, ['score' => 15.7]);

        // Mismo contenido con orden de llaves distinto en PHP
        $reversedDetail = array_reverse($dto1->detalleEvaluacionJson, true);
        $dto2 = new CalificacionDto(
            $dto1->cedula,
            $dto1->asignaturaCodigo,
            $dto1->periodoCodigo,
            $dto1->notaDefinitiva,
            $dto1->notaPorcentual,
            $dto1->tipoResultado,
            $dto1->escalaOrigen,
            $dto1->estadoAprobacion,
            $dto1->porcentajeAsistencia,
            $reversedDetail
        );
        $l2 = $this->ingestionRepo->beginBatch('bbbbbbbb-1111-4111-8111-111111111112', $lmsId, 'ext_lms-v2', 1);
        $res2 = $this->ingestionRepo->upsertCalificacion($l2, $lmsId, 'ext_lms', $dto2, ['score' => 15.7]);

        self::assertSame($res1['calificacion_id'], $res2['calificacion_id']);
        self::assertSame(1, $res2['version_actual']);
        self::assertFalse($res2['history_recorded']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calificacion_historial')->fetchColumn());
    }

    public function testBoundary2MultipleRectificationsIncrementHistoryVersionsAndRollbackOnFailure(): void
    {
        $this->seedSingleEnrollment('V-28456789', 'INF-4214', '2026-I');
        $lmsId = $this->lookupSourceId('ext_lms');

        $l1 = $this->ingestionRepo->beginBatch('cccccccc-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v1', 1);
        $this->ingestionRepo->upsertCalificacion($l1, $lmsId, 'ext_lms', $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', null, 48.0, TipoResultado::OB, EstadoAprobacion::OBSERVACION_OB, EscalaOrigen::OBSERVACION), ['v' => 1]);

        $l2 = $this->ingestionRepo->beginBatch('cccccccc-1111-4111-8111-111111111112', $lmsId, 'ext_lms-v1', 1);
        $this->ingestionRepo->upsertCalificacion($l2, $lmsId, 'ext_lms', $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', 6, 58.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO), ['v' => 2], [], 'Cierre OB -> 6');

        $l3 = $this->ingestionRepo->beginBatch('cccccccc-1111-4111-8111-111111111113', $lmsId, 'ext_lms-v1', 1);
        $res3 = $this->ingestionRepo->upsertCalificacion($l3, $lmsId, 'ext_lms', $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', 9, 88.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO), ['v' => 3], [], 'Recorrección -> 9');

        self::assertSame(3, $res3['version_actual']);
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM calificacion_historial')->fetchColumn());

        // Simular fallo dentro de transacción externa: debe revertir todo atomicamente
        $this->pdo->beginTransaction();
        try {
            $l4 = $this->ingestionRepo->beginBatch('cccccccc-1111-4111-8111-111111111114', $lmsId, 'ext_lms-v1', 1);
            $this->ingestionRepo->upsertCalificacion($l4, $lmsId, 'ext_lms', $this->makeCalificacionDto('V-28456789', 'INF-4214', '2026-I', 10, 96.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO), ['v' => 4]);
            throw new RuntimeException('Fallo simulado antes de commit');
        } catch (RuntimeException) {
            $this->pdo->rollBack();
        }

        self::assertSame(3, (int) $this->pdo->query('SELECT version_actual FROM calificaciones')->fetchColumn());
        self::assertSame(9, (int) $this->pdo->query('SELECT nota_definitiva FROM calificaciones')->fetchColumn());
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM calificacion_historial')->fetchColumn());
    }

    public function testBoundary3AllErrorsBatchMarksLoteAsFallidoWithEmptyRawObjectGuard(): void
    {
        $lmsId = $this->lookupSourceId('ext_lms');
        $loteId = $this->ingestionRepo->beginBatch('dddddddd-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v1', 2);

        $summary = $this->ingestionRepo->processBatchItems(
            $loteId,
            'ext_lms-v1',
            'calificacion',
            [
                ['clave_natural' => 'unknown-1', 'raw' => []],
                ['clave_natural' => 'unknown-2', 'raw' => ['broken' => true]],
            ],
            static function (): string {
                throw AdaptationException::missingRequiredFields('ext_lms-v1', ['student_dni'], []);
            }
        );

        self::assertSame('fallido', $summary['estado_lote']);
        self::assertSame(0, $summary['total_integrados']);
        self::assertSame(2, $summary['total_errores']);
        $firstRaw = (string) $this->pdo->query("SELECT payload_raw_json FROM ingesta_eventos WHERE clave_natural = 'unknown-1'")->fetchColumn();
        self::assertSame('{}', $firstRaw);
    }

    private function seedSingleEnrollment(string $cedula, string $asignaturaCodigo, string $periodoCodigo): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $registroId = $this->lookupSourceId('ext_registro');

        $lAdm = $this->ingestionRepo->beginBatch('eeeeeeee-1111-4111-8111-' . substr(md5($cedula), 0, 12), $admisionId, 'ext_admision-v1', 1);
        $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeEstudianteDto($cedula, 'María', 'Rondón'), ['dni' => $cedula]);

        $lReg = $this->ingestionRepo->beginBatch('ffffffff-1111-4111-8111-' . substr(md5($cedula . $asignaturaCodigo), 0, 12), $registroId, 'ext_registro-v1', 1);
        $this->ingestionRepo->upsertInscripcion(
            $lReg,
            $registroId,
            'ext_registro',
            new InscripcionDto($cedula, $asignaturaCodigo, $periodoCodigo, '01', 1, 'presencial', 'inscrito', '2026-03-16'),
            ['dni' => $cedula]
        );
    }

    private function makeEstudianteDto(
        string $cedula,
        string $nombres,
        string $apellidos,
        EstatusCace $status = EstatusCace::ACTIVO
    ): EstudianteDto {
        return new EstudianteDto(
            cedula: $cedula,
            nombres: $nombres,
            apellidos: $apellidos,
            emailInstitucional: strtolower($cedula) . '@uneg.edu.ve',
            sede: SedeUneg::PUERTO_ORDAZ,
            proyectoCarrera: 'Ingeniería en Informática',
            nivelEstudio: NivelEstudio::PREGRADO_PROFESIONAL,
            tipoAlumno: TipoAlumno::REGULAR,
            cohorte: 2024,
            estadoAcademico: $status,
            perfilJson: ['schema_version' => '1.0', 'fuente_version' => 'ext_admision-v1', 'ext' => []],
            fuenteVersion: 'ext_admision-v1',
        );
    }

    private function makeCalificacionDto(
        string $cedula,
        string $asignaturaCodigo,
        string $periodoCodigo,
        ?int $notaDefinitiva,
        ?float $notaPorcentual,
        TipoResultado $tipoResultado,
        EstadoAprobacion $estadoAprobacion,
        EscalaOrigen $escalaOrigen = EscalaOrigen::ESCALA_0_100
    ): CalificacionDto {
        return new CalificacionDto(
            cedula: $cedula,
            asignaturaCodigo: $asignaturaCodigo,
            periodoCodigo: $periodoCodigo,
            notaDefinitiva: $notaDefinitiva,
            notaPorcentual: $notaPorcentual,
            tipoResultado: $tipoResultado,
            escalaOrigen: $escalaOrigen,
            estadoAprobacion: $estadoAprobacion,
            porcentajeAsistencia: 90.0,
            detalleEvaluacionJson: [
                'schema_version' => '1.0',
                'fuente_version' => 'ext_lms-v2',
                'escala_origen' => $escalaOrigen->value,
                'tipo_resultado' => $tipoResultado->value,
                'nota_original' => $notaPorcentual ?? 0.0,
                'modalidad_evaluacion' => 'presencial',
                'competencias' => ['modelado-json', 'sql-avanzado'],
                'evaluaciones' => [
                    [
                        'momento' => 'integrador',
                        'instrumento' => 'hetero_evaluacion',
                        'tipo' => 'proyecto',
                        'titulo' => 'Proyecto Integrador',
                        'nota_porcentaje' => $notaPorcentual ?? 48.0,
                        'ponderacion' => 0.25,
                    ],
                ],
                'ext' => [],
            ],
        );
    }
}
