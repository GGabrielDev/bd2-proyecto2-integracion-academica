<?php

declare(strict_types=1);

namespace App\Application\DomainRules;

use App\Domain\Model\EscalaOrigen;
use App\Domain\Model\EstadoAprobacion;
use App\Domain\Model\EvaluacionItemDto;
use App\Domain\Model\NivelEstudio;
use App\Domain\Model\TipoResultado;
use App\Domain\Model\TipoUnidadCurricular;
use App\Domain\Policy\UnegScaleTable;
use InvalidArgumentException;

/**
 * Applies official UNEG grading rules (Art. 27, Art. 34, Art. 79 & Art. 10 alerts).
 */
final class UnegGradeConverter
{
    /**
     * @return array{
     *   nota_definitiva: ?int,
     *   nota_porcentual: ?float,
     *   tipo_resultado: TipoResultado,
     *   escala_origen: EscalaOrigen,
     *   estado_aprobacion: EstadoAprobacion
     * }
     */
    public function convertGrade(
        int|float|string|null $rawScore,
        EscalaOrigen|string $scale,
        TipoResultado|string $resultKind = TipoResultado::NUMERICA,
        TipoUnidadCurricular|string $unitType = TipoUnidadCurricular::REGULAR,
    ): array {
        $resolvedScale = $scale instanceof EscalaOrigen ? $scale : EscalaOrigen::from($scale);
        $resolvedResult = $resultKind instanceof TipoResultado ? $resultKind : TipoResultado::from($resultKind);
        $resolvedUnit = $unitType instanceof TipoUnidadCurricular ? $unitType : TipoUnidadCurricular::from($unitType);

        if ($resolvedUnit === TipoUnidadCurricular::TALLER_DESARROLLO_HUMANO && $resolvedResult === TipoResultado::NUMERICA) {
            throw new InvalidArgumentException(
                'Los talleres de Desarrollo Humano (0 UC) utilizan escala cualitativa A/NA, OB o NP, nunca calificación numérica.'
            );
        }

        return match ($resolvedResult) {
            TipoResultado::OB => [
                'nota_definitiva' => null,
                'nota_porcentual' => $this->optionalPercentage($rawScore, $resolvedScale),
                'tipo_resultado' => TipoResultado::OB,
                'escala_origen' => $resolvedScale,
                'estado_aprobacion' => EstadoAprobacion::OBSERVACION_OB,
            ],
            TipoResultado::NP => [
                'nota_definitiva' => null,
                'nota_porcentual' => null,
                'tipo_resultado' => TipoResultado::NP,
                'escala_origen' => $resolvedScale,
                'estado_aprobacion' => EstadoAprobacion::NO_PRESENTO,
            ],
            TipoResultado::A => [
                'nota_definitiva' => null,
                'nota_porcentual' => $this->optionalPercentage($rawScore, $resolvedScale),
                'tipo_resultado' => TipoResultado::A,
                'escala_origen' => $resolvedScale,
                'estado_aprobacion' => EstadoAprobacion::APROBADO,
            ],
            TipoResultado::NA => [
                'nota_definitiva' => null,
                'nota_porcentual' => $this->optionalPercentage($rawScore, $resolvedScale),
                'tipo_resultado' => TipoResultado::NA,
                'escala_origen' => $resolvedScale,
                'estado_aprobacion' => EstadoAprobacion::REPROBADO,
            ],
            TipoResultado::NUMERICA => $this->convertNumericGrade($rawScore, $resolvedScale),
        };
    }

    /**
     * Collects non-blocking regulatory alerts (Art. 10 weighting > 25% and minimum attendance).
     *
     * @param list<EvaluacionItemDto|array{titulo?: string, ponderacion?: float|int|null}> $evaluaciones
     * @return list<string>
     */
    public function collectRegulatoryAlerts(
        array $evaluaciones,
        ?float $attendancePct,
        NivelEstudio|string $nivelEstudio = NivelEstudio::PREGRADO_PROFESIONAL,
    ): array {
        $alerts = [];

        foreach ($evaluaciones as $item) {
            $titulo = $item instanceof EvaluacionItemDto ? $item->titulo : (string) ($item['titulo'] ?? 'Actividad');
            $weight = $item instanceof EvaluacionItemDto
                ? $item->ponderacion
                : (isset($item['ponderacion']) ? (float) $item['ponderacion'] : null);

            if ($weight !== null && $weight > UnegScaleTable::MAX_EVALUATION_WEIGHT) {
                $alerts[] = sprintf(
                    "Art. 10 Res. CU-O-06-424: actividad '%s' con ponderación %.2f excede el máximo de %.2f.",
                    $titulo,
                    $weight,
                    UnegScaleTable::MAX_EVALUATION_WEIGHT,
                );
            }
        }

        if ($attendancePct !== null) {
            $resolvedLevel = $nivelEstudio instanceof NivelEstudio ? $nivelEstudio : NivelEstudio::from($nivelEstudio);
            $minAttendance = $resolvedLevel === NivelEstudio::POSTGRADO
                ? UnegScaleTable::MIN_ATTENDANCE_POSTGRADUATE
                : UnegScaleTable::MIN_ATTENDANCE_UNDERGRADUATE;
            $levelLabel = $resolvedLevel === NivelEstudio::POSTGRADO ? 'postgrado' : 'pregrado';

            if ($attendancePct < $minAttendance) {
                $alerts[] = sprintf(
                    'Asistencia de %.2f%% por debajo del mínimo reglamentario de %.0f%% en %s.',
                    $attendancePct,
                    $minAttendance,
                    $levelLabel,
                );
            }
        }

        return $alerts;
    }

