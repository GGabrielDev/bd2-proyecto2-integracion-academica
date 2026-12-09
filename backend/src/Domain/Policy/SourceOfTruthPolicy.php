<?php

declare(strict_types=1);

namespace App\Domain\Policy;

use App\Domain\Model\FuenteExterna;
use App\Domain\Model\TipoResultado;
use InvalidArgumentException;

/**
 * Enforces Source of Truth precedence and topological sync order across the 4 external sources.
 */
final class SourceOfTruthPolicy
{
    public const string DOMAIN_ESTUDIANTES = 'estudiantes';
    public const string DOMAIN_BENEFICIOS = 'beneficios_estudiantiles';
    public const string DOMAIN_ASIGNATURAS = 'asignaturas';
    public const string DOMAIN_PERIODOS = 'periodos_academicos';
    public const string DOMAIN_INSCRIPCIONES = 'inscripciones';
    public const string DOMAIN_CALIFICACIONES = 'calificaciones';

    /**
     * @var array<string, FuenteExterna>
     */
    private const array AUTHORITATIVE_MAP = [
        self::DOMAIN_ESTUDIANTES => FuenteExterna::EXT_ADMISION,
        self::DOMAIN_BENEFICIOS => FuenteExterna::EXT_BIENESTAR,
        self::DOMAIN_ASIGNATURAS => FuenteExterna::EXT_REGISTRO,
        self::DOMAIN_PERIODOS => FuenteExterna::EXT_REGISTRO,
        self::DOMAIN_INSCRIPCIONES => FuenteExterna::EXT_REGISTRO,
        self::DOMAIN_CALIFICACIONES => FuenteExterna::EXT_LMS,
    ];

    /**
     * @return list<FuenteExterna>
     */
    public function syncOrder(): array
    {
        return [
            FuenteExterna::EXT_ADMISION,
            FuenteExterna::EXT_BIENESTAR,
            FuenteExterna::EXT_REGISTRO,
            FuenteExterna::EXT_LMS,
        ];
    }

    public function authoritativeSourceFor(string $domain): FuenteExterna
    {
        if (!isset(self::AUTHORITATIVE_MAP[$domain])) {
            throw new InvalidArgumentException(sprintf('Dominio desconocido en SourceOfTruthPolicy: %s', $domain));
        }

        return self::AUTHORITATIVE_MAP[$domain];
    }

    public function isAuthoritativeFor(FuenteExterna|string $source, string $domain): bool
    {
        $resolved = $this->resolveSource($source);

        return $this->authoritativeSourceFor($domain) === $resolved;
    }

    public function canModifyStudentIdentity(FuenteExterna|string $source): bool
    {
        return $this->isAuthoritativeFor($source, self::DOMAIN_ESTUDIANTES);
    }

    public function canModifyBenefit(FuenteExterna|string $source): bool
    {
        return $this->isAuthoritativeFor($source, self::DOMAIN_BENEFICIOS);
    }

    public function canModifyEnrollment(FuenteExterna|string $source): bool
    {
        return $this->isAuthoritativeFor($source, self::DOMAIN_INSCRIPCIONES);
    }

    public function canModifyGrade(FuenteExterna|string $source): bool
    {
        return $this->isAuthoritativeFor($source, self::DOMAIN_CALIFICACIONES);
    }

    public function requiredParentDependency(FuenteExterna|string $source): ?FuenteExterna
    {
        return match ($this->resolveSource($source)) {
            FuenteExterna::EXT_ADMISION => null,
            FuenteExterna::EXT_BIENESTAR, FuenteExterna::EXT_REGISTRO => FuenteExterna::EXT_ADMISION,
            FuenteExterna::EXT_LMS => FuenteExterna::EXT_REGISTRO,
        };
    }

