<?php

declare(strict_types=1);

namespace Tests\Integration\Http;

use App\Infrastructure\Xml\HardenedXmlParser;

/**
 * 14 TDD Level-2 HTTP integration tests (6V / 6I / 2L) running Slim 4 in-process
 * against real MySQL 8.4 LTS and real HTTP Guzzle calls to /mock/ext-* endpoints.
 */
final class HttpApiIntegrationTest extends SlimMysqlIntegrationTestCase
{
    public function testValid1PublicCatalogAndAggregatedStatisticsReturn200WithoutLoginAndExposeNoNominalData(): void
    {
        $operadorCookie = $this->loginAs('operador@uneg.local');
        $syncRes = $this->request('POST', '/api/v1/ingesta/sincronizar-todo', [], $operadorCookie);
        self::assertSame(200, $syncRes->getStatusCode());

        // Anonymous requests to public catalog and aggregated statistics -> 200
        $catalogRes = $this->request('GET', '/api/v1/academico/catalogo/unidades-curriculares?q=MySQL');
        self::assertSame(200, $catalogRes->getStatusCode());
        $catalogBody = $this->decodeJsonResponse($catalogRes);
        self::assertNotEmpty($catalogBody['items']);
        self::assertSame('INF-4214', $catalogBody['items'][0]['asignatura_codigo']);

        $lapsosRes = $this->request('GET', '/api/v1/academico/catalogo/lapsos');
        self::assertSame(200, $lapsosRes->getStatusCode());
        self::assertNotEmpty($this->decodeJsonResponse($lapsosRes)['items']);

        $perfRes = $this->request('GET', '/api/v1/academico/estadisticas/rendimiento-evaluaciones?periodo=2026-I');
        self::assertSame(200, $perfRes->getStatusCode());
        $perfBody = $this->decodeJsonResponse($perfRes);
        self::assertNotEmpty($perfBody['items']);
        self::assertArrayNotHasKey('cedula', $perfBody['items'][0]);
        self::assertArrayNotHasKey('nombres', $perfBody['items'][0]);
        self::assertArrayNotHasKey('apellidos', $perfBody['items'][0]);

        $compRes = $this->request('GET', '/api/v1/academico/estadisticas/competencias?periodo=2026-I');
        self::assertSame(200, $compRes->getStatusCode());
        $compBody = $this->decodeJsonResponse($compRes);
        self::assertNotEmpty($compBody['items']);
        self::assertArrayNotHasKey('cedula', $compBody['items'][0]);
    }

