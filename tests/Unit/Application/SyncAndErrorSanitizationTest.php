<?php

declare(strict_types=1);

namespace Tests\Unit\Application;

use App\Application\UseCases\Sync\SourceSyncContext;
use App\Application\UseCases\Sync\SourceSyncTarget;
use App\Domain\Contract\HttpSourceResponse;
use App\Domain\Contract\SourceHttpClientInterface;
use App\Domain\Exception\AdaptationException;
use App\Domain\Model\EntidadIngesta;
use App\Domain\Model\EstadoEventoIngesta;
use App\Domain\Model\EstadoInscripcion;
use App\Domain\Model\EstadoLoteIngesta;
use App\Infrastructure\Persistence\Ingestion\PdoBatchEventStore;
use App\Infrastructure\Persistence\PdoAdminRepository;
use App\Infrastructure\Persistence\PdoIngestionRepository;
use App\Infrastructure\Storage\ArchiveStorageFactory;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SyncAndErrorSanitizationTest extends TestCase
{
    public function testIngestionAndEnrollmentEnumsMatchDatabaseSchemaContracts(): void
    {
        self::assertSame(
            ['inscrito', 'retirado', 'aprobado', 'reprobado', 'abandono', 'observacion_ob'],
            EstadoInscripcion::values()
        );
        self::assertSame(
            ['estudiante', 'beneficio_socioeconomico', 'asignatura', 'periodo', 'inscripcion', 'calificacion', 'acta_xml'],
            EntidadIngesta::values()
        );
        self::assertSame(
            ['integrado', 'advertencia_adaptacion', 'error_adaptacion', 'dependencia_faltante', 'omitido_precedencia'],
            EstadoEventoIngesta::values()
        );
        self::assertSame(
            ['completado', 'completado_con_advertencias', 'parcial_con_errores', 'fallido'],
            EstadoLoteIngesta::values()
        );
    }

    public function testSourceSyncContextDoesNotExposeInternalUrlInHttpErrorDetails(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $httpClient = new class implements SourceHttpClientInterface {
            public function fetch(string $url, array $headers = [], array $query = []): HttpSourceResponse
            {
                return new HttpSourceResponse(503, [], '{"error":true}', 'application/json');
            }
        };

        $context = new SourceSyncContext(
            new PdoIngestionRepository($pdo),
            new PdoAdminRepository($pdo),
            $httpClient,
            new ArchiveStorageFactory(),
            new NullLogger(),
        );

        try {
            $context->fetchJsonPayload('http://internal-secret-host:8080/mock/ext-admision/v1/applicants?token=abc', [], [], 'ext_admision-v1');
            self::fail('Se esperaba AdaptationException ante HTTP 503.');
        } catch (AdaptationException $e) {
            self::assertSame('external_http_error', $e->getReasonCode());
            self::assertSame(503, $e->getDetails()['status_code'] ?? null);
            self::assertArrayNotHasKey('url', $e->getDetails());
        }
    }

    public function testSanitizeUnexpectedErrorPayloadHidesRawSqlAndInternalMessages(): void
    {
        $pdoEx = new PDOException("SQLSTATE[HY000]: General error: 1265 Data truncated for column 'estado_inscripcion' in /var/www/html/backend/src/Repo.php");
        $sanitized = PdoBatchEventStore::sanitizeUnexpectedErrorDetails($pdoEx, 'unexpected_item_error', 'Error interno al procesar el registro.');

        self::assertSame('unexpected_item_error', $sanitized['reason']);
        self::assertSame('Error interno al procesar el registro.', $sanitized['message']);
        $encoded = json_encode($sanitized, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('SQLSTATE', $encoded);
        self::assertStringNotContainsString('Data truncated', $encoded);
        self::assertStringNotContainsString('/var/www/html', $encoded);
    }

    public function testSourceSyncTargetValueObjectEncapsulatesSyncRequestParameters(): void
    {
        $target = new SourceSyncTarget(
            fuente: ['id' => 1, 'codigo' => 'ext_admision'],
            config: ['endpoints' => ['applicants' => '/mock/ext-admision/v1/applicants']],
            baseUrl: 'http://web',
            headers: ['Authorization' => 'Bearer test'],
            query: ['incluir_rotos' => '0'],
        );

        self::assertSame(1, $target->fuenteId());
        self::assertSame('http://web/mock/ext-admision/v1/applicants', $target->endpointUrl('applicants', '/fallback'));
    }

    public function testNginx413JsonResponseMatchesStandardApiErrorContract(): void
    {
        $nginxConf = file_get_contents(dirname(__DIR__, 3) . '/deploy/web/nginx.conf');
        self::assertIsString($nginxConf);
        self::assertMatchesRegularExpression("/return 413 '([^']+)';/", $nginxConf);
        preg_match("/return 413 '([^']+)';/", $nginxConf, $matches);
        $decoded = json_decode($matches[1] ?? '', true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($decoded['error'] ?? null);
        self::assertSame(413, $decoded['status'] ?? null);
        self::assertIsString($decoded['message'] ?? null);
        self::assertIsArray($decoded['details'] ?? null);
    }
}
