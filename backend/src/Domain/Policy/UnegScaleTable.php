<?php

declare(strict_types=1);

namespace App\Domain\Policy;

use App\Domain\Model\EscalaOrigen;
use InvalidArgumentException;

/**
 * Official UNEG grading scale (Res. CU-O-06-424 Art. 27, 28, 30 & 79) and regulatory thresholds.
 */
final class UnegScaleTable
{
    public const int MIN_GRADE = 1;
    public const int MAX_GRADE = 10;
    public const int MIN_PASSING_GRADE = 6;
    public const float MAX_EVALUATION_WEIGHT = 0.25;
    public const float MIN_ATTENDANCE_UNDERGRADUATE = 75.0;
    public const float MIN_ATTENDANCE_POSTGRADUATE = 80.0;

    /**
     * Art. 27 upper exclusive thresholds (except 100.0 inclusive for grade 10).
     *
     * @var list<array{upperExclusive: float, grade: int}>
     */
    private const array ART27_BANDS = [
        ['upperExclusive' => 15.0, 'grade' => 1],
        ['upperExclusive' => 25.0, 'grade' => 2],
        ['upperExclusive' => 35.0, 'grade' => 3],
        ['upperExclusive' => 45.0, 'grade' => 4],
        ['upperExclusive' => 55.0, 'grade' => 5],
        ['upperExclusive' => 65.0, 'grade' => 6],
        ['upperExclusive' => 75.0, 'grade' => 7],
        ['upperExclusive' => 85.0, 'grade' => 8],
        ['upperExclusive' => 95.0, 'grade' => 9],
    ];

    public static function fromPercentage(float $percentage): int
    {
        if (is_nan($percentage) || $percentage < 0.0 || $percentage > 100.0) {
            throw new InvalidArgumentException(
                sprintf('El porcentaje de calificación debe estar entre 0 y 100 (recibido: %s).', (string) $percentage)
            );
        }

        foreach (self::ART27_BANDS as $band) {
            if ($percentage < $band['upperExclusive']) {
                return $band['grade'];
            }
        }

        return self::MAX_GRADE;
    }

    public static function normalizeToPercentage(float $value, EscalaOrigen|string $scale): float
    {
        $resolvedScale = $scale instanceof EscalaOrigen ? $scale : EscalaOrigen::from($scale);

        return match ($resolvedScale) {
            EscalaOrigen::ESCALA_0_20 => self::normalizeBounded($value, 0.0, 20.0, 5.0),
            EscalaOrigen::ESCALA_0_100 => self::normalizeBounded($value, 0.0, 100.0, 1.0),
            EscalaOrigen::ESCALA_1_10 => self::normalizeBounded($value, 1.0, 10.0, 10.0),
            default => throw new InvalidArgumentException(
                sprintf('La escala "%s" no admite conversión porcentual numérica.', $resolvedScale->value)
            ),
        };
    }

    public static function isPassingGrade(int $grade): bool
    {
        return $grade >= self::MIN_PASSING_GRADE;
    }

    public static function projectedHonor(float $academicIndex): ?string
    {
        return match (true) {
            $academicIndex >= 9.80 => 'Suma Cum Laude',
            $academicIndex >= 9.49 => 'Magna Cum Laude',
            $academicIndex >= 9.23 => 'Cum Laude',
            default => null,
        };
    }

    private static function normalizeBounded(float $value, float $min, float $max, float $multiplier): float
    {
        if (is_nan($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException(
                sprintf('El valor %.2f está fuera del rango permitido [%.2f, %.2f].', $value, $min, $max)
            );
        }

        return round($value * $multiplier, 2);
    }
}
