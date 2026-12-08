<?php

declare(strict_types=1);

namespace App\Domain\Policy;

use App\Domain\Model\FuenteExterna;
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

    private function resolveSource(FuenteExterna|string $source): FuenteExterna
    {
        return $source instanceof FuenteExterna ? $source : FuenteExterna::from($source);
    }
}
