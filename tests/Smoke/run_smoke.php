<?php

declare(strict_types=1);

/**
 * Level-3 Post-Deploy Smoke Tests (<30s) for Hub de Integracion Academica UNEG.
 *
 * Environment variables (never hardcode real secrets in repo):
 *   SMOKE_BASE_URL             Target URL (default: http://localhost)
 *   SMOKE_AUTH_EMAIL           Authenticated user email (consulta/operador_integracion/admin)
 *   SMOKE_AUTH_PASSWORD        Authenticated user password (required for export XML check)
 *   SMOKE_AUTO_SYNC_FOR_EXPORT Optional "1" to run sincronizar-todo if DB has no grades yet
 *   SMOKE_INSECURE_TLS         Optional "1" for self-signed staging certificates
 *   SMOKE_TIMEOUT_SECONDS      Per-request timeout in seconds (default: 6)
 *   SMOKE_MAX_DURATION_SECONDS Total suite time budget in seconds (default: 30)
 */

require_once __DIR__ . '/SmokeHttpClient.php';

use Tests\Smoke\SmokeHttpClient;

$env = static function (string $key, string $default = ''): string {
    $fromEnv = $_ENV[$key] ?? getenv($key);

    return is_string($fromEnv) && trim($fromEnv) !== '' ? trim($fromEnv) : $default;
};

$baseUrl = $env('SMOKE_BASE_URL', 'http://localhost');
$authEmail = $env('SMOKE_AUTH_EMAIL');
$authPassword = $env('SMOKE_AUTH_PASSWORD');
$autoSyncForExport = in_array(strtolower($env('SMOKE_AUTO_SYNC_FOR_EXPORT', '0')), ['1', 'true', 'yes'], true);
$insecureTls = in_array(strtolower($env('SMOKE_INSECURE_TLS', '0')), ['1', 'true', 'yes'], true);
$requestTimeout = max(1.0, (float) $env('SMOKE_TIMEOUT_SECONDS', '6'));
$maxTotalSeconds = max(5.0, (float) $env('SMOKE_MAX_DURATION_SECONDS', '30'));

$client = new SmokeHttpClient($baseUrl, $requestTimeout, $insecureTls);
$suiteStart = microtime(true);

/** @var list<array{id: string, name: string, passed: bool, duration_ms: float, detail: string}> $results */
$results = [];

$decodeJson = static function (string $body, string $context): array {
    try {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException(sprintf('%s: JSON invalido (%s)', $context, $e->getMessage()));
    }
    if (!is_array($decoded)) {
        throw new RuntimeException(sprintf('%s: se esperaba objeto JSON.', $context));
    }

    return $decoded;
};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$runCheck = static function (string $id, string $name, callable $fn) use (&$results): void {
    $started = microtime(true);
    try {
        $detail = (string) $fn();
        $results[] = [
            'id' => $id,
            'name' => $name,
            'passed' => true,
            'duration_ms' => (microtime(true) - $started) * 1000,
            'detail' => $detail,
        ];
    } catch (Throwable $exception) {
        $results[] = [
            'id' => $id,
            'name' => $name,
            'passed' => false,
            'duration_ms' => (microtime(true) - $started) * 1000,
            'detail' => $exception->getMessage(),
        ];
    }
};

$healthHeaders = [];
$spaHeaders = [];
$exportHeaders = [];

// 1. GET /api/v1/health
$runCheck('SMOKE-01', 'GET /api/v1/health (API, MySQL 8.4 y ArchiveStorage)', static function () use ($client, $decodeJson, $assert, &$healthHeaders): string {
    $res = $client->request('GET', '/api/v1/health', null, ['Accept' => 'application/json'], false);
    $healthHeaders = $res['headers'];
    $assert($res['status'] === 200, 'Se esperaba HTTP 200 en /api/v1/health, recibido ' . $res['status']);
    $json = $decodeJson($res['body'], '/api/v1/health');
    $assert(($json['status'] ?? null) === 'ok', 'status != ok: ' . (string) ($json['status'] ?? 'null'));
    $assert(($json['checks']['database']['status'] ?? null) === 'ok', 'checks.database != ok');
    $assert(($json['checks']['storage']['status'] ?? null) === 'ok', 'checks.storage != ok');

    return 'status=ok, db=ok, storage=ok';
});

