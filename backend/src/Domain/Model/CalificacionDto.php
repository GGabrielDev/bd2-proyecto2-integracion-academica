<?php

declare(strict_types=1);

namespace App\Domain\Model;

/**
 * Canonical UNEG consolidated grade DTO (1..10 Art. 27 or OB/NP/A/NA).
 */
final readonly class CalificacionDto
{
    /**
     * @param array<string, mixed> $detalleEvaluacionJson
     */
    public function __construct(
        public string $cedula,
        public string $asignaturaCodigo,
        public string $periodoCodigo,
        public ?int $notaDefinitiva,
        public ?float $notaPorcentual,
        public TipoResultado $tipoResultado,
        public EscalaOrigen $escalaOrigen,
        public EstadoAprobacion $estadoAprobacion,
        public ?float $porcentajeAsistencia,
        public array $detalleEvaluacionJson,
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
            'nota_definitiva' => $this->notaDefinitiva,
            'nota_porcentual' => $this->notaPorcentual,
            'tipo_resultado' => $this->tipoResultado->value,
            'escala_origen' => $this->escalaOrigen->value,
            'estado_aprobacion' => $this->estadoAprobacion->value,
            'porcentaje_asistencia' => $this->porcentajeAsistencia,
            'detalle_evaluacion_json' => $this->detalleEvaluacionJson,
        ];
    }
}
