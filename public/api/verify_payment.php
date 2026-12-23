<?php
// public/api/verify_payment.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Franwil\Controllers\VerifyPaymentController;
use Franwil\Http\Api;
use Franwil\Services\AuthService;
use Franwil\Services\QrTokenService;
use Franwil\Services\WahaNotificationService;

Api::run('POST', fn (): array => (new VerifyPaymentController(
    $pdo,
    new AuthService($pdo),
    WahaNotificationService::fromConfig($config['waha'] ?? []),
    new QrTokenService((string) $config['app_key']),
    (string) ($config['public_url'] ?? ''),
))->handle());