// 2. /mock/ext-* simulador heterogeneo (JSON + XML)
$runCheck('SMOKE-02', 'Simulador /mock/ext-* activo (4 fuentes JSON y XML)', static function () use ($client, $decodeJson, $assert): string {
    $jsonEndpoints = [
        '/mock/ext-admision/v1/applicants' => 'ext_admision-v1',
        '/mock/ext-bienestar/v1/grants' => 'ext_bienestar-v1',
        '/mock/ext-registro/v1/enrollments' => 'ext_registro-v1',
        '/mock/ext-lms/v2/grades' => 'ext_lms-v2',
    ];
    foreach ($jsonEndpoints as $path => $expectedVersion) {
        $res = $client->request('GET', $path, null, ['Accept' => 'application/json'], false);
        $assert($res['status'] === 200, sprintf('HTTP %d en %s', $res['status'], $path));
        $json = $decodeJson($res['body'], $path);
        $assert(($json['source_version'] ?? null) === $expectedVersion, 'source_version inesperada en ' . $path);
        $assert(!empty($json['items']) && is_array($json['items']), 'items vacio en ' . $path);
    }

    $xmlRes = $client->request('GET', '/mock/ext-lms/v2/actas.xml', null, ['Accept' => 'application/xml'], false);
    $assert($xmlRes['status'] === 200, 'HTTP ' . $xmlRes['status'] . ' en /mock/ext-lms/v2/actas.xml');
    $assert(str_contains($xmlRes['body'], '<externalAcademicReport'), 'XML externo sin <externalAcademicReport>');

    return '4 endpoints JSON + 1 XML activos';
});

// 3. SPA Frontend 200
$runCheck('SMOKE-03', 'SPA Frontend React/TS responde HTTP 200', static function () use ($client, $assert, &$spaHeaders): string {
    $res = $client->request('GET', '/', null, ['Accept' => 'text/html'], false);
    $spaHeaders = $res['headers'];
    $assert($res['status'] === 200, 'Se esperaba HTTP 200 en /, recibido ' . $res['status']);
    $contentType = strtolower(SmokeHttpClient::firstHeader($res['headers'], 'content-type'));
    $assert(str_contains($contentType, 'text/html'), 'Content-Type no es text/html: ' . $contentType);
    $assert(stripos($res['body'], 'UNEG') !== false || str_contains($res['body'], '<div id="root">'), 'HTML inesperado en SPA /');

    return 'HTTP 200 text/html';
});

// 4. Catalogo curricular y lapsos publicos 200
$runCheck('SMOKE-04', 'Catalogo curricular FULLTEXT y lapsos publicos 200', static function () use ($client, $decodeJson, $assert): string {
    $catRes = $client->request('GET', '/api/v1/academico/catalogo/unidades-curriculares?q=MySQL', null, ['Accept' => 'application/json'], false);
    $assert($catRes['status'] === 200, 'Catalogo HTTP ' . $catRes['status']);
    $catJson = $decodeJson($catRes['body'], 'catalogo');
    $assert(!empty($catJson['items']) && is_array($catJson['items']), 'Catalogo vacio para q=MySQL');
    $first = $catJson['items'][0];
    $assert(($first['asignatura_codigo'] ?? null) === 'INF-4214', 'Se esperaba INF-4214 en busqueda FULLTEXT MySQL');
    $assert(!array_key_exists('cedula', $first), 'Catalogo publico no debe exponer cedula');

    $lapsosRes = $client->request('GET', '/api/v1/academico/catalogo/lapsos', null, ['Accept' => 'application/json'], false);
    $assert($lapsosRes['status'] === 200, 'Lapsos HTTP ' . $lapsosRes['status']);
    $lapsosJson = $decodeJson($lapsosRes['body'], 'lapsos');
    $assert(!empty($lapsosJson['items']), 'Lapsos publicos vacios');

    return 'INF-4214 FULLTEXT + lapsos 200 OK';
});

