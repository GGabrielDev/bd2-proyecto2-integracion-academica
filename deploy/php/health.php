<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$appEnv = getenv('APP_ENV') ?: 'local';
$dbHost = getenv('DB_HOST') ?: 'db';
$dbPort = getenv('DB_PORT') ?: '3306';
$dbName = getenv('DB_DATABASE') ?: 'integracion_academica';
$dbUser = getenv('DB_USERNAME') ?: 'uneg_app';
$dbPass = getenv('DB_PASSWORD') ?: '';
$archivePath = getenv('ARCHIVE_LOCAL_BASE_PATH') ?: '/mnt/acervo-archivos';

$checks = [
    'php_version' => PHP_VERSION,
    'database' => 'error',
    'archive_storage' => 'error',
];

$httpStatus = 200;

try {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);

    $versionStmt = $pdo->query('SELECT VERSION() AS mysql_version');
    $versionRow = $versionStmt->fetch();

    $tablesStmt = $pdo->prepare(
        'SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = :schema_name'
    );
    $tablesStmt->execute([':schema_name' => $dbName]);
    $tablesRow = $tablesStmt->fetch();

    $checks['database'] = 'ok';
    $checks['mysql_version'] = $versionRow['mysql_version'] ?? null;
    $checks['schema_tables_count'] = (int) ($tablesRow['total'] ?? 0);
} catch (Throwable $e) {
    $httpStatus = 503;
    error_log(sprintf('[healthcheck] Error de conexion MySQL: %s', $e->getMessage()));
}

if (is_dir($archivePath) && is_writable($archivePath)) {
    $checks['archive_storage'] = 'ok';
} else {
    $httpStatus = 503;
    error_log('[healthcheck] El directorio de acervo local no existe o no tiene permisos de escritura.');
}

http_response_code($httpStatus);

if ($httpStatus !== 200) {
    echo json_encode([
        'error' => true,
        'status' => $httpStatus,
        'message' => 'Servicio temporalmente no disponible durante verificacion de infraestructura.',
        'details' => $appEnv === 'production' ? [] : $checks,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

echo json_encode([
    'error' => false,
    'status' => 200,
    'service' => 'uneg-integracion-academica-infra',
    'environment' => $appEnv,
    'checks' => $checks,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
