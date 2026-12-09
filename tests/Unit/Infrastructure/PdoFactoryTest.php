<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure;

use App\Infrastructure\Database\PdoFactory;
use InvalidArgumentException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

final class PdoFactoryTest extends TestCase
{
    public function testDefaultMysqlOptionsEnforceHardenedPdoSettings(): void
    {
        $options = PdoFactory::defaultOptions(isMysql: true);

        self::assertSame(false, $options[PDO::ATTR_EMULATE_PREPARES]);
        self::assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE]);
        self::assertSame(PDO::FETCH_ASSOC, $options[PDO::ATTR_DEFAULT_FETCH_MODE]);
        self::assertSame(false, $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS]);
    }

    public function testBuildMysqlDsnFormatsValidConfiguration(): void
    {
        $dsn = PdoFactory::buildMysqlDsn([
            'host' => 'db',
            'port' => 3306,
            'database' => 'integracion_academica',
            'charset' => 'utf8mb4',
        ]);

        self::assertSame('mysql:host=db;port=3306;dbname=integracion_academica;charset=utf8mb4', $dsn);
    }

    public function testCreateFromConfigRejectsMissingRequiredKeysWithoutLeakingPassword(): void
    {
        try {
            PdoFactory::createFromConfig([
                'host' => '',
                'database' => 'integracion_academica',
                'username' => 'app_user',
                'password' => 'SUPER_SECRET_PASSWORD_123',
            ]);
            self::fail('Expected InvalidArgumentException to be thrown');
        } catch (InvalidArgumentException $exception) {
            self::assertStringNotContainsString('SUPER_SECRET_PASSWORD_123', $exception->getMessage());
            self::assertStringContainsString('host', $exception->getMessage());
        }
    }

    public function testCreateFromDsnConfiguresNativePreparedStatementsAndFetchAssoc(): void
    {
        $pdo = PdoFactory::createFromDsn('sqlite::memory:');

        self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        self::assertSame(PDO::FETCH_ASSOC, $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE));

        $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
        $stmt = $pdo->prepare('INSERT INTO sample (label) VALUES (:label)');
        $stmt->execute([':label' => 'UNEG']);

        $row = $pdo->query('SELECT id, label FROM sample')->fetch();
        self::assertSame(['id' => 1, 'label' => 'UNEG'], $row);

        $this->expectException(PDOException::class);
        $pdo->query('SELECT * FROM tabla_inexistente');
    }
}