// 5. Estadisticas agregadas publicas 200 (sin datos nominales)
$runCheck('SMOKE-05', 'Estadisticas agregadas publicas 200 (competencias y JSON_TABLE)', static function () use ($client, $decodeJson, $assert): string {
    foreach ([
        '/api/v1/academico/estadisticas/competencias?periodo=2026-I',
        '/api/v1/academico/estadisticas/rendimiento-evaluaciones?periodo=2026-I',
    ] as $path) {
        $res = $client->request('GET', $path, null, ['Accept' => 'application/json'], false);
        $assert($res['status'] === 200, sprintf('HTTP %d en %s', $res['status'], $path));
        $json = $decodeJson($res['body'], $path);
        $assert(array_key_exists('items', $json) && is_array($json['items']), 'Falta arreglo items en ' . $path);
        foreach ($json['items'] as $row) {
            $assert(is_array($row), 'Item invalido en ' . $path);
            $assert(!array_key_exists('cedula', $row) && !array_key_exists('nombres', $row), 'Fuga nominal en ' . $path);
        }
    }

    return 'Endpoints agregados 200 sin datos nominales';
});

// 6. Privacidad: Kardex anonimo bloqueado con 401 JSON
$runCheck('SMOKE-06', 'Privacidad: Kardex anonimo por cedula bloqueado (HTTP 401)', static function () use ($client, $decodeJson, $assert): string {
    foreach ([
        '/api/v1/academico/estudiantes/V-28456789/kardex',
        '/api/v1/academico/estudiantes/V-28456789/kardex.html',
    ] as $path) {
        $res = $client->request('GET', $path, null, ['Accept' => 'application/json'], false);
        $assert($res['status'] === 401, sprintf('Se esperaba HTTP 401 en %s, recibido %d', $path, $res['status']));
        $json = $decodeJson($res['body'], $path);
        $assert(($json['error'] ?? null) === true && ($json['status'] ?? null) === 401, 'Formato de error JSON invalido en ' . $path);
    }

    return 'Kardex JSON y HTML anonimo -> 401 JSON estandar';
});

// 7. Seguridad: Sincronizacion anonima bloqueada con 401 JSON
$runCheck('SMOKE-07', 'Seguridad: Sync y Mock Config anonimos bloqueados (HTTP 401)', static function () use ($client, $decodeJson, $assert): string {
    $syncRes = $client->postJson('/api/v1/ingesta/sincronizar-todo', [], [], false);
    $assert($syncRes['status'] === 401, 'Se esperaba HTTP 401 en sync anonimo, recibido ' . $syncRes['status']);
    $syncJson = $decodeJson($syncRes['body'], 'sync anonimo');
    $assert(($syncJson['error'] ?? null) === true && ($syncJson['status'] ?? null) === 401, 'Formato de error JSON invalido en sync');

    $cfgRes = $client->postJson('/api/v1/mock/config', ['simular_cambio_atributo' => false], [], false);
    $assert($cfgRes['status'] === 401, 'Se esperaba HTTP 401 en /mock/config anonimo, recibido ' . $cfgRes['status']);

    return 'sincronizar-todo y mock/config anonimos -> 401';
});

