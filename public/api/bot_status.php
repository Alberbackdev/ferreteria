<?php
// public/api/bot_status.php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';

use Franwil\Http\Api;
use Franwil\Http\ApiException;
use Franwil\Services\QrTokenService;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

Api::run($method === 'POST' ? 'POST' : 'GET', static function () use ($pdo, $config, $method): array {
    $expectedKey = (string) ($config['bot_api_key'] ?? '');
    // Fallar cerrado: sin BOT_API_KEY en .env el endpoint no responde consultas de clientes.
    if (strlen($expectedKey) < 24) {
        throw new ApiException(503, 'BOT_API_DISABLED', 'BOT_API_KEY no está configurada en el servidor.');
    }

    $providedKey = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        throw new ApiException(401, 'INVALID_API_KEY', 'X-API-Key inválida.');
    }

    $input = $method === 'POST' ? Api::input() : $_GET;
    $rawPhone = (string) ($input['phone'] ?? '');
    $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
    if (strlen($digits) < 10 || strlen($digits) > 15) {
        throw new ApiException(422, 'VALIDATION_ERROR', 'Parámetro phone inválido (10 a 15 dígitos).');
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
                c.full_name, c.phone,
                p.name AS plan_name, p.price_usd, p.daily_refill_cap, p.grace_hours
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
        return [200, ['ok' => true, 'data' => ['found' => false]]];
    }

    $now = new DateTimeImmutable('now');
    $today = $now->format('Y-m-d');

    $usedStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(bottles), 0) FROM redemptions WHERE subscription_id = :id AND business_date = :day'
    );
    $usedStmt->execute(['id' => (int) $row['id'], 'day' => $today]);
    $usedToday = (int) $usedStmt->fetchColumn();
    $dailyCap = (int) $row['daily_refill_cap'];

    $stored = (string) $row['status'];
    $effectiveStatus = match (true) {
        $stored === 'pending_payment' || empty($row['current_period_end']) => 'pending_payment',
        $stored === 'cancelled' => 'cancelled',
        $stored === 'suspended' => 'suspended',
        $now <= new DateTimeImmutable((string) $row['current_period_end']) => 'active',
        $now <= (new DateTimeImmutable((string) $row['current_period_end']))->add(new DateInterval('PT' . (int) $row['grace_hours'] . 'H')) => 'grace',
        default => 'suspended',
    };

    $passUrl = null;
    if (is_string($row['qr_secret']) && $row['qr_secret'] !== '' && ($config['public_url'] ?? '') !== '') {
        $token = (new QrTokenService((string) $config['app_key']))->generatePayload((int) $row['id'], $row['qr_secret'], 'pass');
        $passUrl = $config['public_url'] . '/mi-pase.php?token=' . rawurlencode($token);
    }

    return [200, [
        'ok' => true,
        'data' => [
            'found'              => true,
            'subscription_id'    => (int) $row['id'],
            'customer_name'      => (string) $row['full_name'],
            'plan_name'          => (string) $row['plan_name'],
            'price_usd'          => (float) $row['price_usd'],
            'effective_status'   => $effectiveStatus,
            'current_period_end' => $row['current_period_end']
                ? (new DateTimeImmutable((string) $row['current_period_end']))->format('d/m/Y')
                : null,
            'used_today'         => $usedToday,
            'daily_cap'          => $dailyCap,
            'remaining_today'    => max(0, $dailyCap - $usedToday),
            'pass_url'           => $passUrl,
        ],
    ]];
});
