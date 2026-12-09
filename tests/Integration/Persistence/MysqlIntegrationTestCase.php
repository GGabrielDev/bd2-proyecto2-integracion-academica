<?php

declare(strict_types=1);

namespace Tests\Integration\Persistence;

use App\Infrastructure\Database\PdoFactory;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Base test case for Level 2 persistence integration tests against real MySQL 8.4 LTS.
 */
abstract class MysqlIntegrationTestCase extends TestCase
{
    private static ?PDO $sharedPdo = null;
    private static ?string $unavailableReason = null;
    private static bool $schemaBootstrapped = false;

    protected PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();

        $pdo = $this->resolveMysqlConnection();
        if ($pdo === null) {
            self::markTestSkipped(self::$unavailableReason ?? 'MySQL 8.4 LTS de integración no disponible.');
        }

        $this->pdo = $pdo;
        $this->ensureSchemaAndSeeds();
        $this->resetTransactionalData();
    }

    protected function resolveMysqlConnection(): ?PDO
    {
        if (self::$sharedPdo instanceof PDO) {
            return self::$sharedPdo;
        }

        if (self::$unavailableReason !== null) {
            return null;
        }

        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            self::$unavailableReason = 'Extensión pdo_mysql no disponible en este entorno PHP CLI.';
            return null;
        }

        $host = $this->env('TEST_DB_HOST', $this->env('DB_HOST', '127.0.0.1'));
        $port = (int) $this->env('TEST_DB_PORT', $this->env('DB_PORT', '3307'));
        $database = $this->env('TEST_DB_DATABASE', $this->env('DB_DATABASE', 'integracion_academica_test'));
        $username = $this->env('TEST_DB_USERNAME', $this->env('DB_USERNAME', 'uneg_test'));
        $password = $this->env('TEST_DB_PASSWORD', $this->env('DB_PASSWORD', 'REEMPLAZAR_CLAVE_TEST_SEGURA'));

        try {
            $pdo = PdoFactory::createFromConfig([
                'host' => $host,
                'port' => $port,
                'database' => $database,
                'username' => $username,
                'password' => $password,
                'charset' => 'utf8mb4',
            ]);

            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            if (version_compare($version, '8.0.0', '<')) {
                self::$unavailableReason = sprintf('Se requiere MySQL 8.4 LTS (detectado: %s).', $version);
                return null;
            }

            self::$sharedPdo = $pdo;
            return self::$sharedPdo;
        } catch (Throwable $exception) {
            self::$unavailableReason = sprintf(
                'No se pudo conectar a MySQL 8.4 de integración (%s:%d/%s): %s',
                $host,
                $port,
                $database,
                $exception->getMessage()
            );

            return null;
        }
    }

    protected function ensureSchemaAndSeeds(): void
    {
        if (self::$schemaBootstrapped) {
            return;
        }

        $rootDir = dirname(__DIR__, 3);
        $tableCount = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()"
        )->fetchColumn();

        if ($tableCount < 13) {
            $this->executeSqlFile($rootDir . '/database/migrations/001_schema_uneg.sql');
        }

        $this->executeSqlFile($rootDir . '/database/seeds/001_seed_uneg.sql');
        $this->executeSqlFile($rootDir . '/database/seeds/002_seed_dev_users.sql');
        self::$schemaBootstrapped = true;
    }

    protected function resetTransactionalData(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([
            'auditoria_eventos',
            'reportes_archivados',
            'calificacion_historial',
            'ingesta_eventos',
            'ingesta_lotes',
            'calificaciones',
            'inscripciones',
            'estudiantes',
        ] as $table) {
            $this->pdo->exec(sprintf('TRUNCATE TABLE `%s`', $table));
        }

        $this->pdo->exec("DELETE FROM usuarios WHERE email NOT IN ('admin@uneg.local', 'operador@uneg.local', 'consulta@uneg.local')");
        $this->pdo->exec("DELETE FROM sistemas_fuente WHERE codigo NOT IN ('ext_admision', 'ext_bienestar', 'ext_registro', 'ext_lms')");
        $this->pdo->exec("DELETE FROM almacenamientos WHERE codigo NOT IN ('local_default', 's3_compatible_standby', 'remote_http_standby')");
        $this->pdo->exec("DELETE FROM periodos_academicos WHERE codigo NOT IN ('2026-I', 'CIVA-2026', '2026-T1', '2026-M1')");
        $this->pdo->exec("DELETE FROM asignaturas WHERE codigo NOT IN ('INF-4214', 'INF-4215', 'MAT-1113', 'INF-5900', 'DHU-0001', 'DHU-0002')");
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $this->executeSqlFile(dirname(__DIR__, 3) . '/database/seeds/001_seed_uneg.sql');
    }

    /**
     * @return array<string, mixed>
     */
    protected function loadJsonFixture(string $relativePath): array
    {
        $path = dirname(__DIR__, 2) . '/Fixtures/' . ltrim($relativePath, '/');
        $raw = file_get_contents($path);
        self::assertIsString($raw, sprintf('No se pudo leer fixture %s', $path));

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    protected function lookupSourceId(string $codigo): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM sistemas_fuente WHERE codigo = :codigo LIMIT 1');
        $stmt->execute([':codigo' => $codigo]);
        $id = $stmt->fetchColumn();
        self::assertNotFalse($id, sprintf('Fuente semilla no encontrada: %s', $codigo));

        return (int) $id;
    }

    /**
     * Recursively collects all table access nodes from an EXPLAIN FORMAT=JSON payload.
     *
     * @param array<string, mixed> $explainTree
     * @return list<array<string, mixed>>
     */
    protected function extractExplainTables(array $explainTree): array
    {
        $tables = [];
        $walker = static function (mixed $node) use (&$walker, &$tables): void {
            if (!is_array($node)) {
                return;
            }
            if (isset($node['table']) && is_array($node['table'])) {
                $tables[] = $node['table'];
            }
            foreach ($node as $key => $child) {
                if ($key !== 'table' && is_array($child)) {
                    $walker($child);
                }
            }
        };

        $walker($explainTree);

        return $tables;
    }

    /**
     * @param array<string, mixed> $explainTree
     * @return array<string, mixed>|null
     */
    protected function findExplainTable(array $explainTree, string $tableAlias): ?array
    {
        foreach ($this->extractExplainTables($explainTree) as $table) {
            if (($table['table_name'] ?? null) === $tableAlias) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Refreshes InnoDB persistent statistics before EXPLAIN FORMAT=JSON index assertions.
     */
    protected function refreshOptimizerStats(): void
    {
        $stmt = $this->pdo->query(
            'ANALYZE TABLE estudiantes, inscripciones, calificaciones, asignaturas, periodos_academicos'
        );
        if ($stmt !== false) {
            $stmt->fetchAll();
        }
    }

    private function executeSqlFile(string $path): void
    {
        $sql = file_get_contents($path);
        self::assertIsString($sql, sprintf('No se pudo leer el archivo SQL: %s', $path));

        $lines = preg_split('/\R/', $sql) ?: [];
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleaned[] = $line;
        }

        $statements = array_filter(
            array_map('trim', explode(';', implode("\n", $cleaned))),
            static fn (string $stmt): bool => $stmt !== ''
        );

        foreach ($statements as $statement) {
            $this->pdo->exec($statement);
        }
    }

    private function env(string $key, string $default): string
    {
        if (array_key_exists($key, $_ENV) && (string) $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }

        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }

        return $default;
    }
}
