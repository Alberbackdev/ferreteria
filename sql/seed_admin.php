<?php
// sql/seed_admin.php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Este script solo puede ejecutarse desde la línea de comandos (CLI).');
}

$projectRoot = dirname(__DIR__);
require $projectRoot . '/vendor/autoload.php';
$pdo = require $projectRoot . '/config/db.php';

$options = getopt('', [
    'admin-user::',
    'admin-pass::',
    'admin-name::',
    'cashier-user::',
    'cashier-pass::',
    'cashier-name::',
]);

$generatePassword = static fn (): string => bin2hex(random_bytes(8));

$users = [
    [
        'username'  => trim((string) ($options['admin-user'] ?? 'admin')),
        'full_name' => trim((string) ($options['admin-name'] ?? 'Administrador Franwil')),
        'role'      => 'admin',
        'password'  => (string) ($options['admin-pass'] ?? $generatePassword()),
        'generated' => !isset($options['admin-pass']),
    ],
    [
        'username'  => trim((string) ($options['cashier-user'] ?? 'caja1')),
        'full_name' => trim((string) ($options['cashier-name'] ?? 'Cajero de Prueba')),
        'role'      => 'cashier',
        'password'  => (string) ($options['cashier-pass'] ?? $generatePassword()),
        'generated' => !isset($options['cashier-pass']),
    ],
];

$existsStmt = $pdo->prepare('SELECT id FROM admins WHERE username = :username LIMIT 1');
$insertStmt = $pdo->prepare(
    'INSERT INTO admins (username, full_name, password_hash, role, is_active)
     VALUES (:username, :full_name, :password_hash, :role, 1)'
);

$pdo->beginTransaction();
try {
    foreach ($users as $user) {
        if ($user['username'] === '' || strlen($user['password']) < 8) {
            throw new RuntimeException("Usuario inválido o contraseña menor a 8 caracteres para '{$user['username']}'.");
        }

        $existsStmt->execute(['username' => $user['username']]);
        if ($existsStmt->fetchColumn() !== false) {
            echo "[OMITIDO] {$user['role']} '{$user['username']}' ya existe.\n";
            continue;
        }

        $insertStmt->execute([
            'username'      => $user['username'],
            'full_name'     => $user['full_name'],
            'password_hash' => password_hash($user['password'], PASSWORD_DEFAULT),
            'role'          => $user['role'],
        ]);

        echo "[CREADO] {$user['role']} '{$user['username']}'";
        echo $user['generated'] ? " | contraseña temporal: {$user['password']}\n" : " | contraseña configurada.\n";
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\nListo. Si usaste contraseñas de prueba, cámbialas antes de salir a producción.\n";
