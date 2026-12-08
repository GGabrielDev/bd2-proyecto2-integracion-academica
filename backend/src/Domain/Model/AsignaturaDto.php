<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical UNEG curricular unit (asignatura / taller / proyecto) DTO.
 */
final readonly class AsignaturaDto
{
    public function __construct(
        public string $codigo,
        public string $nombre,
        public ?string $descripcion,
        public TipoUnidadCurricular $tipoUnidad,
        public int $creditos,
        public string $areaConocimiento,
        public string $departamento,
        public bool $activa = true,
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
            'descripcion' => $this->descripcion,
            'tipo_unidad' => $this->tipoUnidad->value,
            'creditos' => $this->creditos,
            'area_conocimiento' => $this->areaConocimiento,
            'departamento' => $this->departamento,
            'activa' => $this->activa,
        ];
    }
}
