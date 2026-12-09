<?php

declare(strict_types=1);

namespace Tests\Unit\MockSources;

use App\MockSources\MockConfigStore;
use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class MockExternalJsonSourcesTest extends TestCase
{
    private string $tempConfigFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempConfigFile = sys_get_temp_dir() . '/uneg_mock_ext_test_' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->tempConfigFile)) {
            @unlink($this->tempConfigFile);
        }
        parent::tearDown();
    }

    public function testAdmisionApplicantsReturnsHeterogeneousExternalJson(): void
    {
        $app = $this->createApp();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-admision/v1/applicants');
        $response = $app->handle($request);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('ext_admision-v1', $body['source_version']);
        self::assertGreaterThanOrEqual(2, count($body['items']));

        $first = $body['items'][0];
        self::assertSame('V-28456789', $first['student_dni']);
        self::assertSame('POZ', $first['campus_code']);
        self::assertSame('enrolled_active', $first['academic_status']);
        self::assertArrayHasKey('emergency_contact', $first);

        $dnis = array_column($body['items'], 'student_dni');
        self::assertContains('V-27123456', $dnis);
        self::assertNotContains('', $dnis);
    }

    public function testAdmisionApplicantsIncludesBrokenRecordWhenIncluirRotosIsEnabled(): void
    {
        $app = $this->createApp();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/mock/ext-admision/v1/applicants')
            ->withQueryParams(['incluir_rotos' => '1']);
        $response = $app->handle($request);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        $dnis = array_column($body['items'], 'student_dni');
        self::assertContains('', $dnis);
    }

    public function testBienestarGrantsReturnsHeterogeneousExternalJsonAndBrokenToggle(): void
    {
        $app = $this->createApp();
        $validResponse = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-bienestar/v1/grants')
        );
        $validBody = json_decode((string) $validResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $validResponse->getStatusCode());
        self::assertSame('ext_bienestar-v1', $validBody['source_version']);
        self::assertSame('V-28456789', $validBody['items'][0]['citizen_id']);
        self::assertSame('excellence_scholarship', $validBody['items'][0]['grant_category']);
        self::assertSame(100, $validBody['items'][0]['coverage_pct']);

        $brokenResponse = $app->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', '/mock/ext-bienestar/v1/grants')
                ->withQueryParams(['incluir_rotos' => '1'])
        );
        $brokenBody = json_decode((string) $brokenResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(count($validBody['items']), count($brokenBody['items']));
        self::assertContains('', array_column($brokenBody['items'], 'citizen_id'));
    }

    public function testRegistroTermsCoursesAndEnrollmentsReturnHeterogeneousExternalJson(): void
    {
        $app = $this->createApp();

        $termsBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-registro/v1/terms')
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('ext_registro-v1', $termsBody['source_version']);
        self::assertContains('2026-I', array_column($termsBody['items'], 'term_code'));
        self::assertContains('CIVA-2026', array_column($termsBody['items'], 'term_code'));

        $coursesBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-registro/v1/courses')
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('ext_registro-v1', $coursesBody['source_version']);
        $courseCodes = array_column($coursesBody['items'], 'course_code');
        self::assertContains('INF-4214', $courseCodes);
        self::assertContains('DHU-0001', $courseCodes);

        $enrollmentsBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())->createServerRequest('GET', '/mock/ext-registro/v1/enrollments')
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertSame('ext_registro-v1', $enrollmentsBody['source_version']);
        self::assertSame('V-28456789', $enrollmentsBody['items'][0]['student_dni']);
        self::assertSame('INF-4214', $enrollmentsBody['items'][0]['course_code']);
        self::assertSame(1, $enrollmentsBody['items'][0]['attempt']);

        $brokenEnrollmentsBody = json_decode(
            (string) $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/mock/ext-registro/v1/enrollments')
                    ->withQueryParams(['incluir_rotos' => '1'])
            )->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertGreaterThan(count($enrollmentsBody['items']), count($brokenEnrollmentsBody['items']));
        self::assertContains('', array_column($brokenEnrollmentsBody['items'], 'student_dni'));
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
        ]);

        return $app;
    }
}
