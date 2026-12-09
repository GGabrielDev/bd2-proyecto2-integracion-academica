<?php

declare(strict_types=1);

namespace Tests\Unit\Storage;

use App\Domain\Exception\StorageException;
use App\Infrastructure\Storage\EnvSecretResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvSecretResolverTest extends TestCase
{
    public function testResolvesValidEnvReferencesWithoutExposingSecrets(): void
    {
        $resolver = new EnvSecretResolver([
            'ARCHIVE_S3_ENDPOINT' => 'https://minio.uneg.local:9000',
            'ARCHIVE_S3_BUCKET' => 'acervo-uneg',
            'ARCHIVE_S3_REGION' => 'us-east-1',
            'ARCHIVE_S3_ACCESS_KEY' => 'AKIATESTKEY',
            'ARCHIVE_S3_SECRET_KEY' => 'SUPER_SECRET_VALUE_XYZ',
        ]);

        $config = $resolver->decodeAndValidateConfig(
            '{"endpoint_env":"ARCHIVE_S3_ENDPOINT","bucket_env":"ARCHIVE_S3_BUCKET","region_env":"ARCHIVE_S3_REGION","access_key_env":"ARCHIVE_S3_ACCESS_KEY","secret_env":"ARCHIVE_S3_SECRET_KEY"}',
            's3_compatible',
        );

        self::assertSame('https://minio.uneg.local:9000', $resolver->resolveConfigKey($config, 'endpoint_env', 's3_compatible'));
        self::assertSame('acervo-uneg', $resolver->resolveConfigKey($config, 'bucket_env', 's3_compatible'));
        self::assertSame('SUPER_SECRET_VALUE_XYZ', $resolver->resolveConfigKey($config, 'secret_env', 's3_compatible'));
    }

    /**
     * @param array<string, mixed> $invalidConfig
     */
    #[DataProvider('plaintextSecretAndRigidPathProvider')]
    public function testRejectsPlaintextSecretsAndRigidOsPathsInConfigJson(
        string $driver,
        array $invalidConfig,
        string $sensitiveSubstring,
    ): void {
        $resolver = new EnvSecretResolver();

        try {
            $resolver->validateConfig($invalidConfig, $driver);
            self::fail('Se esperaba StorageException por configuración insegura.');
        } catch (StorageException $exception) {
            self::assertSame('invalid_storage_config', $exception->getReasonCode());
            if ($sensitiveSubstring !== '') {
                self::assertStringNotContainsString($sensitiveSubstring, $exception->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function plaintextSecretAndRigidPathProvider(): array
    {
        return [
            'plaintext secret key' => [
                's3_compatible',
                ['secret' => 'plaintext-secret-999', 'bucket_env' => 'ARCHIVE_S3_BUCKET'],
                'plaintext-secret-999',
            ],
            'plaintext token key' => [
                'remote_http',
                ['base_url_env' => 'ARCHIVE_REMOTE_HTTP_BASE_URL', 'token' => 'Bearer raw-token-123'],
                'raw-token-123',
            ],
            'plaintext access_key' => [
                's3_compatible',
                ['access_key' => 'AKIA_RAW_KEY', 'secret_env' => 'ARCHIVE_S3_SECRET_KEY'],
                'AKIA_RAW_KEY',
            ],
            'plaintext value inside secret_env' => [
                's3_compatible',
                ['secret_env' => 'not-an-env-var-secret'],
                'not-an-env-var-secret',
            ],
            'rigid unix path in base_path' => [
                'local_mount',
                ['base_path' => '/mnt/acervo-archivos'],
                '',
            ],
            'rigid unix path inside base_path_env' => [
                'local_mount',
                ['base_path_env' => '/var/www/acervo'],
                '',
            ],
            'rigid windows path' => [
                'local_mount',
                ['path_env' => 'C:\\acervo\\archivos'],
                '',
            ],
            'embedded credentials url in nested config' => [
                'remote_http',
                ['nested' => ['uri' => 'https://user:pass123@remote.local/archive']],
                'pass123',
            ],
        ];
    }

    public function testThrowsWhenRequiredEnvVariableIsMissing(): void
    {
        $resolver = new EnvSecretResolver([]);

        $this->expectException(StorageException::class);
        $resolver->resolve('ARCHIVE_REMOTE_HTTP_TOKEN', 'remote_http');
    }
}