    public function testValid2OrderedFourSourceSyncViaHttpSourceClientPersistsCompleteUnegChainAndSnapshots(): void
    {
        $cookie = $this->loginAs('operador@uneg.local');
        $response = $this->request('POST', '/api/v1/ingesta/sincronizar-todo', [], $cookie);
        $body = $this->decodeJsonResponse($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ext_admision', 'ext_bienestar', 'ext_registro', 'ext_lms'], $body['order']);
        self::assertSame('ext_admision', $body['sources']['ext_admision']['sistema_fuente']);
        self::assertGreaterThanOrEqual(1, $body['sources']['ext_admision']['total_integrados']);
        self::assertGreaterThanOrEqual(
            2,
            (int) $body['sources']['ext_admision']['total_integrados'] + (int) $body['sources']['ext_admision']['total_advertencias']
        );
        self::assertGreaterThanOrEqual(1, $body['sources']['ext_bienestar']['total_integrados']);
        self::assertGreaterThanOrEqual(1, $body['sources']['ext_lms']['total_integrados'] + $body['sources']['ext_lms']['total_advertencias']);

        $studentRow = $this->pdo->query("SELECT cedula, beneficio_tipo_virtual FROM estudiantes WHERE cedula = 'V-28456789'")->fetch();
        self::assertIsArray($studentRow);
        self::assertSame('beca_excelencia', $studentRow['beneficio_tipo_virtual']);

        $grade = (int) $this->pdo->query(
            "SELECT c.nota_definitiva FROM calificaciones c
             INNER JOIN inscripciones i ON i.id = c.inscripcion_id
             INNER JOIN estudiantes e ON e.id = i.estudiante_id
             WHERE e.cedula = 'V-28456789' LIMIT 1"
        )->fetchColumn();
        self::assertSame(8, $grade);

        $snapshotCount = (int) $this->pdo->query('SELECT COUNT(*) FROM ingesta_lotes WHERE snapshot_sha256 IS NOT NULL')->fetchColumn();
        self::assertSame(4, $snapshotCount);
    }

    public function testValid3AuthenticatedConsultaCanFetchKardexJsonArt34AndEscapedKardexHtml(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $this->request('POST', '/api/v1/ingesta/sincronizar-todo', [], $opCookie);

        $consultaCookie = $this->loginAs('consulta@uneg.local');

        $meRes = $this->request('GET', '/api/v1/auth/me', null, $consultaCookie);
        self::assertSame(200, $meRes->getStatusCode());
        self::assertSame('consulta', $this->decodeJsonResponse($meRes)['user']['rol']);

        $kardexRes = $this->request('GET', '/api/v1/academico/estudiantes/V-28456789/kardex', null, $consultaCookie);
        self::assertSame(200, $kardexRes->getStatusCode());
        $kardex = $this->decodeJsonResponse($kardexRes);
        self::assertSame('V-28456789', $kardex['estudiante']['cedula']);
        self::assertEqualsWithDelta(8.0, $kardex['resumen']['indice_academico_art34'], 0.01);
        self::assertNotEmpty($kardex['historial_academico']);

        $htmlRes = $this->request('GET', '/api/v1/academico/estudiantes/V-28456789/kardex.html', null, $consultaCookie);
        self::assertSame(200, $htmlRes->getStatusCode());
        self::assertSame('text/html; charset=UTF-8', $htmlRes->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $htmlRes->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString("default-src 'none'", $htmlRes->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString('V-28456789', (string) $htmlRes->getBody());
    }

    public function testValid4ConsultaBeneficiosCompetenciasAndExportActaJsonXmlCsv(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $this->request('POST', '/api/v1/ingesta/sincronizar-todo', [], $opCookie);

        $consultaCookie = $this->loginAs('consulta@uneg.local');

        $benRes = $this->request('GET', '/api/v1/academico/consultas/beneficios?tipo=beca_excelencia', null, $consultaCookie);
        self::assertSame(200, $benRes->getStatusCode());
        self::assertCount(1, $this->decodeJsonResponse($benRes)['items']);

        $compRes = $this->request('GET', '/api/v1/academico/consultas/competencias?periodo=2026-I&competencia=modelado-json', null, $consultaCookie);
        self::assertSame(200, $compRes->getStatusCode());
        self::assertNotEmpty($this->decodeJsonResponse($compRes)['items']);

        $xmlRes = $this->request('GET', '/api/v1/export/acta?asignatura=INF-4214&lapso=2026-I&format=xml', null, $consultaCookie);
        self::assertSame(200, $xmlRes->getStatusCode());
        self::assertSame('application/xml; charset=UTF-8', $xmlRes->getHeaderLine('Content-Type'));
        $xmlString = (string) $xmlRes->getBody();
        $dom = (new HardenedXmlParser())->validateActaUneg($xmlString);
        self::assertSame('actaAcademica', $dom->documentElement?->localName);

        $csvRes = $this->request('GET', '/api/v1/export/acta?asignatura=INF-4214&lapso=2026-I&format=csv', null, $consultaCookie);
        self::assertSame(200, $csvRes->getStatusCode());
        self::assertSame('text/csv; charset=UTF-8', $csvRes->getHeaderLine('Content-Type'));
        self::assertStringContainsString('V-28456789', (string) $csvRes->getBody());
    }

    public function testValid5ImportActaXmlInstitutionalAndExternalXmlUpdatesObToDefinitiveWithHistory(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $this->request('POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_admision'], $opCookie);
        $this->request('POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_registro'], $opCookie);

        // Registrar calificación inicial OB vía webhook
        $obPayload = $this->loadJsonFixture('valid/ext_lms-v1.json');
        $obPayload['result_kind'] = 'OB';
        unset($obPayload['score_pct']);
        $webhookRes = $this->request('POST', '/api/v1/ingesta/webhook/ext_lms', $obPayload, $opCookie);
        self::assertSame(200, $webhookRes->getStatusCode());
        $califId = (int) $this->decodeJsonResponse($webhookRes)['calificacion_id'];

        // Importar acta XML institucional UNEG cerrando OB -> 8
        $unegXml = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/valid/acta-academica-uneg.xml');
        $importRes = $this->request('POST', '/api/v1/import/acta-xml', null, $opCookie, ['Content-Type' => 'application/xml'], $unegXml);
        self::assertSame(200, $importRes->getStatusCode());

        $histRes = $this->request('GET', '/api/v1/academico/calificaciones/' . $califId . '/historial', null, $opCookie);
        self::assertSame(200, $histRes->getStatusCode());
        $histItems = $this->decodeJsonResponse($histRes)['items'];
        self::assertCount(1, $histItems);
        self::assertSame('OB', $histItems[0]['tipo_resultado_anterior']);
        self::assertSame('numerica', $histItems[0]['tipo_resultado_nueva']);
        self::assertSame(8, (int) $histItems[0]['nota_nueva']);

        // Importar XML externo heterogéneo (<externalAcademicReport>)
        $extXml = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/valid/ext_lms-v2-external.xml');
        $extRes = $this->request('POST', '/api/v1/import/acta-xml', ['xml' => $extXml], $opCookie);
        self::assertSame(200, $extRes->getStatusCode());
        self::assertSame('externalAcademicReport', $this->decodeJsonResponse($extRes)['formato_origen']);
    }

    public function testValid6ArchiveReportAndDownloadWithSha256IntegrityAndAdminEndpoints(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $this->request('POST', '/api/v1/ingesta/sincronizar-todo', [], $opCookie);

        $archiveRes = $this->request('POST', '/api/v1/reportes/archivar', [
            'tipo_reporte' => 'kardex',
            'formato' => 'html',
            'parametros' => ['cedula' => 'V-28456789'],
        ], $opCookie);
        self::assertSame(201, $archiveRes->getStatusCode());
        $archived = $this->decodeJsonResponse($archiveRes);
        self::assertNotEmpty($archived['uuid_reporte']);
        self::assertSame(64, strlen((string) $archived['checksum_sha256']));

        $downloadRes = $this->request('GET', '/api/v1/reportes/' . $archived['uuid_reporte'] . '/descargar', null, $opCookie);
        self::assertSame(200, $downloadRes->getStatusCode());
        self::assertSame('nosniff', $downloadRes->getHeaderLine('X-Content-Type-Options'));
        self::assertStringContainsString('attachment;', $downloadRes->getHeaderLine('Content-Disposition'));
        self::assertSame($archived['checksum_sha256'], hash('sha256', (string) $downloadRes->getBody()));

        $adminCookie = $this->loginAs('admin@uneg.local');
        self::assertSame(200, $this->request('GET', '/api/v1/sistemas-fuente', null, $adminCookie)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/v1/almacenamientos', null, $adminCookie)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/v1/auditoria', null, $adminCookie)->getStatusCode());

        $usersRes = $this->request('GET', '/api/v1/usuarios', null, $adminCookie);
        self::assertSame(200, $usersRes->getStatusCode());
        $users = $this->decodeJsonResponse($usersRes)['items'];
        self::assertArrayNotHasKey('password_hash', $users[0]);
    }

