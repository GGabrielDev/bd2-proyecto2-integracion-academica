<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Thrown when adapting an external payload into the canonical UNEG model fails.
 */
final class AdaptationException extends DomainException
{
    /**
     * @param list<string> $missingFields
     * @param list<string> $unexpectedKeys
     */
    public static function missingRequiredFields(
        string $source,
        array $missingFields,
        array $unexpectedKeys = [],
        string $message = '',
    ): self {
        $resolvedMessage = $message !== ''
            ? $message
            : sprintf(
                'Error al adaptar el payload de %s: faltan atributos obligatorios (%s).',
                $source,
                implode(', ', $missingFields),
            );

        return new self(
            message: $resolvedMessage,
            reasonCode: 'missing_required_field',
            details: [
                'source' => $source,
                'reason' => 'missing_required_field',
                'missing_fields' => array_values($missingFields),
                'unexpected_keys' => array_values($unexpectedKeys),
            ],
        );
    }

    /**
     * @param array<string, mixed> $extraDetails
     */
    public static function invalidStructure(
        string $source,
        string $reasonCode,
        string $message,
        array $extraDetails = [],
    ): self {
        return new self(
            message: $message,
            reasonCode: $reasonCode,
            details: array_merge(
                [
                    'source' => $source,
                    'reason' => $reasonCode,
                ],
                $extraDetails,
            ),
        );
    }
}
