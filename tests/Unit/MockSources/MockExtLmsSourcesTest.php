<?php

declare(strict_types=1);

namespace Tests\Unit\MockSources;

use App\Http\Security\AuthUser;
use App\Http\Security\Role;
use App\Http\Security\SessionCookieManager;
use App\MockSources\MockConfigStore;
use DI\Container;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

final class MockExtLmsSourcesTest extends TestCase
{
    private const string TEST_SECRET = 'mock-lms-unit-test-secret-32chars!!';
    private string $tempConfigFile;
    private SessionCookieManager $cookieManager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempConfigFile = sys_get_temp_dir() . '/uneg_mock_lms_test_' . bin2hex(random_bytes(6)) . '.json';
        $this->cookieManager = new SessionCookieManager(self::TEST_SECRET);
    }

    protected function tearDown(): void
    {
        if (is_file($this->tempConfigFile)) {
            @unlink($this->tempConfigFile);
        }
        parent::tearDown();
    }

    public function testLmsV1GradesReturnsValidHeterogeneousScale0To100Payload(): void
    {
        $app = $this->createApp();
        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-lms/v1/grades')
        );
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ext_lms-v1', $body['source_version']);
        self::assertGreaterThanOrEqual(3, count($body['items']));

        $first = $body['items'][0];
        self::assertSame('V-28456789', $first['student_dni']);
        self::assertSame('INF-4214', $first['course_code']);
        self::assertSame('0-100', $first['scale']);
        self::assertSame(78.5, $first['score_pct']);
        self::assertArrayNotHasKey('renamed_grade_pct', $first);
    }

    public function testLmsV1GradesRenamesScorePctWhenQueryParamOrLiveConfigIsActive(): void
    {
        $app = $this->createApp();

        $queryResponse = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/mock/ext-lms/v1/grades')
                ->withQueryParams(['simular_cambio_atributo' => '1'])
        );
        $queryBody = json_decode((string) $queryResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('score_pct', $queryBody['items'][0]);
        self::assertSame(78.5, $queryBody['items'][0]['renamed_grade_pct']);

        // Enable live toggle via POST /api/v1/mock/config
        $configBody = (new StreamFactory())->createStream(json_encode([
            'simular_cambio_atributo' => true,
        ], JSON_THROW_ON_ERROR));
        $configResponse = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('POST', '/api/v1/mock/config')
                ->withCookieParams([
                    SessionCookieManager::DEFAULT_COOKIE_NAME => $this->cookieManager->createToken(
                        new AuthUser(1, 'Operador Mock', 'operador@uneg.local', Role::OPERADOR_INTEGRACION)
                    ),
                ])
                ->withHeader('Content-Type', 'application/json')
                ->withBody($configBody)
        );
        self::assertSame(200, $configResponse->getStatusCode());

        // Subsequent GET without query param reflects live toggle
        $liveBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-lms/v1/grades')
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertArrayNotHasKey('score_pct', $liveBody['items'][0]);
        self::assertSame(78.5, $liveBody['items'][0]['renamed_grade_pct']);

        // Explicit query param = 0 overrides live toggle
        $overrideBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/mock/ext-lms/v1/grades')
                    ->withQueryParams(['simular_cambio_atributo' => '0'])
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame(78.5, $overrideBody['items'][0]['score_pct']);
        self::assertArrayNotHasKey('renamed_grade_pct', $overrideBody['items'][0]);
    }

    public function testLmsV1GradesIncludesBrokenRecordsWhenIncluirRotosIsEnabled(): void
    {
        $app = $this->createApp();
        $baseline = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-lms/v1/grades')
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $brokenBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/mock/ext-lms/v1/grades')
                    ->withQueryParams(['incluir_rotos' => '1'])
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertGreaterThan(count($baseline['items']), count($brokenBody['items']));
        self::assertContains('', array_column($brokenBody['items'], 'student_dni'));
    }

    public function testLmsV2GradesReturnsNestedScale0To20PayloadAndSupportsToggles(): void
    {
        $app = $this->createApp();

        $validResponse = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-lms/v2/grades')
        );
        $validBody = json_decode((string) $validResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $validResponse->getStatusCode());
        self::assertSame('ext_lms-v2', $validBody['source_version']);
        $first = $validBody['items'][0];
        self::assertSame('V-28456789', $first['learner']['dni']);
        self::assertSame('0-20', $first['summary']['grade_scale']);
        self::assertSame(15.7, $first['summary']['final_score']);
        self::assertSame(99, $first['proctoring_score']);

        $renamedBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/mock/ext-lms/v2/grades')
                    ->withQueryParams(['simular_cambio_atributo' => '1'])
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertArrayNotHasKey('final_score', $renamedBody['items'][0]['summary']);
        self::assertSame(15.7, $renamedBody['items'][0]['summary']['renamed_final_score']);

        $brokenBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/mock/ext-lms/v2/grades')
                    ->withQueryParams(['incluir_rotos' => '1'])
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertGreaterThan(count($validBody['items']), count($brokenBody['items']));
        $finalScores = array_map(
            static fn (array $item): mixed => $item['summary']['final_score'] ?? null,
            $brokenBody['items']
        );
        self::assertContains('pendiente', $finalScores);
        self::assertContains(25, $finalScores);
    }

    public function testLmsV2ActasXmlReturnsWellFormedExternalAcademicReportXml(): void
    {
        $app = $this->createApp();
        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-lms/v2/actas.xml')
        );
        $xmlString = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/xml; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertStringNotContainsString('<!DOCTYPE', strtoupper($xmlString));
        self::assertStringNotContainsString('<!ENTITY', strtoupper($xmlString));

        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xmlString, LIBXML_NONET | LIBXML_COMPACT);
        self::assertTrue($loaded);
        self::assertSame('externalAcademicReport', $dom->documentElement?->nodeName);
        self::assertSame('2026-I', $dom->documentElement?->getAttribute('term'));
        self::assertSame('0-20', $dom->documentElement?->getAttribute('scale'));

        $xpath = new DOMXPath($dom);
        self::assertSame('INF-4214', $xpath->evaluate('string(/externalAcademicReport/course/@code)'));
        self::assertSame('V-28456789', $xpath->evaluate('string(/externalAcademicReport/records/studentRecord[1]/@dni)'));
        self::assertSame('15.70', $xpath->evaluate('string(/externalAcademicReport/records/studentRecord[1]/score)'));

        // Attribute rename toggle on XML replaces <score> with <renamedScore>
        $renamedXml = (string) $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/mock/ext-lms/v2/actas.xml')
                ->withQueryParams(['simular_cambio_atributo' => '1'])
        )->getBody();
        $renamedDom = new DOMDocument();
        self::assertTrue($renamedDom->loadXML($renamedXml, LIBXML_NONET | LIBXML_COMPACT));
        $renamedXpath = new DOMXPath($renamedDom);
        self::assertSame(0, $renamedXpath->query('/externalAcademicReport/records/studentRecord/score')?->length);
        self::assertGreaterThanOrEqual(
            1,
            $renamedXpath->query('/externalAcademicReport/records/studentRecord/renamedScore')?->length
        );

        // Broken toggle on XML adds invalid studentRecord
        $brokenXml = (string) $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/mock/ext-lms/v2/actas.xml')
                ->withQueryParams(['incluir_rotos' => '1'])
        )->getBody();
        $brokenDom = new DOMDocument();
        self::assertTrue($brokenDom->loadXML($brokenXml, LIBXML_NONET | LIBXML_COMPACT));
        $brokenXpath = new DOMXPath($brokenDom);
        self::assertGreaterThan(
            $xpath->query('/externalAcademicReport/records/studentRecord')?->length ?? 0,
            $brokenXpath->query('/externalAcademicReport/records/studentRecord')?->length ?? 0
        );
    }

    /**
     * @return App<Container>
     */
    private function createApp(): App
    {
        $factory = require dirname(__DIR__, 3) . '/backend/config/app.php';

        /** @var App<Container> $app */
        $app = $factory([
            LoggerInterface::class => new NullLogger(),
            MockConfigStore::class => new MockConfigStore($this->tempConfigFile),
            SessionCookieManager::class => $this->cookieManager,
        ]);

        return $app;
    }
}
