<?php

declare(strict_types=1);

namespace App\Infrastructure\Storage;

use App\Domain\Exception\StorageException;
use JsonException;

/**
 * Validates decoupled storage configuration and resolves secrets/endpoints exclusively from .env variables.
 */
final class EnvSecretResolver
{
    private const ENV_VAR_PATTERN = '/^[A-Z][A-Z0-9_]*$/';

    /**
     * Keys that must never appear in config_json without an explicit *_env suffix.
     */
    private const FORBIDDEN_PLAINTEXT_KEYS = [
        'secret',
        'secret_key',
        'secret_access_key',
        'access_key',
        'access_key_id',
        'token',
        'api_token',
        'bearer_token',
        'auth_token',
        'api_key',
        'password',
        'passwd',
        'pwd',
        'private_key',
        'client_secret',
        'credentials',
        'auth',
        'authorization',
        'base_path',
        'root_path',
        'local_path',
        'path',
        'directory',
        'dir',
        'base_url',
        'endpoint',
        'url',
        'uri',
    ];

    /**
     * @param array<string, mixed>|null $env Optional environment map override (primarily for tests).
     */
    public function __construct(
        private readonly ?array $env = null,
    ) {
    }

    /**
     * Decodes a JSON configuration object and rejects plaintext secrets or rigid OS paths.
     *
     * @return array<string, mixed>
     * @throws StorageException
     */
    public function decodeAndValidateConfig(string $configJson, string $driver): array
    {
        try {
            $decoded = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw StorageException::invalidConfiguration($driver, 'config_json no es un JSON válido.');
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw StorageException::invalidConfiguration($driver, 'config_json debe ser un objeto JSON.');
        }

        $this->validateConfig($decoded, $driver);

        return $decoded;
    }

    /**
     * Recursively validates that config_json only references .env variable names and contains no rigid paths or plaintext secrets.
     *
     * @param array<string, mixed> $config
     * @throws StorageException
     */
    public function validateConfig(array $config, string $driver, bool $allowRelativeHttpPaths = false): void
    {
        foreach ($config as $rawKey => $value) {
            $key = strtolower(trim((string) $rawKey));

            if (in_array($key, self::FORBIDDEN_PLAINTEXT_KEYS, true)
                || (!$allowRelativeHttpPaths && str_ends_with($key, '_url'))
                || (!str_ends_with($key, '_env') && preg_match('/(?:secret|token|password|passwd|pwd|api_key|access_key|private_key|secret_key)/i', $key) === 1)
            ) {
                if (!in_array($key, ['endpoints', 'endpoint_base'], true)) {
                    throw StorageException::invalidConfiguration(
                        $driver,
                        sprintf('La clave "%s" no está permitida en config_json; utilice una referencia "*_env".', $key),
                    );
                }
            }

            if (str_ends_with($key, '_env')) {
                if (!is_string($value) || preg_match(self::ENV_VAR_PATTERN, $value) !== 1) {
                    throw StorageException::invalidConfiguration(
                        $driver,
                        sprintf('La referencia "%s" debe contener un nombre válido de variable .env en mayúsculas.', $key),
                    );
                }
                continue;
            }

            if (is_array($value)) {
                $this->validateConfig($value, $driver, $allowRelativeHttpPaths);
                continue;
            }

            if (is_string($value)) {
                $this->assertSafeLogicalValue($value, $key, $driver, $allowRelativeHttpPaths);
            }
        }
    }

    /**
     * Resolves an environment variable by name without exposing secret values on failure.
     *
     * @throws StorageException
     */
    public function resolve(string $envVarName, string $driver, bool $required = true, ?string $default = null): ?string
    {
        if (preg_match(self::ENV_VAR_PATTERN, $envVarName) !== 1) {
            throw StorageException::invalidConfiguration(
                $driver,
                'Nombre de variable .env inválido en configuración de almacenamiento.',
            );
        }

        $raw = $this->readEnvironmentVariable($envVarName);
        if ($raw === null || trim($raw) === '') {
            if ($default !== null) {
                return $default;
            }
            if ($required) {
                throw StorageException::invalidConfiguration(
                    $driver,
                    sprintf('La variable de entorno "%s" no está definida o está vacía.', $envVarName),
                );
            }

            return null;
        }

        return $raw;
    }

    /**
     * Validates config and resolves the environment variable referenced by $configKey.
     *
     * @param array<string, mixed> $config
     * @throws StorageException
     */
    public function resolveConfigKey(
        array $config,
        string $configKey,
        string $driver,
        bool $required = true,
        ?string $defaultEnvVar = null,
        ?string $defaultValue = null,
    ): ?string {
        $this->validateConfig($config, $driver);

        $envVarName = $config[$configKey] ?? $defaultEnvVar;
        if (!is_string($envVarName) || trim($envVarName) === '') {
            if ($defaultValue !== null) {
                return $defaultValue;
            }
            if ($required) {
                throw StorageException::invalidConfiguration(
                    $driver,
                    sprintf('Falta la referencia "%s" en config_json.', $configKey),
                );
            }

            return null;
        }

        return $this->resolve($envVarName, $driver, $required, $defaultValue);
    }

    /**
     * Validates that a logical URI/value does not embed rigid OS paths or inline credentials.
     *
     * @throws StorageException
     */
    public function assertSafeLogicalValue(string $value, string $key, string $driver, bool $allowRelativeHttpPaths = false): void
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return;
        }

        $isForbiddenPath = $allowRelativeHttpPaths
            ? $this->looksLikeRigidOsFilesystemPath($trimmed)
            : $this->looksLikeAbsoluteOsPath($trimmed);

        if ($isForbiddenPath || $this->hasEmbeddedCredentials($trimmed)) {
            throw StorageException::invalidConfiguration(
                $driver,
                sprintf('El valor de "%s" contiene una ruta rígida del SO o credenciales embebidas prohibidas.', $key),
            );
        }
    }

    private function looksLikeAbsoluteOsPath(string $value): bool
    {
        return str_starts_with($value, '/')
            || $this->looksLikeRigidOsFilesystemPath($value);
    }

    private function looksLikeRigidOsFilesystemPath(string $value): bool
    {
        return preg_match('#^(?:/(?:var|mnt|etc|home|root|srv|tmp|usr)/|[A-Za-z]:[\\\\/])#', $value) === 1
            || str_starts_with($value, '\\')
            || str_starts_with(strtolower($value), 'file://');
    }

    private function hasEmbeddedCredentials(string $value): bool
    {
        return preg_match('#^[a-zA-Z][a-zA-Z0-9+\-.]*://[^/@]+:[^/@]*@#', $value) === 1;
    }

    private function readEnvironmentVariable(string $name): ?string
    {
        if ($this->env !== null) {
            return array_key_exists($name, $this->env) ? (string) $this->env[$name] : null;
        }

        if (array_key_exists($name, $_ENV)) {
            return (string) $_ENV[$name];
        }

        if (array_key_exists($name, $_SERVER)) {
            return (string) $_SERVER[$name];
        }

        $value = getenv($name);

        return $value !== false ? $value : null;
    }
}
