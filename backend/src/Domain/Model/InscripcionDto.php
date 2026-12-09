<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical UNEG enrollment DTO uniquely identified by (cedula, asignaturaCodigo, periodoCodigo).
 */
final readonly class InscripcionDto
{
    public function __construct(
        public string $cedula,
        public string $asignaturaCodigo,
        public string $periodoCodigo,
        public string $seccion,
        public int $intentoNumero,
        public string $modalidadCursado,
        public string $estadoInscripcion,
        public string $fechaInscripcion,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cedula' => $this->cedula,
            'asignatura_codigo' => $this->asignaturaCodigo,
            'periodo_codigo' => $this->periodoCodigo,
            'seccion' => $this->seccion,
            'intento_numero' => $this->intentoNumero,
            'modalidad_cursado' => $this->modalidadCursado,
            'estado_inscripcion' => $this->estadoInscripcion,
            'fecha_inscripcion' => $this->fechaInscripcion,
        ];
    }
}
