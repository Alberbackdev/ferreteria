<?php
// public/logout.php
declare(strict_types=1);

use Franwil\Services\AuthService;

$projectRoot = dirname(__DIR__);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: login.php');
    exit;
}

try {
    require $projectRoot . '/vendor/autoload.php';
    $pdo = require $projectRoot . '/config/db.php';

    $auth = new AuthService($pdo);
    $auth->startSecureSession();

    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    $postedToken = (string) ($_POST['csrf_token'] ?? '');

    if ($sessionToken !== '' && hash_equals($sessionToken, $postedToken)) {
        $auth->logout();
    }
} catch (Throwable $e) {
    error_log((string) $e);
}

header('Location: login.php');
exit;
