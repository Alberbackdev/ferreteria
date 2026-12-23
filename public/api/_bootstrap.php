<?php
// public/api/_bootstrap.php
declare(strict_types=1);

// Variables resultantes ($config, $pdo, $storageDir) quedan en el ámbito del wrapper que lo incluye.
$projectRoot = dirname(__DIR__, 2);

// Un warning impreso rompería el JSON; los errores van al log de PHP.
ini_set('display_errors', '0');

require $projectRoot . '/vendor/autoload.php';

try {
    $config = require $projectRoot . '/config/app.php';
    $pdo = require $projectRoot . '/config/db.php';
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => ['code' => 'CONFIG_ERROR', 'message' => 'Error de configuración del servidor.']]);
    exit;
}

$storageDir = $projectRoot . '/storage';
