<?php

declare(strict_types=1);

namespace App\Infrastructure\Database;

use InvalidArgumentException;
use PDO;

/**
 * Factory for hardened native MySQL 8.4 PDO connections without ORM magic.
 */
final class PdoFactory
{
    /**
     * @return array<int, mixed>
     */
    public static function defaultOptions(bool $isMysql = true): array
    {
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];

        if ($isMysql) {
            $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function buildMysqlDsn(array $config): string
    {
        $host = trim((string) ($config['host'] ?? ''));
        $database = trim((string) ($config['database'] ?? ''));
        $port = (int) ($config['port'] ?? 3306);
        $charset = trim((string) ($config['charset'] ?? 'utf8mb4'));

        if ($host === '' || $database === '') {
            throw new InvalidArgumentException(
                'Configuración de base de datos incompleta: se requieren "host" y "database".'
            );
        }

        if ($port <= 0) {
            $port = 3306;
        }

        if ($charset === '') {
            $charset = 'utf8mb4';
        }

        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function createFromConfig(array $config): PDO
    {
        $username = trim((string) ($config['username'] ?? ''));
        if ($username === '') {
            throw new InvalidArgumentException(
                'Configuración de base de datos incompleta: se requiere "username".'
            );
        }

        $dsn = self::buildMysqlDsn($config);
        $password = isset($config['password']) ? (string) $config['password'] : null;

        return self::createFromDsn($dsn, $username, $password);
    }

    /**
     * @param array<int, mixed> $extraOptions
     */
    public static function createFromDsn(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        array $extraOptions = [],
    ): PDO {
        $isMysql = str_starts_with(strtolower(trim($dsn)), 'mysql:');
        // Security-critical PDO attributes must always take precedence over caller overrides.
        $options = self::defaultOptions($isMysql) + $extraOptions;

        return new PDO($dsn, $username, $password, $options);
    }

    /**
     * @param array<string, mixed>|null $env
     */
    public static function fromEnvironment(?array $env = null): PDO
    {
        $source = $env ?? $_ENV;
        $read = static function (string $key, string $default = '') use ($source): string {
            if (array_key_exists($key, $source)) {
                return (string) $source[$key];
            }
            $val = getenv($key);

            return $val !== false ? $val : $default;
        };

        return self::createFromConfig([
            'host' => $read('DB_HOST'),
            'port' => (int) $read('DB_PORT', '3306'),
            'database' => $read('DB_DATABASE'),
            'username' => $read('DB_USERNAME'),
            'password' => $read('DB_PASSWORD'),
            'charset' => $read('DB_CHARSET', 'utf8mb4'),
        ]);
    }
}
