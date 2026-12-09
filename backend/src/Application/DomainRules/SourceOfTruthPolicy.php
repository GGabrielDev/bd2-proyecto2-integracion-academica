<?php

declare(strict_types=1);

namespace App\Application\DomainRules;

use App\Domain\Model\FuenteExterna;
use App\Domain\Model\TipoResultado;
use App\Domain\Policy\SourceOfTruthPolicy as DomainSourceOfTruthPolicy;

/**
 * Application-level Source of Truth coordinator enforcing precedence, parent
 * dependency detection, and valid grade rectification transitions.
 */
final class SourceOfTruthPolicy
{
    private DomainSourceOfTruthPolicy $domainPolicy;

    public function __construct(?DomainSourceOfTruthPolicy $domainPolicy = null)
    {
        $this->domainPolicy = $domainPolicy ?? new DomainSourceOfTruthPolicy();
    }

    /**
     * @return list<FuenteExterna>
     */
    public function syncOrder(): array
    {
        return $this->domainPolicy->syncOrder();
    }

    public function authoritativeSourceFor(string $domain): FuenteExterna
    {
        return $this->domainPolicy->authoritativeSourceFor($domain);
    }

    public function requiredParentDependency(FuenteExterna|string $source): ?FuenteExterna
    {
        return $this->domainPolicy->requiredParentDependency($source);
    }

    /**
     * @return array{decision: string, allowed: bool, reason: string}
     */
    public function evaluateStudentWrite(FuenteExterna|string $source, bool $studentExists): array
    {
        if (!$this->domainPolicy->canModifyStudentIdentity($source)) {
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
        if (!$this->domainPolicy->canModifyBenefit($source)) {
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
        if (!$this->domainPolicy->canModifyEnrollment($source)) {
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
        if (!$this->domainPolicy->canModifyGrade($source)) {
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
}
