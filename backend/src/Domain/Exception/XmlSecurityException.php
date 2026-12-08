<?php

declare(strict_types=1);

namespace App\Domain\Exception;

/**
 * Thrown when XML input violates anti-XXE, size, depth, syntax, or XSD rules.
 */
final class XmlSecurityException extends DomainException
{
    private int $httpStatusHint = 400;

    /**
     * @param array<string, mixed> $details
     */
    private static function build(
        string $message,
        string $reasonCode,
        int $httpStatusHint,
        array $details = [],
    ): self {
        $exception = new self(
            message: $message,
            reasonCode: $reasonCode,
            details: array_merge(['reason' => $reasonCode], $details),
        );
        $exception->httpStatusHint = $httpStatusHint;

        return $exception;
    }

    public static function forbiddenConstruct(string $construct): self
    {
        return self::build(
            message: sprintf('Payload XML rechazado por contener directiva prohibida (%s).', $construct),
            reasonCode: 'xxe_forbidden_construct',
            httpStatusHint: 400,
            details: ['construct' => $construct],
        );
    }

    public static function payloadTooLarge(int $actualBytes, int $maxBytes): self
    {
        return self::build(
            message: sprintf('Payload XML excede el tamaño máximo permitido (%d bytes).', $maxBytes),
            reasonCode: 'payload_too_large',
            httpStatusHint: 413,
            details: ['actual_bytes' => $actualBytes, 'max_bytes' => $maxBytes],
        );
    }

    public static function maxDepthExceeded(int $maxDepth): self
    {
        return self::build(
            message: sprintf('El árbol XML excede la profundidad máxima permitida (%d niveles).', $maxDepth),
            reasonCode: 'max_depth_exceeded',
            httpStatusHint: 400,
            details: ['max_depth' => $maxDepth],
        );
    }

    /**
     * @param list<string> $errors
     */
    public static function malformedXml(array $errors = []): self
    {
        return self::build(
            message: 'El documento XML está malformado.',
            reasonCode: 'malformed_xml',
            httpStatusHint: 400,
            details: ['xml_errors' => array_values($errors)],
        );
    }

    /**
     * @param list<string> $errors
     */
    public static function xsdValidationFailed(array $errors): self
    {
        return self::build(
            message: 'El documento XML no cumple el esquema XSD institucional UNEG.',
            reasonCode: 'xsd_validation_failed',
            httpStatusHint: 422,
            details: ['xsd_errors' => array_values($errors)],
        );
    }

    public function getHttpStatusHint(): int
    {
        return $this->httpStatusHint;
    }
}
