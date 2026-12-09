<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical UNEG student representation keyed exclusively by cedula.
 */
final readonly class EstudianteDto
{
    /**
     * @param array<string, mixed> $perfilJson
     */
    public function __construct(
        public string $cedula,
        public string $nombres,
        public string $apellidos,
        public string $emailInstitucional,
        public SedeUneg $sede,
        public string $proyectoCarrera,
        public NivelEstudio $nivelEstudio,
        public TipoAlumno $tipoAlumno,
        public int $cohorte,
        public EstatusCace $estadoAcademico,
        public array $perfilJson,
        public string $fuenteVersion,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cedula' => $this->cedula,
            'nombres' => $this->nombres,
            'apellidos' => $this->apellidos,
            'email_institucional' => $this->emailInstitucional,
            'sede' => $this->sede->value,
            'proyecto_carrera' => $this->proyectoCarrera,
            'nivel_estudio' => $this->nivelEstudio->value,
            'tipo_alumno' => $this->tipoAlumno->value,
            'cohorte' => $this->cohorte,
            'estado_academico' => $this->estadoAcademico->value,
            'perfil_json' => $this->perfilJson,
            'fuente_version' => $this->fuenteVersion,
        ];
    }
}
