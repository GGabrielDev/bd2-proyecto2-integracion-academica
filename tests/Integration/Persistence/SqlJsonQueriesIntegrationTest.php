<?php

declare(strict_types=1);

namespace Tests\Integration\Persistence;

use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\CalificacionDto;
use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\EstatusCace;
use App\Domain\Model\EstudianteDto;
use App\Domain\Model\InscripcionDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\SedeUneg;
use App\Domain\Model\TipoAlumno;
use App\Domain\Model\TipoResultado;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Infrastructure\Persistence\PdoAcademicQueryRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use InvalidArgumentException;

/**
 * 10 TDD integration tests (6V / 0I / 4L) verifying the 6 UNEG SQL+JSON queries
 * and EXPLAIN FORMAT=JSON index usage assertions on real MySQL 8.4 LTS.
 */
final class SqlJsonQueriesIntegrationTest extends MysqlIntegrationTestCase
{
    private PdoAcademicQueryRepository $queryRepo;
    private PdoIngestionRepository $ingestionRepo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->queryRepo = new PdoAcademicQueryRepository($this->pdo);
        $this->ingestionRepo = new PdoIngestionRepository($this->pdo, new SourceOfTruthPolicy());
    }

    public function testValid1Consulta1KardexAndArt34IndexUsesUqEstudiantesCedula(): void
    {
        $this->seedStudentWithEnrollments('V-28456789', [
            ['asig' => 'INF-4214', 'nota' => 8, 'pct' => 78.5, 'tipo' => TipoResultado::NUMERICA, 'estado' => EstadoAprobacion::APROBADO],  // 4 UC * 8 = 32
            ['asig' => 'MAT-1113', 'nota' => 4, 'pct' => 40.0, 'tipo' => TipoResultado::NUMERICA, 'estado' => EstadoAprobacion::REPROBADO], // 3 UC * 4 = 12 (incluida Art. 34!)
            ['asig' => 'INF-4215', 'nota' => null, 'pct' => 48.0, 'tipo' => TipoResultado::OB, 'estado' => EstadoAprobacion::OBSERVACION_OB], // OB excluida
            ['asig' => 'DHU-0001', 'nota' => null, 'pct' => null, 'tipo' => TipoResultado::A, 'estado' => EstadoAprobacion::APROBADO], // 0 UC excluida
        ]);

        $kardex = $this->queryRepo->findKardexByCedula('V-28456789');

        self::assertNotNull($kardex);
        self::assertSame('V-28456789', $kardex['estudiante']['cedula']);
        self::assertCount(4, $kardex['registros']);
        // Art. 34: (8*4 + 4*3) / (4 + 3) = 44 / 7 = 6.29
        self::assertEqualsWithDelta(6.29, $kardex['resumen']['indice_academico_art34'], 0.01);

        $explain = $this->queryRepo->explainLastQuery();
        $eTable = $this->findExplainTable($explain, 'e');
        self::assertNotNull($eTable);
        self::assertSame('uq_estudiantes_cedula', $eTable['key'] ?? null);
        self::assertSame('const', $eTable['access_type'] ?? null);
    }

    public function testValid2Consulta2BeneficiosUsesVirtualIndexIdxEstudiantesBeneficio(): void
    {
        // Sembrar 16 estudiantes en distintas sedes/beneficios para asegurar selectividad del optimizador MySQL 8.4
        $admisionId = $this->lookupSourceId('ext_admision');
        $bienestarId = $this->lookupSourceId('ext_bienestar');
        $lAdm = $this->ingestionRepo->beginBatch('10101010-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 16);
        $lBien = $this->ingestionRepo->beginBatch('10101010-1111-4111-8111-111111111112', $bienestarId, 'ext_bienestar-v1', 10);

        for ($i = 1; $i <= 16; $i++) {
            $cedula = sprintf('V-280001%02d', $i);
            $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeStudent($cedula, 'Puerto Ordaz'), ['i' => $i]);
            if ($i <= 2) {
                $this->ingestionRepo->enrichBeneficioSocioeconomico($lBien, 'ext_bienestar', new BeneficioSocioeconomicoDto($cedula, 'beca_excelencia', '2026-I', 100.0, 0, true, 'ext_bienestar-v1'), ['i' => $i]);
            } elseif ($i <= 10) {
                $this->ingestionRepo->enrichBeneficioSocioeconomico($lBien, 'ext_bienestar', new BeneficioSocioeconomicoDto($cedula, 'beca_basica', '2026-I', 50.0, 0, true, 'ext_bienestar-v1'), ['i' => $i]);
            }
        }

        $this->refreshOptimizerStats();

        $rows = $this->queryRepo->findEstudiantesByBeneficio('beca_excelencia', 'Puerto Ordaz');
        self::assertCount(2, $rows);
        self::assertSame('beca_excelencia', $rows[0]['tipo_beneficio']);

        $explain = $this->queryRepo->explainLastQuery();
        $eTable = $this->findExplainTable($explain, 'e');
        self::assertNotNull($eTable);
        self::assertSame('idx_estudiantes_beneficio', $eTable['key'] ?? null);
        self::assertNotSame('ALL', $eTable['access_type'] ?? null);
    }

    public function testValid3Consulta3CompetenciasMemberOfUsesMultivaluedIndexIdxCalifCompetencias(): void
    {
        // Sembrar 16 calificaciones con competencias distintas y solo 2 con 'modelado-json'
        $admisionId = $this->lookupSourceId('ext_admision');
        $registroId = $this->lookupSourceId('ext_registro');
        $lmsId = $this->lookupSourceId('ext_lms');

        $lAdm = $this->ingestionRepo->beginBatch('20202020-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 16);
        $lReg = $this->ingestionRepo->beginBatch('20202020-1111-4111-8111-111111111112', $registroId, 'ext_registro-v1', 16);
        $lLms = $this->ingestionRepo->beginBatch('20202020-1111-4111-8111-111111111113', $lmsId, 'ext_lms-v2', 16);

        for ($i = 1; $i <= 16; $i++) {
            $cedula = sprintf('V-281001%02d', $i);
            $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeStudent($cedula), ['i' => $i]);
            $this->ingestionRepo->upsertInscripcion($lReg, $registroId, 'ext_registro', new InscripcionDto($cedula, 'INF-4214', '2026-I', '01', 1, 'presencial', 'inscrito', '2026-03-16'), ['i' => $i]);

            $comps = $i <= 2 ? ['modelado-json', 'sql-avanzado'] : ['gestion-proyectos-' . $i];
            $this->ingestionRepo->upsertCalificacion(
                $lLms,
                $lmsId,
                'ext_lms',
                $this->makeGrade($cedula, 'INF-4214', '2026-I', 8, 80.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO, $comps),
                ['i' => $i]
            );
        }

        $this->refreshOptimizerStats();

        $rows = $this->queryRepo->findCalificacionesByCompetencia('2026-I', 'modelado-json', 'presencial');
        self::assertCount(2, $rows);

        $explain = $this->queryRepo->explainLastQuery();
        $cTable = $this->findExplainTable($explain, 'c');
        self::assertNotNull($cTable);
        self::assertSame('idx_calif_competencias', $cTable['key'] ?? null);
        self::assertNotSame('ALL', $cTable['access_type'] ?? null);
    }

    public function testValid4Consulta4CatalogoFulltextUsesFtxAsignaturasTexto(): void
    {
        $rows = $this->queryRepo->searchCatalogoUnidadesCurriculares('MySQL');
        self::assertNotEmpty($rows);
        self::assertSame('INF-4214', $rows[0]['asignatura_codigo']);
        self::assertGreaterThan(0.0, (float) $rows[0]['relevancia']);

        $explain = $this->queryRepo->explainLastQuery();
        $aTable = $this->findExplainTable($explain, 'a');
        self::assertNotNull($aTable);
        self::assertSame('ftx_asignaturas_texto', $aTable['key'] ?? null);
        self::assertSame('fulltext', $aTable['access_type'] ?? null);
    }

    public function testValid5Consulta5JsonTableAggregatedPerformanceReturnsNoNominalData(): void
    {
        $this->seedStudentWithEnrollments('V-28456789', [
            ['asig' => 'INF-4214', 'nota' => 8, 'pct' => 80.0, 'tipo' => TipoResultado::NUMERICA, 'estado' => EstadoAprobacion::APROBADO],
        ]);
        $this->seedStudentWithEnrollments('V-28456790', [
            ['asig' => 'INF-4214', 'nota' => 9, 'pct' => 90.0, 'tipo' => TipoResultado::NUMERICA, 'estado' => EstadoAprobacion::APROBADO],
        ]);

        $stats = $this->queryRepo->getRendimientoEvaluacionesAgregado('2026-I');
        self::assertNotEmpty($stats);
        self::assertSame('INF-4214', $stats[0]['asignatura_codigo']);
        self::assertSame(2, (int) $stats[0]['total_registros']);
        self::assertEqualsWithDelta(85.0, (float) $stats[0]['promedio_porcentual_componente'], 0.01);
        self::assertArrayNotHasKey('cedula', $stats[0]);
        self::assertArrayNotHasKey('nombres', $stats[0]);
        self::assertArrayNotHasKey('apellidos', $stats[0]);

        $explain = $this->queryRepo->explainLastQuery();
        self::assertArrayHasKey('query_block', $explain);
    }

    public function testValid6Consulta6OperationalIngestionReportAggregatesEventsAndErrors(): void
    {
        $lmsId = $this->lookupSourceId('ext_lms');
        $loteId = $this->ingestionRepo->beginBatch('30303030-1111-4111-8111-111111111111', $lmsId, 'ext_lms-v1', 2);
        $this->ingestionRepo->recordEvent($loteId, 'calificacion', 'V-1|INF-4214|2026-I', 'ext_lms-v1', 'error_adaptacion', 'missing_required_field', ['renamed' => 1], ['missing' => ['score_pct']]);
        $this->ingestionRepo->recordEvent($loteId, 'calificacion', 'V-2|INF-4214|2026-I', 'ext_lms-v1', 'dependencia_faltante', 'dependencia_faltante', ['student_dni' => 'V-2'], ['missing' => 'inscripcion']);

        $report = $this->queryRepo->getReporteOperativoIngesta('2020-01-01 00:00:00', 'ext_lms');
        self::assertCount(2, $report);
        self::assertSame('ext_lms', $report[0]['sistema_fuente']);

        $explain = $this->queryRepo->explainLastQuery();
        self::assertArrayHasKey('query_block', $explain);
    }

    public function testBoundary1Consulta1KardexWithPeriodoFilterAndZeroEnrollmentsStudent(): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $registroId = $this->lookupSourceId('ext_registro');
        $lmsId = $this->lookupSourceId('ext_lms');

        $lAdm = $this->ingestionRepo->beginBatch('40404040-1111-4111-8111-111111111111', $admisionId, 'ext_admision-v1', 2);
        $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeStudent('V-28999000'), ['dni' => 'V-28999000']);
        $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeStudent('V-28999001'), ['dni' => 'V-28999001']);

        // Estudiante con inscripciones en dos lapsos distintos (2026-I y CIVA-2026)
        $lReg = $this->ingestionRepo->beginBatch('40404040-1111-4111-8111-111111111112', $registroId, 'ext_registro-v1', 2);
        $this->ingestionRepo->upsertInscripcion($lReg, $registroId, 'ext_registro', new InscripcionDto('V-28999001', 'INF-4214', '2026-I', '01', 1, 'presencial', 'inscrito', '2026-03-16'), ['p' => '2026-I']);
        $this->ingestionRepo->upsertInscripcion($lReg, $registroId, 'ext_registro', new InscripcionDto('V-28999001', 'MAT-1113', 'CIVA-2026', '01', 1, 'presencial', 'inscrito', '2026-07-20'), ['p' => 'CIVA-2026']);

        $lLms = $this->ingestionRepo->beginBatch('40404040-1111-4111-8111-111111111113', $lmsId, 'ext_lms-v2', 2);
        $this->ingestionRepo->upsertCalificacion($lLms, $lmsId, 'ext_lms', $this->makeGrade('V-28999001', 'INF-4214', '2026-I', 9, 88.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO, ['modelado-json']), ['p' => '2026-I']);
        $this->ingestionRepo->upsertCalificacion($lLms, $lmsId, 'ext_lms', $this->makeGrade('V-28999001', 'MAT-1113', 'CIVA-2026', 6, 58.0, TipoResultado::NUMERICA, EstadoAprobacion::APROBADO, ['calculo']), ['p' => 'CIVA-2026']);

        $kardexPeriodo = $this->queryRepo->findKardexByCedula('V-28999001', '2026-I');
        self::assertNotNull($kardexPeriodo);
        self::assertCount(1, $kardexPeriodo['registros']);
        self::assertSame('2026-I', $kardexPeriodo['registros'][0]['periodo_codigo']);
        self::assertEqualsWithDelta(9.0, $kardexPeriodo['resumen']['indice_academico_art34'], 0.01);

        $kardexSinRegistrosEnPeriodo = $this->queryRepo->findKardexByCedula('V-28999001', '2026-T1');
        self::assertNotNull($kardexSinRegistrosEnPeriodo);
        self::assertSame([], $kardexSinRegistrosEnPeriodo['registros']);
        self::assertNull($kardexSinRegistrosEnPeriodo['resumen']['indice_academico_art34']);

        $emptyKardex = $this->queryRepo->findKardexByCedula('V-28999000');
        self::assertNotNull($emptyKardex);
        self::assertSame([], $emptyKardex['registros']);
        self::assertNull($emptyKardex['resumen']['indice_academico_art34']);

        $missingKardex = $this->queryRepo->findKardexByCedula('V-00000000');
        self::assertNull($missingKardex);
    }

    public function testBoundary2Consulta4CatalogoFulltextEmptyTermPaginationAndSqliSafety(): void
    {
        $all = $this->queryRepo->searchCatalogoUnidadesCurriculares('', 'taller_desarrollo_humano', true, 10, 0, 'codigo_asc');
        self::assertCount(2, $all);
        self::assertSame('DHU-0001', $all[0]['asignatura_codigo']);

        $sqliPayload = $this->loadJsonFixture('hostile/sqli-filter-payloads.json');
        $hostileTerm = (string) $sqliPayload['search_termino_params'][0];
        $safeResult = $this->queryRepo->searchCatalogoUnidadesCurriculares($hostileTerm);
        self::assertSame([], $safeResult);

        $this->expectException(InvalidArgumentException::class);
        $this->queryRepo->searchCatalogoUnidadesCurriculares('', null, true, 10, 0, (string) $sqliPayload['order_by_params'][0]);
    }

    public function testBoundary3Consulta2And3WhitelistsRejectInvalidFilters(): void
    {
        try {
            $this->queryRepo->findEstudiantesByBeneficio('beca_excelencia', 'Sede Inventada; --');
            self::fail('Debe rechazar sede fuera de lista blanca.');
        } catch (InvalidArgumentException) {
            // Esperado
        }

        try {
            $this->queryRepo->findCalificacionesByCompetencia('2026-I', 'modelado-json', 'modalidad_invalida');
            self::fail('Debe rechazar modalidad fuera de lista blanca.');
        } catch (InvalidArgumentException) {
            // Esperado
        }

        $this->expectException(InvalidArgumentException::class);
        $this->queryRepo->findCalificacionesByCompetencia('2026-I', 'modelado-json', null, 10, 0, 'nota_definitiva DESC; --');
    }

    public function testBoundary4Consulta5JsonTableHandlesVariableEvaluationsAndMomentoFilter(): void
    {
        $this->seedStudentWithEnrollments('V-28456789', [
            ['asig' => 'INF-4214', 'nota' => 8, 'pct' => 78.0, 'tipo' => TipoResultado::NUMERICA, 'estado' => EstadoAprobacion::APROBADO],
        ]);

        $filtered = $this->queryRepo->getRendimientoEvaluacionesAgregado('2026-I', 'INF-4214', 'integrador');
        self::assertCount(1, $filtered);
        self::assertSame('integrador', $filtered[0]['momento']);

        $this->expectException(InvalidArgumentException::class);
        $this->queryRepo->getRendimientoEvaluacionesAgregado('2026-I', null, 'momento_invalido');
    }

    /**
     * @param list<array{asig: string, nota: ?int, pct: ?float, tipo: TipoResultado, estado: EstadoAprobacion}> $entries
     */
    private function seedStudentWithEnrollments(string $cedula, array $entries): void
    {
        $admisionId = $this->lookupSourceId('ext_admision');
        $registroId = $this->lookupSourceId('ext_registro');
        $lmsId = $this->lookupSourceId('ext_lms');

        $lAdm = $this->ingestionRepo->beginBatch('50505050-1111-4111-8111-' . substr(md5($cedula), 0, 12), $admisionId, 'ext_admision-v1', 1);
        $this->ingestionRepo->upsertEstudiante($lAdm, $admisionId, 'ext_admision', $this->makeStudent($cedula), ['dni' => $cedula]);

        $lReg = $this->ingestionRepo->beginBatch('60606060-1111-4111-8111-' . substr(md5($cedula), 0, 12), $registroId, 'ext_registro-v1', count($entries));
        $lLms = $this->ingestionRepo->beginBatch('70707070-1111-4111-8111-' . substr(md5($cedula), 0, 12), $lmsId, 'ext_lms-v2', count($entries));

        foreach ($entries as $entry) {
            $this->ingestionRepo->upsertInscripcion(
                $lReg,
                $registroId,
                'ext_registro',
                new InscripcionDto($cedula, $entry['asig'], '2026-I', '01', 1, 'presencial', 'inscrito', '2026-03-16'),
                ['asig' => $entry['asig']]
            );

            $escala = match ($entry['tipo']) {
                TipoResultado::OB => EscalaOrigen::OBSERVACION,
                TipoResultado::A, TipoResultado::NA => EscalaOrigen::CUALITATIVA_TALLER,
                default => EscalaOrigen::ESCALA_0_100,
            };

            $this->ingestionRepo->upsertCalificacion(
                $lLms,
                $lmsId,
                'ext_lms',
                $this->makeGrade($cedula, $entry['asig'], '2026-I', $entry['nota'], $entry['pct'], $entry['tipo'], $entry['estado'], ['modelado-json'], $escala),
                ['asig' => $entry['asig']]
            );
        }
    }

    private function makeStudent(string $cedula, string $sede = 'Puerto Ordaz'): EstudianteDto
    {
        return new EstudianteDto(
            cedula: $cedula,
            nombres: 'Estudiante',
            apellidos: 'Prueba ' . $cedula,
            emailInstitucional: strtolower($cedula) . '@uneg.edu.ve',
            sede: SedeUneg::from($sede),
            proyectoCarrera: 'Ingeniería en Informática',
            nivelEstudio: NivelEstudio::PREGRADO_PROFESIONAL,
            tipoAlumno: TipoAlumno::REGULAR,
            cohorte: 2024,
            estadoAcademico: EstatusCace::ACTIVO,
            perfilJson: ['schema_version' => '1.0', 'fuente_version' => 'ext_admision-v1', 'ext' => []],
            fuenteVersion: 'ext_admision-v1',
        );
    }

    /**
     * @param list<string> $competencias
     */
    private function makeGrade(
        string $cedula,
        string $asig,
        string $periodo,
        ?int $nota,
        ?float $pct,
        TipoResultado $tipo,
        EstadoAprobacion $estado,
        array $competencias,
        EscalaOrigen $escala = EscalaOrigen::ESCALA_0_100
    ): CalificacionDto {
        return new CalificacionDto(
            cedula: $cedula,
            asignaturaCodigo: $asig,
            periodoCodigo: $periodo,
            notaDefinitiva: $nota,
            notaPorcentual: $pct,
            tipoResultado: $tipo,
            escalaOrigen: $escala,
            estadoAprobacion: $estado,
            porcentajeAsistencia: 90.0,
            detalleEvaluacionJson: [
                'schema_version' => '1.0',
                'fuente_version' => 'ext_lms-v2',
                'escala_origen' => $escala->value,
                'tipo_resultado' => $tipo->value,
                'nota_original' => $pct ?? 0.0,
                'modalidad_evaluacion' => 'presencial',
                'competencias' => $competencias,
                'evaluaciones' => [
                    [
                        'momento' => 'integrador',
                        'instrumento' => 'hetero_evaluacion',
                        'tipo' => 'proyecto',
                        'titulo' => 'Proyecto Integrador',
                        'nota_porcentaje' => $pct ?? 50.0,
                        'ponderacion' => 0.25,
                    ],
                ],
                'ext' => [],
            ],
        );
    }
}