    public function testInvalid1AnonymousAccessToKardexConsultasAndExportsReturns401Json(): void
    {
        $protectedPaths = [
            ['GET', '/api/v1/auth/me'],
            ['GET', '/api/v1/academico/estudiantes/V-28456789/kardex'],
            ['GET', '/api/v1/academico/estudiantes/V-28456789/kardex.html'],
            ['GET', '/api/v1/academico/consultas/beneficios?tipo=beca_excelencia'],
            ['GET', '/api/v1/academico/consultas/competencias?competencia=sql-avanzado'],
            ['GET', '/api/v1/export/acta?asignatura=INF-4214&lapso=2026-I'],
        ];

        foreach ($protectedPaths as [$method, $path]) {
            $res = $this->request($method, $path);
            $body = $this->decodeJsonResponse($res);
            self::assertSame(401, $res->getStatusCode(), 'Se esperaba 401 en ' . $path);
            self::assertSame('application/json', $res->getHeaderLine('Content-Type'));
            self::assertTrue($body['error']);
            self::assertSame(401, $body['status']);
        }
    }

    public function testInvalid2RbacEnforcesRoleBoundariesAcrossConsultaOperadorAndAdmin(): void
    {
        $consultaCookie = $this->loginAs('consulta@uneg.local');
        $operadorCookie = $this->loginAs('operador@uneg.local');

        foreach ([
            ['POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_admision']],
            ['POST', '/api/v1/mock/config', ['simular_cambio_atributo' => true]],
            ['POST', '/api/v1/import/acta-xml', ['xml' => '<root/>']],
            ['GET', '/api/v1/auditoria', null],
        ] as [$method, $path, $payload]) {
            $res = $this->request($method, $path, $payload, $consultaCookie);
            self::assertSame(403, $res->getStatusCode(), 'consulta debe recibir 403 en ' . $path);
        }

