<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use InvalidArgumentException;
use JsonException;
use PDO;
use PDOStatement;
use stdClass;
use Throwable;

/**
 * Shared native-PDO helpers for prepared-statement binding, transactions/savepoints,
 * canonical JSON serialization, and strict SQL whitelist validation.
 */
abstract class AbstractPdoRepository
{
    public function __construct(
        protected readonly PDO $pdo,
    ) {
    }

    /**
     * Prepares and executes a SQL statement using native typed parameter bindings.
     *
     * @param array<string, mixed> $params
     */
    protected function prepareAndExecute(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);

        foreach ($params as $name => $value) {
            $paramName = str_starts_with($name, ':') ? $name : ':' . $name;

            if ($value === null) {
                $statement->bindValue($paramName, null, PDO::PARAM_NULL);
            } elseif (is_int($value)) {
                $statement->bindValue($paramName, $value, PDO::PARAM_INT);
            } elseif (is_bool($value)) {
                $statement->bindValue($paramName, $value ? 1 : 0, PDO::PARAM_INT);
            } else {
                $statement->bindValue($paramName, (string) $value, PDO::PARAM_STR);
            }
        }

        $statement->execute();

        return $statement;
    }

    /**
     * Executes work atomically inside a PDO transaction, using SAVEPOINT when nested.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function runInTransaction(callable $callback): mixed
    {
        $nested = $this->pdo->inTransaction();
        $savepoint = 'sp_' . bin2hex(random_bytes(6));

        if ($nested) {
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
        } else {
            $this->pdo->beginTransaction();
        }

        try {
            $result = $callback();

            if ($nested) {
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            } else {
                $this->pdo->commit();
            }

            return $result;
        } catch (Throwable $exception) {
            if ($nested) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    /**
     * Encodes an associative structure as a JSON object string (never '[]' for empty arrays).
     *
     * @param array<mixed> $data
     */
    protected function encodeJsonObject(array $data): string
    {
        $payload = $data === [] ? new stdClass() : $data;

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Encodes any JSON array/object safely without forcing empty lists to objects.
     *
     * @param array<mixed> $data
     */
    protected function encodeJsonValue(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Computes a deterministic SHA-256 hash independent of object key order in MySQL JSON columns.
     *
     * @param array<mixed> $data
     */
    protected function canonicalJsonHash(array $data): string
    {
        $normalized = $this->sortKeysRecursively($data);
        $encoded = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $encoded);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJsonObject(string $rawJson): array
    {
        try {
            $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('JSON inválido almacenado en base de datos.', 0, $exception);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Resolves a key against an explicit SQL whitelist mapping.
     *
     * @param array<string, string> $whitelist
     */
    protected function resolveMappedWhitelist(string $key, array $whitelist, string $fieldName): string
    {
        if (!array_key_exists($key, $whitelist)) {
            throw new InvalidArgumentException(
                sprintf('Valor no permitido para %s: "%s".', $fieldName, $key)
            );
        }

        return $whitelist[$key];
    }

    /**
     * Validates a scalar value against an explicit list of allowed values.
     *
     * @param list<string> $allowed
     */
    protected function assertInWhitelist(string $value, array $allowed, string $fieldName): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException(
                sprintf('Valor fuera de lista blanca para %s: "%s".', $fieldName, $value)
            );
        }

        return $value;
    }

    /**
     * Validates pagination boundaries for LIMIT/OFFSET queries.
     *
     * @return array{0: int, 1: int}
     */
    protected function validatePagination(int $limit, int $offset, int $maxLimit = 200): array
    {
        if ($limit < 1 || $limit > $maxLimit) {
            throw new InvalidArgumentException(
                sprintf('El parámetro limit debe estar entre 1 y %d (recibido: %d).', $maxLimit, $limit)
            );
        }

        if ($offset < 0) {
            throw new InvalidArgumentException(
                sprintf('El parámetro offset no puede ser negativo (recibido: %d).', $offset)
            );
        }

        return [$limit, $offset];
    }

    private function sortKeysRecursively(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);
        foreach ($value as $k => $v) {
            $value[$k] = $this->sortKeysRecursively($v);
        }

        if (!$isList) {
            ksort($value);
        }

        return $value;
    }
}
