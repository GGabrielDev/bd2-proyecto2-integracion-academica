<?php

declare(strict_types=1);

namespace Tests\Integration\Persistence;

use App\Domain\Model\EstatusCace;
use PDOException;

/**
 * 8 TDD integration tests (3V / 4I / 1L) verifying UNEG MySQL 8.4 DDL and CHECK/UNIQUE/FK constraints.
 */
final class SchemaConstraintsIntegrationTest extends MysqlIntegrationTestCase
{
    public function testValid1EstudiantesAcceptsAll10OfficialCaceStatuses(): void
    {
        $fuenteId = $this->lookupSourceId('ext_admision');
        $stmt = $this->pdo->prepare(
            'INSERT INTO estudiantes (
                cedula, nombres, apellidos, email_institucional, sede, proyecto_carrera,
                nivel_estudio, tipo_alumno, cohorte, estado_academico, perfil_json, fuente_maestra_id
            ) VALUES (
                :cedula, :nombres, :apellidos, :email, :sede, :carrera,
                :nivel, :tipo, :cohorte, :estado, :perfil, :fuente_id
            )'
        );

        foreach (EstatusCace::cases() as $index => $status) {
            $num = 28000000 + $index;
            $stmt->execute([
                ':cedula' => 'V-' . $num,
                ':nombres' => 'Estudiante ' . $index,
                ':apellidos' => 'UNEG Prueba',
                ':email' => sprintf('est%d@uneg.edu.ve', $index),
                ':sede' => 'Puerto Ordaz',
                ':carrera' => 'Ingeniería en Informática',
                ':nivel' => 'pregrado_profesional',
                ':tipo' => 'regular',
                ':cohorte' => 2024,
                ':estado' => $status->value,
                ':perfil' => json_encode(['schema_version' => '1.0', 'fuente_version' => 'ext_admision-v1'], JSON_THROW_ON_ERROR),
                ':fuente_id' => $fuenteId,
            ]);
        }

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM estudiantes')->fetchColumn();
        self::assertSame(10, $count);
    }

    public function testValid2AsignaturasAllowsZeroCreditHumanDevelopmentWorkshop(): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO asignaturas (codigo, nombre, descripcion, tipo_unidad, creditos, area_conocimiento, departamento, activa)
             VALUES (:codigo, :nombre, :desc, :tipo, :creditos, :area, :depto, 1)'
        );
        $stmt->execute([
            ':codigo' => 'DHU-0099',
            ':nombre' => 'Taller de Liderazgo Universitario',
            ':desc' => 'Taller formativo 0 UC Art. 31',
            ':tipo' => 'taller_desarrollo_humano',
            ':creditos' => 0,
            ':area' => 'Desarrollo Humano',
            ':depto' => 'Formación General',
        ]);

        $credits = (int) $this->pdo->query("SELECT creditos FROM asignaturas WHERE codigo = 'DHU-0099'")->fetchColumn();
        self::assertSame(0, $credits);
    }

    public function testValid3CalificacionesAcceptsValidNumericAndSpecialOutcomes(): void
    {
        $estudianteId = $this->insertSampleStudent('V-28111222', 'v28111222@uneg.edu.ve');
        $inscripcionNum = $this->insertSampleEnrollment($estudianteId, 'INF-4214', '2026-I');
        $inscripcionOb = $this->insertSampleEnrollment($estudianteId, 'INF-4215', '2026-I');
        $inscripcionTaller = $this->insertSampleEnrollment($estudianteId, 'DHU-0001', '2026-I');

        $stmt = $this->pdo->prepare(
            'INSERT INTO calificaciones (
                inscripcion_id, nota_definitiva, nota_porcentual, tipo_resultado,
                escala_origen, estado_aprobacion, porcentaje_asistencia, detalle_evaluacion_json
            ) VALUES (
                :inscripcion_id, :nota, :pct, :tipo, :escala, :estado, :asistencia, :detalle
            )'
        );

        $baseDetail = [
            'schema_version' => '1.0',
            'fuente_version' => 'ext_lms-v2',
            'escala_origen' => '0-20',
            'modalidad_evaluacion' => 'presencial',
            'competencias' => ['modelado-json'],
            'evaluaciones' => [['momento' => 'integrador', 'instrumento' => 'hetero_evaluacion', 'tipo' => 'proyecto', 'titulo' => 'Final', 'nota_porcentaje' => 80.0]],
        ];

        $stmt->execute([
            ':inscripcion_id' => $inscripcionNum,
            ':nota' => 8,
            ':pct' => 78.50,
            ':tipo' => 'numerica',
            ':escala' => '0-20',
            ':estado' => 'aprobado',
            ':asistencia' => 92.50,
            ':detalle' => json_encode($baseDetail, JSON_THROW_ON_ERROR),
        ]);

        $stmt->execute([
            ':inscripcion_id' => $inscripcionOb,
            ':nota' => null,
            ':pct' => 48.00,
            ':tipo' => 'OB',
            ':escala' => 'observacion',
            ':estado' => 'observacion_ob',
            ':asistencia' => 85.00,
            ':detalle' => json_encode(array_merge($baseDetail, ['escala_origen' => 'observacion']), JSON_THROW_ON_ERROR),
        ]);

        $stmt->execute([
            ':inscripcion_id' => $inscripcionTaller,
            ':nota' => null,
            ':pct' => null,
            ':tipo' => 'A',
            ':escala' => 'cualitativa_taller',
            ':estado' => 'aprobado',
            ':asistencia' => 100.00,
            ':detalle' => json_encode(array_merge($baseDetail, ['escala_origen' => 'cualitativa_taller']), JSON_THROW_ON_ERROR),
        ]);

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn();
        self::assertSame(3, $count);
    }

    public function testInvalid1EstudiantesRejectsDuplicateCedulaConstraint(): void
    {
        $this->insertSampleStudent('V-28456789', 'uno@uneg.edu.ve');

        $this->expectException(PDOException::class);
        $this->insertSampleStudent('V-28456789', 'dos@uneg.edu.ve');
    }

    public function testInvalid2AsignaturasRejectsInvalidCreditsForWorkshopAndRegularCourses(): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO asignaturas (codigo, nombre, descripcion, tipo_unidad, creditos, area_conocimiento, departamento, activa)
             VALUES (:codigo, :nombre, :desc, :tipo, :creditos, :area, :depto, 1)'
        );

        try {
            $stmt->execute([
                ':codigo' => 'DHU-BAD1',
                ':nombre' => 'Taller Inválido',
                ':desc' => 'Taller con créditos > 0',
                ':tipo' => 'taller_desarrollo_humano',
                ':creditos' => 2,
                ':area' => 'Desarrollo Humano',
                ':depto' => 'Formación General',
            ]);
            self::fail('Se esperaba rechazo por chk_asignaturas_creditos en taller con créditos > 0.');
        } catch (PDOException) {
            // Esperado
        }

        $this->expectException(PDOException::class);
        $stmt->execute([
            ':codigo' => 'INF-BAD0',
            ':nombre' => 'Regular Sin Créditos',
            ':desc' => 'Regular con 0 UC',
            ':tipo' => 'regular',
            ':creditos' => 0,
            ':area' => 'Informática',
            ':depto' => 'Ciencia y Tecnología',
        ]);
    }

    public function testInvalid3CalificacionesRejectsInvalidNotaRangeAndOutcomeCoherence(): void
    {
        $estudianteId = $this->insertSampleStudent('V-28333444', 'v28333444@uneg.edu.ve');
        $inscripcionId = $this->insertSampleEnrollment($estudianteId, 'INF-4214', '2026-I');

        $detail = json_encode([
            'schema_version' => '1.0',
            'modalidad_evaluacion' => 'presencial',
            'escala_origen' => '0-100',
            'competencias' => ['sql-avanzado'],
        ], JSON_THROW_ON_ERROR);

        $stmt = $this->pdo->prepare(
            'INSERT INTO calificaciones (
                inscripcion_id, nota_definitiva, tipo_resultado, escala_origen, estado_aprobacion, detalle_evaluacion_json
            ) VALUES (:inscripcion_id, :nota, :tipo, :escala, :estado, :detalle)'
        );

        try {
            $stmt->execute([
                ':inscripcion_id' => $inscripcionId,
                ':nota' => 11,
                ':tipo' => 'numerica',
                ':escala' => '0-100',
                ':estado' => 'aprobado',
                ':detalle' => $detail,
            ]);
            self::fail('Se esperaba rechazo por chk_calif_nota_rango (nota 11).');
        } catch (PDOException) {
            // Esperado
        }

        $this->expectException(PDOException::class);
        $stmt->execute([
            ':inscripcion_id' => $inscripcionId,
            ':nota' => 7,
            ':tipo' => 'OB',
            ':escala' => 'observacion',
            ':estado' => 'observacion_ob',
            ':detalle' => $detail,
        ]);
    }

    public function testInvalid4JsonCheckConstraintsRejectInvalidPerfilAndDetalleJson(): void
    {
        $fuenteId = $this->lookupSourceId('ext_admision');

        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO estudiantes (
                    cedula, nombres, apellidos, email_institucional, sede, proyecto_carrera,
                    nivel_estudio, tipo_alumno, cohorte, estado_academico, perfil_json, fuente_maestra_id
                ) VALUES (
                    :cedula, :nombres, :apellidos, :email, :sede, :carrera,
                    :nivel, :tipo, :cohorte, :estado, :perfil, :fuente_id
                )'
            );
            $stmt->execute([
                ':cedula' => 'V-28555666',
                ':nombres' => 'Sin',
                ':apellidos' => 'SchemaVersion',
                ':email' => 'sinver@uneg.edu.ve',
                ':sede' => 'Puerto Ordaz',
                ':carrera' => 'Ingeniería en Informática',
                ':nivel' => 'pregrado_profesional',
                ':tipo' => 'regular',
                ':cohorte' => 2024,
                ':estado' => 'activo',
                ':perfil' => json_encode(['fuente_version' => 'ext_admision-v1'], JSON_THROW_ON_ERROR),
                ':fuente_id' => $fuenteId,
            ]);
            self::fail('Se esperaba rechazo por chk_estudiantes_schema_ver.');
        } catch (PDOException) {
            // Esperado
        }

        $estudianteId = $this->insertSampleStudent('V-28555667', 'v28555667@uneg.edu.ve');
        $inscripcionId = $this->insertSampleEnrollment($estudianteId, 'INF-4214', '2026-I');

        $this->expectException(PDOException::class);
        $stmt = $this->pdo->prepare(
            'INSERT INTO calificaciones (
                inscripcion_id, nota_definitiva, tipo_resultado, escala_origen, estado_aprobacion, detalle_evaluacion_json
            ) VALUES (:inscripcion_id, 8, \'numerica\', \'0-100\', \'aprobado\', :detalle)'
        );
        $stmt->execute([
            ':inscripcion_id' => $inscripcionId,
            ':detalle' => json_encode([
                'schema_version' => '1.0',
                'competencias' => 'no-es-array',
            ], JSON_THROW_ON_ERROR),
        ]);
    }

    public function testBoundary1InscripcionesAttemptRangeAndUniqueNaturalKey(): void
    {
        $estudianteId = $this->insertSampleStudent('V-28777888', 'v28777888@uneg.edu.ve');
        $this->insertSampleEnrollment($estudianteId, 'INF-4214', '2026-I', 5);

        $savedAttempt = (int) $this->pdo->query(
            sprintf('SELECT intento_numero FROM inscripciones WHERE estudiante_id = %d', $estudianteId)
        )->fetchColumn();
        self::assertSame(5, $savedAttempt);

        try {
            $this->insertSampleEnrollment($estudianteId, 'INF-4214', '2026-I', 1);
            self::fail('Se esperaba rechazo por uq_inscripciones_natural.');
        } catch (PDOException) {
            // Esperado
        }

        $this->expectException(PDOException::class);
        $this->insertSampleEnrollment($estudianteId, 'INF-4215', '2026-I', 6);
    }

    private function insertSampleStudent(string $cedula, string $email): int
    {
        $fuenteId = $this->lookupSourceId('ext_admision');
        $stmt = $this->pdo->prepare(
            'INSERT INTO estudiantes (
                cedula, nombres, apellidos, email_institucional, sede, proyecto_carrera,
                nivel_estudio, tipo_alumno, cohorte, estado_academico, perfil_json, fuente_maestra_id
            ) VALUES (
                :cedula, \'Ana\', \'Pérez\', :email, \'Puerto Ordaz\', \'Ingeniería en Informática\',
                \'pregrado_profesional\', \'regular\', 2024, \'activo\', :perfil, :fuente_id
            )'
        );
        $stmt->execute([
            ':cedula' => $cedula,
            ':email' => $email,
            ':perfil' => json_encode(['schema_version' => '1.0', 'fuente_version' => 'ext_admision-v1'], JSON_THROW_ON_ERROR),
            ':fuente_id' => $fuenteId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertSampleEnrollment(int $estudianteId, string $asignaturaCodigo, string $periodoCodigo, int $intento = 1): int
    {
        $asignaturaId = (int) $this->pdo->query(
            sprintf("SELECT id FROM asignaturas WHERE codigo = '%s'", $asignaturaCodigo)
        )->fetchColumn();
        $periodoId = (int) $this->pdo->query(
            sprintf("SELECT id FROM periodos_academicos WHERE codigo = '%s'", $periodoCodigo)
        )->fetchColumn();

        $stmt = $this->pdo->prepare(
            'INSERT INTO inscripciones (
                estudiante_id, asignatura_id, periodo_id, seccion, intento_numero,
                modalidad_cursado, estado_inscripcion, fecha_inscripcion
            ) VALUES (
                :est, :asig, :per, \'01\', :intento, \'presencial\', \'inscrito\', \'2026-03-16\'
            )'
        );
        $stmt->execute([
            ':est' => $estudianteId,
            ':asig' => $asignaturaId,
            ':per' => $periodoId,
            ':intento' => $intento,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