// 8. Exportacion XML autenticada (200 + XSD <actaAcademica>)
$runCheck('SMOKE-08', 'Login y exportacion XML institucional autenticada (HTTP 200)', static function () use (
    $client,
    $decodeJson,
    $assert,
    $authEmail,
    $authPassword,
    $autoSyncForExport,
    &$exportHeaders
): string {
    $assert(
        $authEmail !== '' && $authPassword !== '',
        'Faltan variables SMOKE_AUTH_EMAIL y SMOKE_AUTH_PASSWORD para validar export XML autenticado.'
    );

    $client->clearCookies();
    $loginRes = $client->postJson('/api/v1/auth/login', [
        'email' => $authEmail,
        'password' => $authPassword,
    ]);
    $assert($loginRes['status'] === 200, 'Login fallo con HTTP ' . $loginRes['status'] . ': ' . $loginRes['body']);

    $exportPath = '/api/v1/export/acta?asignatura=INF-4214&lapso=2026-I&format=xml';
    $xmlRes = $client->request('GET', $exportPath, null, ['Accept' => 'application/xml']);

    if ($xmlRes['status'] === 404 && $autoSyncForExport) {
        $syncRes = $client->postJson('/api/v1/ingesta/sincronizar-todo', []);
        $assert($syncRes['status'] === 200, 'Auto-sync para smoke fallo con HTTP ' . $syncRes['status']);
        $xmlRes = $client->request('GET', $exportPath, null, ['Accept' => 'application/xml']);
    }

    $assert($xmlRes['status'] === 200, 'Export XML devolvio HTTP ' . $xmlRes['status'] . ': ' . $xmlRes['body']);
    $exportHeaders = $xmlRes['headers'];

    $ct = strtolower(SmokeHttpClient::firstHeader($xmlRes['headers'], 'content-type'));
    $assert(str_contains($ct, 'application/xml'), 'Content-Type inesperado en export XML: ' . $ct);
    $assert(str_contains($xmlRes['body'], '<actaAcademica'), 'Respuesta XML no contiene <actaAcademica>');

    $meRes = $client->request('GET', '/api/v1/auth/me', null, ['Accept' => 'application/json']);
    $assert($meRes['status'] === 200, 'GET /api/v1/auth/me devolvio HTTP ' . $meRes['status']);
    $meJson = $decodeJson($meRes['body'], '/auth/me');
    $role = (string) ($meJson['user']['rol'] ?? 'desconocido');

    return sprintf('rol=%s, <actaAcademica> XML 200 OK', $role);
});

// 9. Verificacion de cabecera X-Content-Type-Options: nosniff
$runCheck('SMOKE-09', 'Cabecera de seguridad X-Content-Type-Options: nosniff', static function () use (
    $assert,
    &$healthHeaders,
    &$spaHeaders,
    &$exportHeaders
): string {
    $checked = [];
    foreach ([
        '/api/v1/health' => $healthHeaders,
        'SPA /' => $spaHeaders,
        '/api/v1/export/acta (XML)' => $exportHeaders,
    ] as $label => $headers) {
        $assert($headers !== [], 'No se capturaron cabeceras previas para ' . $label);
        $nosniff = strtolower(SmokeHttpClient::firstHeader($headers, 'x-content-type-options'));
        $assert($nosniff === 'nosniff', sprintf('Falta X-Content-Type-Options: nosniff en %s (recibido "%s")', $label, $nosniff));
        $checked[] = $label;
    }

    return 'nosniff verificado en: ' . implode(', ', $checked);
});

// 10. Presupuesto de latencia total (<30s)
$elapsedBeforeBudget = microtime(true) - $suiteStart;
$runCheck('SMOKE-10', sprintf('Presupuesto de tiempo total (< %.0fs)', $maxTotalSeconds), static function () use (
    $elapsedBeforeBudget,
    $maxTotalSeconds,
    $assert
): string {
    $assert(
        $elapsedBeforeBudget < $maxTotalSeconds,
        sprintf('La suite Smoke tardo %.2fs y excedio el limite de %.2fs.', $elapsedBeforeBudget, $maxTotalSeconds)
    );

    return sprintf('Duracion total %.2fs (< %.0fs)', $elapsedBeforeBudget, $maxTotalSeconds);
});

$totalElapsed = microtime(true) - $suiteStart;
$passedCount = 0;
$failedCount = 0;

echo sprintf("=== HUB UNEG Smoke Suite (%s) ===\n", $baseUrl);
foreach ($results as $r) {
    $tag = $r['passed'] ? 'PASS' : 'FAIL';
    if ($r['passed']) {
        $passedCount++;
    } else {
        $failedCount++;
    }
    echo sprintf(
        "[%s] %-8s | %6.1f ms | %s -> %s\n",
        $tag,
        $r['id'],
        $r['duration_ms'],
        $r['name'],
        $r['detail']
    );
}

echo sprintf(
    "Resumen Smoke: %d/%d aprobados, %d fallidos en %.2fs.\n",
    $passedCount,
    count($results),
    $failedCount,
    $totalElapsed
);

exit($failedCount === 0 ? 0 : 1);
