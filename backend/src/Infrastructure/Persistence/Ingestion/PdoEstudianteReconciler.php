<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Ingestion;

use App\Domain\Model\BeneficioSocioeconomicoDto;
use App\Domain\Model\EstudianteDto;
use App\Domain\Policy\SourceOfTruthPolicy;
use App\Infrastructure\Persistence\AbstractPdoRepository;
use PDO;

/**
 * Native PDO reconciler for UNEG student identity (ext_admision) and
 * partial socioeconomic benefit enrichment (ext_bienestar).
 */
final class PdoEstudianteReconciler extends AbstractPdoRepository
{
    public function __construct(
        PDO $pdo,
        private readonly SourceOfTruthPolicy $sourceOfTruthPolicy,
        private readonly PdoBatchEventStore $batchStore,
    ) {
        parent::__construct($pdo);
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, estudiante_id: ?int, evento_id: int}
     */
    public function upsertEstudiante(
        int $loteId,
        int $sistemaFuenteId,
        string $sourceCode,
        EstudianteDto $dto,
        array $rawPayload,
        array $warnings = [],
    ): array {
        if (!$this->sourceOfTruthPolicy->canModifyStudentIdentity($sourceCode)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $dto, $rawPayload): array {
                $eventoId = $this->batchStore->recordEvent(
                    loteId: $loteId,
                    entidadTipo: 'estudiante',
                    claveNatural: $dto->cedula,
                    versionContrato: $dto->fuenteVersion,
                    estado: 'omitido_precedencia',
                    motivoError: 'source_of_truth_conflict',
                    payloadRaw: $rawPayload,
                    errores: [
                        'source' => $sourceCode,
                        'authoritative_source' => $this->sourceOfTruthPolicy->authoritativeSourceFor(SourceOfTruthPolicy::DOMAIN_ESTUDIANTES)->value,
                        'domain' => SourceOfTruthPolicy::DOMAIN_ESTUDIANTES,
                    ],
                );
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'estudiantes', $dto->cedula, $dto->toArray());

                return ['status' => 'omitido_precedencia', 'estudiante_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use ($loteId, $sistemaFuenteId, $dto, $rawPayload, $warnings): array {
            $perfil = $this->normalizePerfilJson($dto);

            $this->prepareAndExecute(
                "INSERT INTO estudiantes (
                    cedula, nombres, apellidos, email_institucional, sede, proyecto_carrera,
                    nivel_estudio, tipo_alumno, cohorte, estado_academico, perfil_json, fuente_maestra_id
                ) VALUES (
                    :cedula, :nombres, :apellidos, :email_institucional, :sede, :proyecto_carrera,
                    :nivel_estudio, :tipo_alumno, :cohorte, :estado_academico, :perfil_json, :fuente_maestra_id
                ) AS new_est
                ON DUPLICATE KEY UPDATE
                    nombres = new_est.nombres,
                    apellidos = new_est.apellidos,
                    email_institucional = new_est.email_institucional,
                    sede = new_est.sede,
                    proyecto_carrera = new_est.proyecto_carrera,
                    nivel_estudio = new_est.nivel_estudio,
                    tipo_alumno = new_est.tipo_alumno,
                    cohorte = new_est.cohorte,
                    estado_academico = new_est.estado_academico,
                    perfil_json = CASE
                        WHEN JSON_EXTRACT(estudiantes.perfil_json, '$.beneficio_socioeconomico') IS NOT NULL
                         AND JSON_TYPE(JSON_EXTRACT(estudiantes.perfil_json, '$.beneficio_socioeconomico')) <> 'NULL'
                         AND (
                             JSON_EXTRACT(new_est.perfil_json, '$.beneficio_socioeconomico') IS NULL
                             OR JSON_TYPE(JSON_EXTRACT(new_est.perfil_json, '$.beneficio_socioeconomico')) = 'NULL'
                         )
                        THEN JSON_SET(new_est.perfil_json, '$.beneficio_socioeconomico', JSON_EXTRACT(estudiantes.perfil_json, '$.beneficio_socioeconomico'))
                        ELSE new_est.perfil_json
                    END,
                    fuente_maestra_id = new_est.fuente_maestra_id",
                [
                    'cedula' => $dto->cedula,
                    'nombres' => $dto->nombres,
                    'apellidos' => $dto->apellidos,
                    'email_institucional' => $dto->emailInstitucional,
                    'sede' => $dto->sede->value,
                    'proyecto_carrera' => $dto->proyectoCarrera,
                    'nivel_estudio' => $dto->nivelEstudio->value,
                    'tipo_alumno' => $dto->tipoAlumno->value,
                    'cohorte' => $dto->cohorte,
                    'estado_academico' => $dto->estadoAcademico->value,
                    'perfil_json' => $this->encodeJsonObject($perfil),
                    'fuente_maestra_id' => $sistemaFuenteId,
                ]
            );

            $estudianteId = $this->findEstudianteIdByCedula($dto->cedula);
            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->batchStore->recordEvent(
                loteId: $loteId,
                entidadTipo: 'estudiante',
                claveNatural: $dto->cedula,
                versionContrato: $dto->fuenteVersion,
                estado: $estadoEvento,
                motivoError: null,
                payloadRaw: $rawPayload,
                errores: $warnings !== [] ? ['warnings' => $warnings] : null,
            );

            return ['status' => $estadoEvento, 'estudiante_id' => $estudianteId, 'evento_id' => $eventoId];
        });
    }

    /**
     * @param array<string, mixed> $rawPayload
     * @param list<string> $warnings
     * @return array{status: string, estudiante_id: ?int, evento_id: int}
     */
    public function enrichBeneficioSocioeconomico(
        int $loteId,
        string $sourceCode,
        BeneficioSocioeconomicoDto $dto,
        array $rawPayload,
        array $warnings = [],
    ): array {
        if (!$this->sourceOfTruthPolicy->canModifyBenefit($sourceCode)) {
            return $this->runInTransaction(function () use ($loteId, $sourceCode, $dto, $rawPayload): array {
                $eventoId = $this->batchStore->recordEvent(
                    loteId: $loteId,
                    entidadTipo: 'beneficio_socioeconomico',
                    claveNatural: $dto->cedula,
                    versionContrato: $dto->fuente,
                    estado: 'omitido_precedencia',
                    motivoError: 'source_of_truth_conflict',
                    payloadRaw: $rawPayload,
                    errores: [
                        'source' => $sourceCode,
                        'authoritative_source' => $this->sourceOfTruthPolicy->authoritativeSourceFor(SourceOfTruthPolicy::DOMAIN_BENEFICIOS)->value,
                    ],
                );
                $this->batchStore->recordPrecedenceConflictAudit($sourceCode, 'estudiantes.beneficio_socioeconomico', $dto->cedula, $dto->toProfileFragment());

                return ['status' => 'omitido_precedencia', 'estudiante_id' => null, 'evento_id' => $eventoId];
            });
        }

        return $this->runInTransaction(function () use ($loteId, $dto, $rawPayload, $warnings): array {
            $stmt = $this->prepareAndExecute(
                'SELECT id FROM estudiantes WHERE cedula = :cedula LIMIT 1 FOR UPDATE',
                ['cedula' => $dto->cedula]
            );
            $estudianteId = $stmt->fetchColumn();

            if ($estudianteId === false) {
                $eventoId = $this->batchStore->recordEvent(
                    loteId: $loteId,
                    entidadTipo: 'beneficio_socioeconomico',
                    claveNatural: $dto->cedula,
                    versionContrato: $dto->fuente,
                    estado: 'dependencia_faltante',
                    motivoError: 'dependencia_faltante',
                    payloadRaw: $rawPayload,
                    errores: ['missing_dependency' => 'estudiante', 'cedula' => $dto->cedula],
                );

                return ['status' => 'dependencia_faltante', 'estudiante_id' => null, 'evento_id' => $eventoId];
            }

            $fragmentJson = $this->encodeJsonObject($dto->toProfileFragment());

            $this->prepareAndExecute(
                "UPDATE estudiantes
                 SET perfil_json = JSON_SET(perfil_json, '$.beneficio_socioeconomico', CAST(:beneficio_json AS JSON))
                 WHERE id = :id",
                [
                    'beneficio_json' => $fragmentJson,
                    'id' => (int) $estudianteId,
                ]
            );

            $estadoEvento = $warnings !== [] ? 'advertencia_adaptacion' : 'integrado';
            $eventoId = $this->batchStore->recordEvent(
                loteId: $loteId,
                entidadTipo: 'beneficio_socioeconomico',
                claveNatural: $dto->cedula,
                versionContrato: $dto->fuente,
                estado: $estadoEvento,
                motivoError: null,
                payloadRaw: $rawPayload,
                errores: $warnings !== [] ? ['warnings' => $warnings] : null,
            );

            return ['status' => $estadoEvento, 'estudiante_id' => (int) $estudianteId, 'evento_id' => $eventoId];
        });
    }

    public function findEstudianteIdByCedula(string $cedula): ?int
    {
        $id = $this->prepareAndExecute(
            'SELECT id FROM estudiantes WHERE cedula = :cedula LIMIT 1',
            ['cedula' => $cedula]
        )->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizePerfilJson(EstudianteDto $dto): array
    {
        $perfil = $dto->perfilJson;
        $perfil['schema_version'] = (string) ($perfil['schema_version'] ?? '1.0');
        $perfil['fuente_version'] = (string) ($perfil['fuente_version'] ?? $dto->fuenteVersion);

        return $perfil;
    }
}
