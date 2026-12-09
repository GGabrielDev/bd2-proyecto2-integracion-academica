#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Http\Security\PasswordHasher;
use App\Infrastructure\Database\PdoFactory;
use App\Infrastructure\Persistence\PdoAdminRepository;

require dirname(__DIR__) . '/vendor/autoload.php';

$email = strtolower(trim((string) ($_ENV['BOOTSTRAP_ADMIN_EMAIL'] ?? (getenv('BOOTSTRAP_ADMIN_EMAIL') ?: ''))));
$password = (string) ($_ENV['BOOTSTRAP_ADMIN_PASSWORD'] ?? (getenv('BOOTSTRAP_ADMIN_PASSWORD') ?: ''));
$nombre = trim((string) ($_ENV['BOOTSTRAP_ADMIN_NAME'] ?? (getenv('BOOTSTRAP_ADMIN_NAME') ?: 'Administrador UNEG Hub')));

if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Error: defina BOOTSTRAP_ADMIN_EMAIL con un correo válido.\n");
    exit(1);
}

if (strlen($password) < 12) {
    fwrite(STDERR, "Error: BOOTSTRAP_ADMIN_PASSWORD debe tener al menos 12 caracteres.\n");
    exit(1);
}

$pdo = PdoFactory::createFromConfig([
    'host' => (string) ($_ENV['DB_HOST'] ?? (getenv('DB_HOST') ?: 'db')),
    'port' => (int) ($_ENV['DB_PORT'] ?? (getenv('DB_PORT') ?: '3306')),
    'database' => (string) ($_ENV['DB_DATABASE'] ?? (getenv('DB_DATABASE') ?: 'integracion_academica')),
    'username' => (string) ($_ENV['DB_USERNAME'] ?? (getenv('DB_USERNAME') ?: '')),
    'password' => (string) ($_ENV['DB_PASSWORD'] ?? (getenv('DB_PASSWORD') ?: '')),
    'charset' => 'utf8mb4',
]);

$repo = new PdoAdminRepository($pdo);
$hash = (new PasswordHasher())->hash($password);
$existing = $repo->findUsuarioByEmail($email);

if ($existing === null) {
    $id = $repo->createUsuario($nombre, $email, $hash, 'admin', true);
    fwrite(STDOUT, sprintf("Administrador inicial creado (id=%d, email=%s).\n", $id, $email));
    exit(0);
}

$stmt = $pdo->prepare(
    'UPDATE usuarios SET nombre = :nombre, password_hash = :password_hash, rol = :rol, activo = 1 WHERE id = :id'
);
$stmt->execute([
    'nombre' => $nombre,
    'password_hash' => $hash,
    'rol' => 'admin',
    'id' => (int) $existing['id'],
]);

fwrite(STDOUT, sprintf("Administrador actualizado (id=%d, email=%s).\n", (int) $existing['id'], $email));
