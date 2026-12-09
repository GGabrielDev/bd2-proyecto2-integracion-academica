<?php

declare(strict_types=1);

namespace App\Application\Adapters;

use App\Domain\Contract\ContractAdapterInterface;
use App\Domain\Exception\AdaptationException;
use JsonException;
use Psr\Log\LoggerInterface;

/**
 * Shared defensive parsing, missing-field detection, and non-silent warning
 * logging for all external UNEG integration adapters.
 */
abstract class AbstractExternalAdapter implements ContractAdapterInterface
{
    public function __construct(
        protected readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<string, mixed>|string $rawPayload
     * @return array<string, mixed>
     */
    protected function decodeJsonObject(array|string $rawPayload, string $source): array
    {
        if (is_array($rawPayload)) {
            return $rawPayload;
        }

        try {
            $decoded = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->logError($source, 'malformed_json', ['json_error' => $e->getMessage()]);

            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'malformed_json',
                message: sprintf('El payload JSON de %s está malformado.', $source),
                extraDetails: ['json_error' => $e->getMessage()],
            );
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            $this->logError($source, 'invalid_root_type', []);

            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_root_type',
                message: sprintf('El payload de %s debe ser un objeto JSON asociativo.', $source),
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Captures unknown optional keys so they are never silently dropped, logging
     * an immediate adaptation warning and preserving them for $.ext.
     *
     * @param array<string, mixed> $payload
     * @param list<string> $knownKeys
     * @param list<string> $warnings
     * @return array{unexpectedKeys: list<string>, preservedInExt: array<string, mixed>}
     */
    protected function collectUnexpectedKeys(
        array $payload,
        array $knownKeys,
        string $source,
        array &$warnings,
    ): array {
        $unexpectedKeys = [];
        $preservedInExt = [];

        foreach ($payload as $key => $value) {
            if (!in_array((string) $key, $knownKeys, true)) {
                $stringKey = (string) $key;
                $unexpectedKeys[] = $stringKey;
                $preservedInExt[$stringKey] = $value;
                $this->recordWarning(
                    $source,
                    sprintf("Atributo opcional desconocido '%s' preservado en \$.ext.", $stringKey),
                    $warnings,
                    ['key' => $stringKey],
                );
            }
        }

        return [
            'unexpectedKeys' => $unexpectedKeys,
            'preservedInExt' => $preservedInExt,
        ];
    }

    /**
     * Verifies required fields are present and non-empty (0 and false are treated as present).
     *
     * @param array<string, mixed> $payload
     * @param list<string> $requiredKeys
     * @param list<string> $unexpectedKeys
     */
    protected function assertRequiredKeys(
        array $payload,
        array $requiredKeys,
        array $unexpectedKeys,
        string $source,
    ): void {
        $missing = [];

        foreach ($requiredKeys as $key) {
            if (!array_key_exists($key, $payload) || $this->isEmptyRequiredValue($payload[$key])) {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            $this->logError($source, 'missing_required_field', [
                'missing_fields' => $missing,
                'unexpected_keys' => $unexpectedKeys,
            ]);

            throw AdaptationException::missingRequiredFields(
                source: $source,
                missingFields: $missing,
                unexpectedKeys: $unexpectedKeys,
            );
        }
    }

    protected function isEmptyRequiredValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value) && trim($value) === '') {
            return true;
        }

        return $value === [];
    }

    /**
     * @param array<string, string> $mapping
     */
    protected function mapEnumValue(
        mixed $value,
        array $mapping,
        string $source,
        string $fieldName,
    ): string {
        if (!is_string($value) || trim($value) === '') {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'invalid_enum_value',
                message: sprintf("El campo '%s' de %s debe ser un texto válido.", $fieldName, $source),
                extraDetails: ['field' => $fieldName],
            );
        }

        $normalized = trim($value);
        if (isset($mapping[$normalized])) {
            return $mapping[$normalized];
        }

        if (in_array($normalized, $mapping, true)) {
            return $normalized;
        }

        throw AdaptationException::invalidStructure(
            source: $source,
            reasonCode: 'invalid_enum_value',
            message: sprintf("Valor no mapeable '%s' para el campo '%s' en %s.", $normalized, $fieldName, $source),
            extraDetails: ['field' => $fieldName, 'value' => $normalized],
        );
    }

    /**
     * @param list<string> $warnings
     * @param array<string, mixed> $context
     */
    protected function recordWarning(
        string $source,
        string $detail,
        array &$warnings,
        array $context = [],
    ): void {
        $message = sprintf('advertencia_adaptacion [%s]: %s', $source, $detail);
        $warnings[] = $message;
        $this->logger?->warning($message, array_merge(['source' => $source, 'event' => 'advertencia_adaptacion'], $context));
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function logError(string $source, string $reason, array $context = []): void
    {
        $this->logger?->error(
            sprintf('error_adaptacion [%s]: %s', $source, $reason),
            array_merge(['source' => $source, 'event' => 'error_adaptacion', 'reason' => $reason], $context),
        );
    }
}
