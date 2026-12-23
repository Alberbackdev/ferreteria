<?php
// config/app.php
declare(strict_types=1);

// Guardas function_exists: db.php vuelve a incluir este archivo y PHP no permite redeclarar funciones.
if (!function_exists('franwilReadEnvFile')) {
/**
 * Lee un .env simple (KEY=VALUE) sin dependencias; no pisa variables ya definidas en el entorno del servidor.
 *
 * @return array<string,string>
 */
function franwilReadEnvFile(string $path): array
{
    if (!is_readable($path)) {
        return [];
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

    return array_reduce(
        $lines,
        static function (array $carry, string $line): array {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                return $carry;
            }
            [$key, $value] = explode('=', $line, 2);
            return $carry + [trim($key) => trim($value, " \t\"'")];
        },
        []
    );
}
}

if (!function_exists('franwilEnv')) {
function franwilEnv(array $fileValues, string $key, string $default = ''): string
{
    $fromServer = getenv($key);
    return $fromServer !== false ? $fromServer : ($fileValues[$key] ?? $default);
}
}

$envValues = franwilReadEnvFile(dirname(__DIR__) . '/.env');

date_default_timezone_set('America/Caracas');

$appKey = franwilEnv($envValues, 'APP_KEY');

// Fallar cerrado: una clave débil invalidaría todas las firmas HMAC (QR/tokens).
if (strlen($appKey) < 32) {
    throw new RuntimeException('APP_KEY debe definirse en .env con al menos 32 caracteres.');
}

return [
    'name'     => 'Franwil Ferretería y +',
    'env'      => franwilEnv($envValues, 'APP_ENV', 'production'),
    'debug'    => franwilEnv($envValues, 'APP_DEBUG', '0') === '1',
    'timezone'    => 'America/Caracas',
    'app_key'     => $appKey,
    'public_url'  => rtrim(franwilEnv($envValues, 'APP_PUBLIC_URL', ''), '/'),
    'bot_api_key' => franwilEnv($envValues, 'BOT_API_KEY', ''),
    'waha'        => [
        'enabled' => franwilEnv($envValues, 'WAHA_ENABLED', '0') === '1',
        'url'     => rtrim(franwilEnv($envValues, 'WAHA_URL', 'http://127.0.0.1:3000'), '/'),
        'api_key' => franwilEnv($envValues, 'WAHA_API_KEY', ''),
        'session' => franwilEnv($envValues, 'WAHA_SESSION', 'default'),
    ],
    'db'          => [
        'host'    => franwilEnv($envValues, 'DB_HOST', '127.0.0.1'),
        'port'    => (int) franwilEnv($envValues, 'DB_PORT', '3306'),
        'name'    => franwilEnv($envValues, 'DB_NAME', 'franwil_suscripciones'),
        'user'    => franwilEnv($envValues, 'DB_USER', 'root'),
        'pass'    => franwilEnv($envValues, 'DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
    'store'    => [
        'whatsapp'            => preg_replace('/\D+/', '', franwilEnv($envValues, 'STORE_WHATSAPP', '584140000000')) ?? '584140000000',
        'address'             => franwilEnv($envValues, 'STORE_ADDRESS', 'Franwil Ferretería y +'),
        'hours'               => franwilEnv($envValues, 'STORE_HOURS', 'Lun–Sáb 8:00 a.m. – 6:00 p.m.'),
        'pago_movil_bank'     => franwilEnv($envValues, 'PAGO_MOVIL_BANK', 'Configurar banco en .env'),
        'pago_movil_phone'    => franwilEnv($envValues, 'PAGO_MOVIL_PHONE', '0414-0000000'),
        'pago_movil_rif'      => franwilEnv($envValues, 'PAGO_MOVIL_RIF', 'J-00000000-0'),
        'transfer_bank'       => franwilEnv($envValues, 'TRANSFER_BANK', 'Configurar banco en .env'),
        'transfer_account'    => franwilEnv($envValues, 'TRANSFER_ACCOUNT', '0000-0000-00-0000000000'),
        'transfer_holder'     => franwilEnv($envValues, 'TRANSFER_HOLDER', 'Franwil Ferretería y +'),
        'transfer_rif'        => franwilEnv($envValues, 'TRANSFER_RIF', 'J-00000000-0'),
    ],
];