    /**
     * @return array{decision: string, allowed: bool, reason: string}
     */
    public function evaluateStudentWrite(FuenteExterna|string $source, bool $studentExists): array
    {
        if (!$this->canModifyStudentIdentity($source)) {
            return [
                'decision' => 'omitido_precedencia',
                'allowed' => false,
                'reason' => 'Solo ext_admision posee autoridad Source of Truth sobre la identidad del estudiante.',
            ];
        }

        return [
            'decision' => 'integrate',
            'allowed' => true,
            'reason' => $studentExists
                ? 'Actualización idempotente de estudiante por cédula.'
                : 'Alta de estudiante nuevo desde fuente autoritativa ext_admision.',
        ];
    }

    /**
     * @return array{decision: string, allowed: bool, reason: string}
     */
    public function evaluateBenefitEnrichment(FuenteExterna|string $source, bool $studentExists): array
    {
        if (!$this->canModifyBenefit($source)) {
            return [
                'decision' => 'omitido_precedencia',
                'allowed' => false,
                'reason' => 'Solo ext_bienestar posee autoridad Source of Truth sobre beneficios BSEUNEG.',
            ];
        }

        if (!$studentExists) {
            return [
                'decision' => 'dependencia_faltante',
                'allowed' => false,
                'reason' => 'No existe el estudiante en UNEG (requiere integración previa de ext_admision).',
            ];
        }

        return [
            'decision' => 'integrate',
            'allowed' => true,
            'reason' => 'Enriquecimiento parcial de beneficio BSEUNEG en perfil_json autorizado.',
        ];
    }

    /**
     * @return array{decision: string, allowed: bool, reason: string}
     */
    public function evaluateEnrollmentWrite(FuenteExterna|string $source, bool $studentExists): array
    {
        if (!$this->canModifyEnrollment($source)) {
            return [
                'decision' => 'omitido_precedencia',
                'allowed' => false,
                'reason' => 'Solo ext_registro posee autoridad Source of Truth sobre inscripciones.',
            ];
        }

        if (!$studentExists) {
            return [
                'decision' => 'dependencia_faltante',
                'allowed' => false,
                'reason' => 'Inscripción diferida: el estudiante aún no existe en UNEG.',
            ];
        }

        return [
            'decision' => 'integrate',
            'allowed' => true,
            'reason' => 'Inscripción autorizada para UPSERT.',
        ];
    }

    /**
     * @return array{decision: string, allowed: bool, reason: string}
     */
    public function evaluateGradeWrite(FuenteExterna|string $source, bool $enrollmentExists): array
    {
        if (!$this->canModifyGrade($source)) {
            return [
                'decision' => 'omitido_precedencia',
                'allowed' => false,
                'reason' => 'Solo ext_lms posee autoridad Source of Truth sobre calificaciones.',
            ];
        }

        if (!$enrollmentExists) {
            return [
                'decision' => 'dependencia_faltante',
                'allowed' => false,
                'reason' => 'Calificación diferida: falta inscripción previa en ext_registro.',
            ];
        }

        return [
            'decision' => 'integrate',
            'allowed' => true,
            'reason' => 'Calificación autorizada para integración.',
        ];
    }

    public function canRectifyGrade(TipoResultado|string $previousResult, TipoResultado|string $newResult): bool
    {
        $prev = $previousResult instanceof TipoResultado ? $previousResult : TipoResultado::from($previousResult);
        $next = $newResult instanceof TipoResultado ? $newResult : TipoResultado::from($newResult);

        return match ($prev) {
            TipoResultado::OB => in_array($next, [TipoResultado::OB, TipoResultado::NUMERICA, TipoResultado::NP], true),
            TipoResultado::NUMERICA => in_array($next, [TipoResultado::NUMERICA, TipoResultado::OB], true),
            TipoResultado::NP => in_array($next, [TipoResultado::NP, TipoResultado::NUMERICA, TipoResultado::OB], true),
            TipoResultado::A, TipoResultado::NA => in_array($next, [TipoResultado::A, TipoResultado::NA], true),
        };
    }

    private function resolveSource(FuenteExterna|string $source): FuenteExterna
    {
        return $source instanceof FuenteExterna ? $source : FuenteExterna::from($source);
    }
}
