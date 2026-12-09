<?php

declare(strict_types=1);

namespace App\Infrastructure\Validation;

use App\Domain\Exception\AdaptationException;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;
use stdClass;

/**
 * Local-only Draft 2020-12 JSON Schema validator backed by opis/json-schema.
 *
 * Resolves all https://uneg-academico.local/schemas/* URIs exclusively against the
 * repository's local schemas/ directory without any network access.
 */
final class OpisJsonSchemaValidator
{
    public const string SCHEMA_PREFIX = 'https://uneg-academico.local/schemas/';
    public const string SCHEMA_ESTUDIANTE_PERFIL = self::SCHEMA_PREFIX . 'canonical/estudiante-perfil.schema.json';
    public const string SCHEMA_CALIFICACION_DETALLE = self::SCHEMA_PREFIX . 'canonical/calificacion-detalle.schema.json';
    public const string SCHEMA_REPORTE_KARDEX = self::SCHEMA_PREFIX . 'canonical/reporte-kardex.schema.json';

    private Validator $validator;
    private ErrorFormatter $errorFormatter;

    public function __construct(?string $schemasRoot = null)
    {
        $resolvedRoot = $schemasRoot ?? dirname(__DIR__, 4) . '/schemas';
        $realRoot = realpath($resolvedRoot);

        if ($realRoot === false || !is_dir($realRoot)) {
            throw new InvalidArgumentException(
                sprintf('El directorio local de esquemas JSON no existe: %s', $resolvedRoot)
            );
        }

        $normalizedDir = str_replace('\\', '/', $realRoot);
        $resolver = new SchemaResolver();
        $resolver->registerPrefix(self::SCHEMA_PREFIX, $normalizedDir);

        $loader = new SchemaLoader(new SchemaParser([], ['defaultDraft' => '2020-12']), $resolver, true);
        $this->validator = new Validator($loader, max_errors: 25, stop_at_first_error: false);
        $this->errorFormatter = new ErrorFormatter();
    }

    /**
     * @param array<string, mixed>|object|string $payload
     * @return array{valid: bool, schema: string, errors: array<string, list<string>>}
     */
    public function validateEstudiantePerfil(array|object|string $payload): array
    {
        return $this->validate($payload, self::SCHEMA_ESTUDIANTE_PERFIL);
    }

    /**
     * @param array<string, mixed>|object|string $payload
     * @return array{valid: bool, schema: string, errors: array<string, list<string>>}
     */
    public function validateCalificacionDetalle(array|object|string $payload): array
    {
        return $this->validate($payload, self::SCHEMA_CALIFICACION_DETALLE);
    }

    /**
     * @param array<string, mixed>|object|string $payload
     * @return array{valid: bool, schema: string, errors: array<string, list<string>>}
     */
    public function validateReporteKardex(array|object|string $payload): array
    {
        return $this->validate($payload, self::SCHEMA_REPORTE_KARDEX);
    }

    /**
     * @param array<string, mixed>|object|string $payload
     * @return array{valid: bool, schema: string, errors: array<string, list<string>>}
     */
    public function validate(array|object|string $payload, string $schemaIdentifier): array
    {
        $schemaUri = $this->resolveSchemaUri($schemaIdentifier);
        $decoded = $this->decodePayload($payload, $schemaIdentifier);

        $result = $this->validator->validate($decoded, $schemaUri);

        if ($result->isValid()) {
            return [
                'valid' => true,
                'schema' => $schemaUri,
                'errors' => [],
            ];
        }

        $error = $result->error();
        /** @var array<string, list<string>> $formatted */
        $formatted = $error !== null ? $this->errorFormatter->format($error, true) : [];

        return [
            'valid' => false,
            'schema' => $schemaUri,
            'errors' => $formatted,
        ];
    }

    /**
     * @param array<string, mixed>|object|string $payload
     *
     * @throws AdaptationException When the payload fails canonical schema validation.
     */
    public function assertValid(
        array|object|string $payload,
        string $schemaIdentifier,
        string $source = 'canonical',
    ): void {
        $outcome = $this->validate($payload, $schemaIdentifier);

        if ($outcome['valid']) {
            return;
        }

        throw AdaptationException::invalidStructure(
            source: $source,
            reasonCode: 'canonical_schema_violation',
            message: sprintf(
                'El documento adaptado de %s incumple el esquema canónico %s.',
                $source,
                basename($outcome['schema']),
            ),
            extraDetails: [
                'schema' => $outcome['schema'],
                'validation_errors' => $outcome['errors'],
            ],
        );
    }

    public function resolveSchemaUri(string $schemaIdentifier): string
    {
        $trimmed = trim($schemaIdentifier);

        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')) {
            if (!str_starts_with($trimmed, self::SCHEMA_PREFIX)) {
                throw new InvalidArgumentException(
                    sprintf('Se prohíbe resolver esquemas remotos fuera de %s: %s', self::SCHEMA_PREFIX, $trimmed)
                );
            }

            return $trimmed;
        }

        $shortAliases = [
            'estudiante-perfil' => self::SCHEMA_ESTUDIANTE_PERFIL,
            'calificacion-detalle' => self::SCHEMA_CALIFICACION_DETALLE,
            'reporte-kardex' => self::SCHEMA_REPORTE_KARDEX,
        ];

        if (isset($shortAliases[$trimmed])) {
            return $shortAliases[$trimmed];
        }

        return self::SCHEMA_PREFIX . ltrim($trimmed, '/');
    }

    /**
     * @param array<string, mixed>|object|string $payload
     */
    private function decodePayload(array|object|string $payload, string $source): mixed
    {
        if (is_string($payload)) {
            try {
                return json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw AdaptationException::invalidStructure(
                    source: $source,
                    reasonCode: 'malformed_json',
                    message: 'El JSON proporcionado está malformado y no puede validarse.',
                    extraDetails: ['json_error' => $e->getMessage()],
                );
            }
        }

        if (is_object($payload)) {
            return $payload;
        }

        $normalized = $this->normalizeEmptyObjectKeys($payload);

        try {
            $encoded = json_encode($normalized, JSON_THROW_ON_ERROR);

            return json_decode($encoded, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw AdaptationException::invalidStructure(
                source: $source,
                reasonCode: 'malformed_json',
                message: 'La estructura de datos no puede serializarse a JSON válido.',
                extraDetails: ['json_error' => $e->getMessage()],
            );
        }
    }

    /**
     * Converts empty associative-object keys (such as `ext => []`) into stdClass
     * so json_encode emits `{}` instead of `[]`.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function normalizeEmptyObjectKeys(array $data): array
    {
        foreach (['ext', 'datos_ingreso', 'contacto_emergencia', 'resumen', 'estudiante'] as $objectKey) {
            if (array_key_exists($objectKey, $data) && $data[$objectKey] === []) {
                $data[$objectKey] = new stdClass();
            }
        }

        return $data;
    }
}