        foreach ([
            ['GET', '/api/v1/usuarios', null],
            ['GET', '/api/v1/auditoria', null],
            ['POST', '/api/v1/almacenamientos', ['codigo' => 'x']],
        ] as [$method, $path, $payload]) {
            $res = $this->request($method, $path, $payload, $operadorCookie);
            self::assertSame(403, $res->getStatusCode(), 'operador_integracion debe recibir 403 en ' . $path);
        }
    }

    public function testInvalid3SilentAttributeChangeToggleProduces422AndLogsWithoutCorruptingDatabase(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $this->request('POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_admision'], $opCookie);
        $this->request('POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_registro'], $opCookie);

        // Activar simulación en vivo de cambio silencioso de atributo
        $toggleRes = $this->request('POST', '/api/v1/mock/config', ['simular_cambio_atributo' => true], $opCookie);
        self::assertSame(200, $toggleRes->getStatusCode());

        $syncRes = $this->request('POST', '/api/v1/ingesta/sincronizar', [
            'fuente' => 'ext_lms',
            'version' => 'v2',
        ], $opCookie);

        self::assertSame(422, $syncRes->getStatusCode());
        $errorBody = $this->decodeJsonResponse($syncRes);
        self::assertTrue($errorBody['error']);
        self::assertSame(422, $errorBody['status']);

        // Cero inserciones corruptas en calificaciones
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn());

        // Bitácora de eventos registra el fallo de adaptación
        $eventsRes = $this->request('GET', '/api/v1/ingesta/eventos?estado=error_adaptacion', null, $opCookie);
        self::assertSame(200, $eventsRes->getStatusCode());
        $events = $this->decodeJsonResponse($eventsRes)['items'];
        self::assertNotEmpty($events);
        self::assertSame('missing_required_field', $events[0]['motivo_error']);
    }

    public function testInvalid4WebhookRenamedRequiredFieldReturns422WithoutDatabaseMutation(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $renamedPayload = $this->loadJsonFixture('evolution/ext_lms-v1-renamed-required.json');

        $res = $this->request('POST', '/api/v1/ingesta/webhook/ext_lms', $renamedPayload, $opCookie);
        $body = $this->decodeJsonResponse($res);

        self::assertSame(422, $res->getStatusCode());
        self::assertTrue($body['error']);
        self::assertSame(422, $body['status']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM ingesta_eventos WHERE estado = 'error_adaptacion'")->fetchColumn());
    }

    public function testInvalid5ImportActaXmlBlocksXxeAndBillionLaughsWith400Json(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');

        foreach (['hostile/xxe-doctype-entity.xml', 'hostile/xxe-billion-laughs.xml'] as $fixture) {
            $xml = (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/' . $fixture);
            $res = $this->request('POST', '/api/v1/import/acta-xml', null, $opCookie, ['Content-Type' => 'application/xml'], $xml);
            $body = $this->decodeJsonResponse($res);

            self::assertSame(400, $res->getStatusCode(), 'Debe bloquear ' . $fixture);
            self::assertTrue($body['error']);
            self::assertSame('xxe_forbidden_construct', $body['details']['reason'] ?? null);
        }

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn());
    }

    public function testInvalid6LoginRateLimitingReturns429AndAdminRejectsPlaintextSecrets(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $fail = $this->request('POST', '/api/v1/auth/login', [
                'email' => 'consulta@uneg.local',
                'password' => 'wrong-' . bin2hex(random_bytes(8)),
            ]);
            self::assertSame(401, $fail->getStatusCode());
        }

        $blocked = $this->request('POST', '/api/v1/auth/login', [
            'email' => 'consulta@uneg.local',
            'password' => $this->testPasswordFor('consulta@uneg.local'),
        ]);
        self::assertSame(429, $blocked->getStatusCode());
        self::assertNotSame('', $blocked->getHeaderLine('Retry-After'));

        $adminCookie = $this->loginAs('admin@uneg.local');
        $badStorage = $this->request('POST', '/api/v1/almacenamientos', [
            'codigo' => 'bad_s3',
            'nombre' => 'Bad S3',
            'driver' => 's3_compatible',
            'base_uri' => 's3://bucket',
            'config_json' => ['secret_key' => 'non_env_' . bin2hex(random_bytes(6))],
        ], $adminCookie);
        self::assertSame(422, $badStorage->getStatusCode());
    }

    public function testBoundary1SyncLmsWithBrokenAndValidMixedItemsIsolatesErrorsAndRecordsWarnings(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');
        $this->request('POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_admision'], $opCookie);
        $this->request('POST', '/api/v1/ingesta/sincronizar', ['fuente' => 'ext_registro'], $opCookie);

        // ext_lms v2 con incluir_rotos=1: 2 válidos (uno con proctoring_score -> advertencia) + 2 rotos aislados
        $res = $this->request('POST', '/api/v1/ingesta/sincronizar', [
            'fuente' => 'ext_lms',
            'version' => 'v2',
            'incluir_rotos' => true,
        ], $opCookie);

        self::assertSame(200, $res->getStatusCode());
        $body = $this->decodeJsonResponse($res);
        self::assertSame('parcial_con_errores', $body['estado_lote']);
        self::assertSame(2, $body['total_errores']);
        self::assertGreaterThanOrEqual(1, $body['total_advertencias']);
        self::assertSame(2, (int) $this->pdo->query('SELECT COUNT(*) FROM calificaciones')->fetchColumn());
        self::assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM ingesta_eventos WHERE estado = 'error_adaptacion'")->fetchColumn());
    }

    public function testBoundary2OutOfOrderWebhookRecordsDependenciaFaltanteAndSqliFilterReturns422OrEmpty(): void
    {
        $opCookie = $this->loginAs('operador@uneg.local');

        $grantPayload = $this->loadJsonFixture('valid/ext_bienestar-v1.json');
        $grantPayload['citizen_id'] = 'V-99999999';
        $depRes = $this->request('POST', '/api/v1/ingesta/webhook/ext_bienestar', $grantPayload, $opCookie);

        self::assertSame(202, $depRes->getStatusCode());
        $depBody = $this->decodeJsonResponse($depRes);
        self::assertSame('dependencia_faltante', $depBody['status']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM estudiantes')->fetchColumn());

        // SQLi en sort debe rechazarse con 422 JSON estándar; en término FULLTEXT devuelve 200 vacío
        $sqli = $this->loadJsonFixture('hostile/sqli-filter-payloads.json');
        $badSortRes = $this->request(
            'GET',
            '/api/v1/academico/catalogo/unidades-curriculares?sort=' . rawurlencode((string) $sqli['order_by_params'][0])
        );
        self::assertSame(422, $badSortRes->getStatusCode());

        $safeSearchRes = $this->request(
            'GET',
            '/api/v1/academico/catalogo/unidades-curriculares?q=' . rawurlencode((string) $sqli['search_termino_params'][1])
        );
        self::assertSame(200, $safeSearchRes->getStatusCode());
        self::assertSame([], $this->decodeJsonResponse($safeSearchRes)['items']);

        $tokenOnlySearchRes = $this->request(
            'GET',
            '/api/v1/academico/catalogo/unidades-curriculares?q=' . rawurlencode((string) $sqli['search_termino_params'][0])
        );
        self::assertSame(200, $tokenOnlySearchRes->getStatusCode());
        self::assertLessThanOrEqual(1, count($this->decodeJsonResponse($tokenOnlySearchRes)['items']));
    }
}
