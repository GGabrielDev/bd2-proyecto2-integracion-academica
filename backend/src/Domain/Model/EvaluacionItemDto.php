<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical UNEG evaluation activity item inside detalle_evaluacion_json.
 */
final readonly class EvaluacionItemDto
{
    public function __construct(
        public string $momento,
        public string $instrumento,
        public string $tipo,
        public string $titulo,
        public float $notaPorcentaje,
        public ?float $ponderacion = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $item = [
            'momento' => $this->momento,
            'instrumento' => $this->instrumento,
            'tipo' => $this->tipo,
            'titulo' => $this->titulo,
            'nota_porcentaje' => $this->notaPorcentaje,
        ];

        if ($this->ponderacion !== null) {
            $item['ponderacion'] = $this->ponderacion;
        }

        return $item;
    }
}
