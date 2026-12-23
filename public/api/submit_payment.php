<?php
// public/api/submit_payment.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Franwil\Controllers\SubmitPaymentController;
use Franwil\Http\Api;

Api::run('POST', fn (): array => (new SubmitPaymentController($pdo, $storageDir . '/proofs'))->handle());
