<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical UNEG academic term (lapso academico) DTO.
 */
final readonly class PeriodoAcademicoDto
{
    public function __construct(
        public string $codigo,
        public string $nombre,
        public string $tipoLapso,
        public string $fechaInicio,
        public string $fechaFin,
        public bool $activo = true,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'codigo' => $this->codigo,
            'nombre' => $this->nombre,
            'tipo_lapso' => $this->tipoLapso,
            'fecha_inicio' => $this->fechaInicio,
            'fecha_fin' => $this->fechaFin,
            'activo' => $this->activo,
        ];
    }
}
