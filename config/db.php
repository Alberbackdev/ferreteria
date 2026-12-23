<?php
// config/db.php
declare(strict_types=1);

/**
 * Crea una conexión PDO nueva a partir de la configuración de la app.
 */
function franwilCreatePdo(array $dbConfig): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $dbConfig['host'],
        $dbConfig['port'],
        $dbConfig['name'],
        $dbConfig['charset']
    );

    return new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '-04:00'",
    ]);
}

// Se devuelve el PDO para que el consumidor lo inyecte: $pdo = require 'config/db.php';
$config = require __DIR__ . '/app.php';

return franwilCreatePdo($config['db']);
