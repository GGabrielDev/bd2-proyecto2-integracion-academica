<?php

declare(strict_types=1);

namespace App\MockSources;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

/**
 * Persists live simulation toggles for MockSources across HTTP requests.
 */
final class MockConfigStore
{
    private readonly string $storagePath;

    public function __construct(?string $storagePath = null)
    {
        $envPath = getenv('MOCK_CONFIG_FILE');
        $resolvedEnv = ($envPath !== false && $envPath !== '') ? $envPath : null;
        $this->storagePath = $storagePath
            ?? $resolvedEnv
            ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'uneg_mock_sources_config.json');
    }

    /**
     * @return array{simular_cambio_atributo: bool, incluir_rotos: bool, updated_at: string}
     */
    public function getState(): array
    {
        $defaults = [
            'simular_cambio_atributo' => false,
            'incluir_rotos' => false,
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
        ];

        if (!is_file($this->storagePath)) {
            return $defaults;
        }

        $raw = @file_get_contents($this->storagePath);
        if ($raw === false || trim($raw) === '') {
            return $defaults;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $defaults;
        }

        if (!is_array($decoded)) {
            return $defaults;
        }

        return [
            'simular_cambio_atributo' => is_bool($decoded['simular_cambio_atributo'] ?? null)
                ? $decoded['simular_cambio_atributo']
                : false,
            'incluir_rotos' => is_bool($decoded['incluir_rotos'] ?? null)
                ? $decoded['incluir_rotos']
                : false,
            'updated_at' => is_string($decoded['updated_at'] ?? null)
                ? $decoded['updated_at']
                : $defaults['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{simular_cambio_atributo: bool, incluir_rotos: bool, updated_at: string}
     */
    public function update(array $input): array
    {
        $allowedKeys = ['simular_cambio_atributo', 'incluir_rotos'];
        $unknownKeys = array_values(array_diff(array_keys($input), $allowedKeys));
        if ($unknownKeys !== []) {
            throw new InvalidArgumentException(
                sprintf('Parámetros de configuración no permitidos: %s.', implode(', ', $unknownKeys))
            );
        }

        if ($input === []) {
            throw new InvalidArgumentException(
                'Debe especificar al menos una bandera booleana (simular_cambio_atributo o incluir_rotos).'
            );
        }

        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $input) && !is_bool($input[$key])) {
                throw new InvalidArgumentException(
                    sprintf('El parámetro "%s" debe ser booleano (true/false).', $key)
                );
            }
        }

        $current = $this->getState();
        $nextState = [
            'simular_cambio_atributo' => $input['simular_cambio_atributo'] ?? $current['simular_cambio_atributo'],
            'incluir_rotos' => $input['incluir_rotos'] ?? $current['incluir_rotos'],
            'updated_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
        ];

        $directory = dirname($this->storagePath);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }

        file_put_contents(
            $this->storagePath,
            json_encode($nextState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );

        return $nextState;
    }
}
