<?php
// public/api/view_proof.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Franwil\Services\AuthService;

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');

try {
    (new AuthService($pdo))->requireRole('admin');
} catch (RuntimeException $e) {
    $code = in_array($e->getCode(), [401, 403], true) ? $e->getCode() : 403;
    http_response_code($code);
    exit;
}

$paymentId = filter_input(INPUT_GET, 'payment_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$paymentId) {
    http_response_code(400);
    exit;
}

$stmt = $pdo->prepare('SELECT proof_path FROM payments WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $paymentId]);
$proofName = $stmt->fetchColumn();

if (!is_string($proofName) || $proofName === '') {
    http_response_code(404);
    exit;
}

// basename + realpath impiden path traversal aunque el dato en BD fuese manipulado.
$proofsDir = realpath($storageDir . '/proofs');
$fullPath = $proofsDir !== false ? realpath($proofsDir . DIRECTORY_SEPARATOR . basename($proofName)) : false;

if ($proofsDir === false || $fullPath === false || !str_starts_with($fullPath, $proofsDir . DIRECTORY_SEPARATOR) || !is_file($fullPath)) {
    http_response_code(404);
    exit;
}

$allowedMimes = ['image/jpeg', 'image/png', 'application/pdf'];
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($fullPath);
if (!in_array($mime, $allowedMimes, true)) {
    http_response_code(415);
    exit;
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($fullPath));
header('Content-Disposition: inline; filename="' . basename($fullPath) . '"');
readfile($fullPath);
