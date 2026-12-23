<?php
// public/api/validate_redemption.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Franwil\Controllers\ValidateRedemptionController;
use Franwil\Http\Api;
use Franwil\Services\AuthService;
use Franwil\Services\QrTokenService;
use Franwil\Services\SubscriptionService;

Api::run('POST', fn (): array => (new ValidateRedemptionController(
    $pdo,
    new AuthService($pdo),
    new QrTokenService($config['app_key']),
    new SubscriptionService($pdo)
))->handle());
