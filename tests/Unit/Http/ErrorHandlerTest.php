<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Domain\Exception\AdaptationException;
use App\Domain\Exception\StorageException;
use App\Domain\Exception\XmlSecurityException;
use App\Http\ErrorHandler;
use App\Http\JsonStderrLogger;
use JsonException;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpUnauthorizedException;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Stringable;

final class ErrorHandlerTest extends TestCase
{
    private function createSpyLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
    }

    public function testAdaptationExceptionProducesStandard422JsonAndStructuredLog(): void
    {
        $logger = $this->createSpyLogger();
        $handler = new ErrorHandler(new ResponseFactory(), $logger, productionMode: true);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/ingesta/webhook/ext_lms');

        $exception = AdaptationException::missingRequiredFields(
            source: 'ext_lms-v1',
            missingFields: ['score_pct'],
            unexpectedKeys: ['renamed_grade_pct'],
        );

        $response = $handler($request, $exception, false, true, true);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertTrue($body['error']);
        self::assertSame(422, $body['status']);
        self::assertStringContainsString('score_pct', $body['message']);
        self::assertSame('ext_lms-v1', $body['details']['source']);
        self::assertSame(['score_pct'], $body['details']['missing_fields']);
        self::assertSame(['renamed_grade_pct'], $body['details']['unexpected_keys']);
        self::assertNotEmpty($body['details']['correlation_id']);

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame(422, $logger->records[0]['context']['status']);
    }

    public function testXmlSecurityAndJsonExceptionsMapToExpectedHttpStatuses(): void
    {
        $logger = $this->createSpyLogger();
        $handler = new ErrorHandler(new ResponseFactory(), $logger, productionMode: true);
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/v1/import/acta-xml');

        $xxeResponse = $handler($request, XmlSecurityException::forbiddenConstruct('<!DOCTYPE'), false, true, true);
        self::assertSame(400, $xxeResponse->getStatusCode());

        $tooLargeResponse = $handler($request, XmlSecurityException::payloadTooLarge(3_000_000, 2_097_152), false, true, true);
        self::assertSame(413, $tooLargeResponse->getStatusCode());

        $xsdResponse = $handler($request, XmlSecurityException::xsdValidationFailed(['Invalid element']), false, true, true);
        self::assertSame(422, $xsdResponse->getStatusCode());

        $jsonResponse = $handler($request, new JsonException('Syntax error'), false, true, true);
        $jsonBody = json_decode((string) $jsonResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(400, $jsonResponse->getStatusCode());
        self::assertTrue($jsonBody['error']);
        self::assertSame(400, $jsonBody['status']);
    }

    public function testSlimHttpExceptionsMapToStandardJsonFormat(): void
    {
        $logger = $this->createSpyLogger();
        $handler = new ErrorHandler(new ResponseFactory(), $logger, productionMode: true);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/academico/estudiantes/V-1/kardex');

        $r401 = $handler($request, new HttpUnauthorizedException($request), false, true, true);
        self::assertSame(401, $r401->getStatusCode());

        $r403 = $handler($request, new HttpForbiddenException($request), false, true, true);
        self::assertSame(403, $r403->getStatusCode());

        $r404 = $handler($request, new HttpNotFoundException($request), false, true, true);
        $b404 = json_decode((string) $r404->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(404, $r404->getStatusCode());
        self::assertSame(['error', 'status', 'message', 'details'], array_keys($b404));
    }

    public function testProductionModeHidesRawSqlErrorsFilesystemPathsAndStackTraces(): void
    {
        $logger = $this->createSpyLogger();
        $handler = new ErrorHandler(new ResponseFactory(), $logger, productionMode: true);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/academico/catalogo/unidades-curriculares');

        $pdoEx = new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'integracion_academica.secret_tbl' doesn't exist in /var/www/html/src/Repo.php");
        $response = $handler($request, $pdoEx, true, true, true);
        $rawBody = (string) $response->getBody();
        $body = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertTrue($body['error']);
        self::assertSame(500, $body['status']);
        self::assertStringNotContainsString('SQLSTATE', $rawBody);
        self::assertStringNotContainsString('secret_tbl', $rawBody);
        self::assertStringNotContainsString('/var/www', $rawBody);
        self::assertStringNotContainsString('trace', $rawBody);
        self::assertArrayHasKey('correlation_id', $body['details']);

        $storageEx = StorageException::ioFailure('local_mount', '/mnt/acervo-archivos/secret.json', 'Permission denied');
        $storageResp = $handler($request, $storageEx, true, true, true);
        $storageRaw = (string) $storageResp->getBody();
        self::assertSame(500, $storageResp->getStatusCode());
        self::assertStringNotContainsString('/mnt/acervo-archivos', $storageRaw);
        self::assertStringNotContainsString('Permission denied', $storageRaw);

        // Internal log must still capture the real failure for troubleshooting
        self::assertCount(2, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertStringContainsString('SQLSTATE', $logger->records[0]['context']['exception_message']);
    }

    public function testInternalFallbackRuntimeExceptionIsSanitizedInProduction(): void
    {
        $logger = $this->createSpyLogger();
        $handler = new ErrorHandler(new ResponseFactory(), $logger, productionMode: true);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/v1/health');

        $ex = new RuntimeException('DB_PASSWORD=supersecret failed at /srv/app/PdoFactory.php');
        $response = $handler($request, $ex, false, true, true);
        $raw = (string) $response->getBody();

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('supersecret', $raw);
        self::assertStringNotContainsString('/srv/app', $raw);
    }

    public function testJsonStderrLoggerWritesStructuredJsonLineToStream(): void
    {
        $stream = fopen('php://memory', 'wb+');
        self::assertIsResource($stream);

        $logger = new JsonStderrLogger($stream);
        $logger->error('Fallo de prueba', ['correlation_id' => 'abc123', 'status' => 500]);

        rewind($stream);
        $output = stream_get_contents($stream);
        fclose($stream);

        self::assertIsString($output);
        $decoded = json_decode(trim($output), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('error', $decoded['level']);
        self::assertSame('Fallo de prueba', $decoded['message']);
        self::assertSame('abc123', $decoded['context']['correlation_id']);
        self::assertArrayHasKey('timestamp', $decoded);
    }
}
