<?php
// public/api/lookup_subscription.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Franwil\Http\Api;
use Franwil\Http\ApiException;
use Franwil\Services\AuthService;
use Franwil\Services\QrTokenService;

Api::run('POST', static function () use ($pdo, $config): array {
    (new AuthService($pdo))->requireRole('cashier');
    $input = Api::input();

    $rawPhone = (string) ($input['phone'] ?? '');
    $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
    if (strlen($digits) < 10 || strlen($digits) > 15) {
        throw new ApiException(422, 'VALIDATION_ERROR', 'Ingresa un teléfono válido (10 a 15 dígitos).', [
            'phone' => 'Teléfono inválido.',
        ]);
    }

    $candidates = [$digits];
    if (str_starts_with($digits, '0') && strlen($digits) === 11) {
        $candidates[] = '58' . substr($digits, 1);
    } elseif (str_starts_with($digits, '58') && strlen($digits) === 12) {
        $candidates[] = '0' . substr($digits, 2);
    }
    $candidates = array_values(array_unique($candidates));

    $placeholders = implode(', ', array_fill(0, count($candidates), '?'));
    $stmt = $pdo->prepare(
        "SELECT s.id, s.status, s.current_period_end, s.qr_secret,
                c.full_name, c.phone, c.document_id,
                p.name AS plan_name, p.daily_refill_cap, p.grace_hours
           FROM subscriptions s
           JOIN customers c ON c.id = s.customer_id
           JOIN plans p ON p.id = s.plan_id
          WHERE c.phone IN ({$placeholders})
          ORDER BY FIELD(s.status, 'active', 'grace', 'pending_payment', 'suspended', 'cancelled'), s.id DESC
          LIMIT 1"
    );
    $stmt->execute($candidates);
    $row = $stmt->fetch();

    if ($row === false) {
        throw new ApiException(404, 'SUBSCRIPTION_NOT_FOUND', 'No se encontró ninguna suscripción con ese teléfono.');
    }

    $now = new DateTimeImmutable('now');
    $today = $now->format('Y-m-d');

    $countStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(bottles), 0) FROM redemptions WHERE subscription_id = :id AND business_date = :day'
    );
    $countStmt->execute(['id' => (int) $row['id'], 'day' => $today]);
    $usedToday = (int) $countStmt->fetchColumn();

    $stored = (string) $row['status'];
    $effectiveStatus = match (true) {
        $stored === 'pending_payment' || empty($row['current_period_end']) => 'pending_payment',
        $stored === 'cancelled' => 'cancelled',
        $stored === 'suspended' => 'suspended',
        $now <= new DateTimeImmutable((string) $row['current_period_end']) => 'active',
        $now <= (new DateTimeImmutable((string) $row['current_period_end']))->add(new DateInterval('PT' . (int) $row['grace_hours'] . 'H')) => 'grace',
        default => 'suspended',
    };

    // Se firma el payload diario solo para que el canje pase por validate_redemption.php sin duplicar reglas.
    $qrPayload = (is_string($row['qr_secret']) && $row['qr_secret'] !== '')
        ? (new QrTokenService((string) $config['app_key']))->generatePayload((int) $row['id'], $row['qr_secret'], $today)
        : null;

    return [200, [
        'ok' => true,
        'data' => [
            'subscription_id'    => (int) $row['id'],
            'customer_name'      => (string) $row['full_name'],
            'document_id'        => (string) $row['document_id'],
            'phone'              => (string) $row['phone'],
            'plan_name'          => (string) $row['plan_name'],
            'effective_status'   => $effectiveStatus,
            'current_period_end' => $row['current_period_end']
                ? (new DateTimeImmutable((string) $row['current_period_end']))->format('d/m/Y')
                : null,
            'used_today'         => $usedToday,
            'daily_cap'          => (int) $row['daily_refill_cap'],
            'qr_payload'         => $qrPayload,
        ],
    ]];
});