    /**
     * Calculates the UNEG Art. 34 weighted academic index (including failing numeric grades,
     * excluding OB/NP/A/NA and 0-credit workshops) and Art. 79 projected honor.
     *
     * @param list<array{
     *   creditos: int,
     *   nota_definitiva: ?int,
     *   tipo_resultado: string,
     *   estado_aprobacion: string
     * }> $records
     *
     * @return array{
     *   unidades_cursadas: int,
     *   unidades_aprobadas: int,
     *   creditos_cursados: int,
     *   creditos_aprobados: int,
     *   indice_academico_art34: ?float,
     *   mencion_proyectada: ?string
     * }
     */
    public function calculateAcademicIndexArt34(array $records): array
    {
        $unidadesCursadas = 0;
        $unidadesAprobadas = 0;
        $creditosCursados = 0;
        $creditosAprobados = 0;
        $weightedSum = 0.0;
        $gradedCredits = 0;

        foreach ($records as $record) {
            $unidadesCursadas++;
            $creditos = (int) $record['creditos'];
            $creditosCursados += $creditos;

            $aprobado = ($record['estado_aprobacion'] ?? '') === EstadoAprobacion::APROBADO->value;
            if ($aprobado) {
                $unidadesAprobadas++;
                $creditosAprobados += $creditos;
            }

            $isNumeric = ($record['tipo_resultado'] ?? '') === TipoResultado::NUMERICA->value;
            $nota = $record['nota_definitiva'] ?? null;

            if ($isNumeric && $nota !== null && $creditos > 0) {
                $weightedSum += ((int) $nota) * $creditos;
                $gradedCredits += $creditos;
            }
        }

        $indice = $gradedCredits > 0 ? round($weightedSum / $gradedCredits, 2) : null;
        $mencion = $indice !== null ? UnegScaleTable::projectedHonor($indice) : null;

        return [
            'unidades_cursadas' => $unidadesCursadas,
            'unidades_aprobadas' => $unidadesAprobadas,
            'creditos_cursados' => $creditosCursados,
            'creditos_aprobados' => $creditosAprobados,
            'indice_academico_art34' => $indice,
            'mencion_proyectada' => $mencion,
        ];
    }

    /**
     * @return array{
     *   nota_definitiva: int,
     *   nota_porcentual: float,
     *   tipo_resultado: TipoResultado,
     *   escala_origen: EscalaOrigen,
     *   estado_aprobacion: EstadoAprobacion
     * }
     */
    private function convertNumericGrade(int|float|string|null $rawScore, EscalaOrigen $scale): array
    {
        $numericValue = $this->parseNumericScore($rawScore);
        $percentage = UnegScaleTable::normalizeToPercentage($numericValue, $scale);
        $grade = UnegScaleTable::fromPercentage($percentage);
        $estado = UnegScaleTable::isPassingGrade($grade)
            ? EstadoAprobacion::APROBADO
            : EstadoAprobacion::REPROBADO;

        return [
            'nota_definitiva' => $grade,
            'nota_porcentual' => $percentage,
            'tipo_resultado' => TipoResultado::NUMERICA,
            'escala_origen' => $scale,
            'estado_aprobacion' => $estado,
        ];
    }

    private function parseNumericScore(int|float|string|null $rawScore): float
    {
        if (is_int($rawScore) || is_float($rawScore)) {
            if (is_nan((float) $rawScore) || is_infinite((float) $rawScore)) {
                throw new InvalidArgumentException('La calificación numérica no es un número finito válido.');
            }

            return (float) $rawScore;
        }

        if (is_string($rawScore)) {
            $trimmed = trim($rawScore);
            if ($trimmed !== '' && is_numeric($trimmed)) {
                return (float) $trimmed;
            }
        }

        throw new InvalidArgumentException(
            sprintf('La calificación numérica recibida no es válida (%s).', var_export($rawScore, true))
        );
    }

    private function optionalPercentage(int|float|string|null $rawScore, EscalaOrigen $scale): ?float
    {
        if (
            $rawScore === null
            || $scale === EscalaOrigen::CUALITATIVA_TALLER
            || $scale === EscalaOrigen::OBSERVACION
        ) {
            return null;
        }

        if (is_int($rawScore) || is_float($rawScore) || (is_string($rawScore) && is_numeric(trim($rawScore)))) {
            return UnegScaleTable::normalizeToPercentage((float) $rawScore, $scale);
        }

        return null;
    }
}
