<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical BSEUNEG socioeconomic benefit enrichment DTO keyed by student cedula.
 */
final readonly class BeneficioSocioeconomicoDto
{
    /**
     * @param array<string, mixed> $ext
     */
    public function __construct(
        public string $cedula,
        public string $tipo,
        public string $lapsoVigencia,
        public float $porcentajeCobertura,
        public int $horasSemanales,
        public bool $actividadSocialCumplida,
        public string $fuente,
        public array $ext = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toProfileFragment(): array
    {
        $data = [
            'tipo' => $this->tipo,
            'lapso_vigencia' => $this->lapsoVigencia,
            'porcentaje_cobertura' => $this->porcentajeCobertura,
            'horas_semanales' => $this->horasSemanales,
            'actividad_social_cumplida' => $this->actividadSocialCumplida,
            'fuente' => $this->fuente,
        ];

        if ($this->ext !== []) {
            $data['ext'] = $this->ext;
        }

        return $data;
    }
}
