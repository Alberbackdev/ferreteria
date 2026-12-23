<?php
// public/mi-pase.php
declare(strict_types=1);

use Franwil\Services\QrTokenService;

$projectRoot = dirname(__DIR__);

// Contiene datos personales y payload QR firmado: nunca debe quedar en caché del navegador ni de proxies.
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

/** @return list<string> Variantes locales para empatar 0414... con 58414... sin cambiar los datos del cliente. */
$phoneCandidates = static function (string $rawPhone): array {
    $digits = preg_replace('/\D+/', '', $rawPhone) ?? '';
    if (strlen($digits) < 10 || strlen($digits) > 15) {
        return [];
    }

    $variants = [$digits];
    if (str_starts_with($digits, '0') && strlen($digits) === 11) {
        $variants[] = '58' . substr($digits, 1);
    } elseif (str_starts_with($digits, '58') && strlen($digits) === 12) {
        $variants[] = '0' . substr($digits, 2);
    }

    return array_values(array_unique($variants));
};

/**
 * Calcula estado efectivo sin depender de un cron, alineado con SubscriptionService.
 *
 * @param array<string,mixed> $row
 * @return array{key:string,label:string,description:string,badge_class:string,show_qr:bool,grace_until:?string}
 */
$resolvePassState = static function (array $row, DateTimeImmutable $now): array {
    $stored = (string) $row['status'];

    if ($stored === 'pending_payment' || ($stored !== 'cancelled' && empty($row['current_period_end']))) {
        return [
            'key'         => 'pending_payment',
            'label'       => 'Pendiente de Pago',
            'description' => 'Recibimos tu solicitud y está pendiente de verificación. Apenas la aprobemos aparecerá tu código QR aquí.',
            'badge_class' => 'bg-sky-100 text-sky-900 border-sky-200',
            'show_qr'     => false,
            'grace_until' => null,
        ];
    }

    if ($stored === 'cancelled') {
        return [
            'key'         => 'expired',
            'label'       => 'Vencida',
            'description' => 'Esta suscripción no se encuentra activa. Escríbenos por WhatsApp para reactivarla.',
            'badge_class' => 'bg-red-100 text-red-800 border-red-200',
            'show_qr'     => false,
            'grace_until' => null,
        ];
    }

    $periodEnd = new DateTimeImmutable((string) $row['current_period_end']);
    $graceLimit = $periodEnd->add(new DateInterval('PT' . (int) $row['grace_hours'] . 'H'));

    if ($stored === 'suspended' || $now > $graceLimit) {
        return [
            'key'         => 'expired',
            'label'       => 'Vencida',
            'description' => 'Tu período de suscripción finalizó. Renueva por WhatsApp para seguir recargando.',
            'badge_class' => 'bg-red-100 text-red-800 border-red-200',
            'show_qr'     => false,
            'grace_until' => null,
        ];
    }

    if ($now <= $periodEnd) {
        return [
            'key'         => 'active',
            'label'       => 'Activa',
            'description' => 'Muestra este código QR en caja para registrar tu recarga de agua purificada.',
            'badge_class' => 'bg-emerald-100 text-emerald-900 border-emerald-200',
            'show_qr'     => true,
            'grace_until' => null,
        ];
    }

    return [
        'key'         => 'grace',
        'label'       => 'En Gracia',
        'description' => 'Tu plan venció, pero aún puedes recargar durante tu período de gracia. Renueva cuanto antes para evitar cortes.',
        'badge_class' => 'bg-gold-100 text-navy-950 border-gold-400',
        'show_qr'     => true,
        'grace_until' => $graceLimit->format('d/m/Y h:i a'),
    ];
};

$fetchSubscriptionById = static function (PDO $pdo, int $subscriptionId): ?array {
    $stmt = $pdo->prepare(
        'SELECT s.id, s.status, s.current_period_start, s.current_period_end, s.qr_secret,
                c.full_name, c.phone,
                p.name AS plan_name, p.price_usd, p.daily_refill_cap, p.grace_hours, p.max_bottles_family
           FROM subscriptions s
           JOIN customers c ON c.id = s.customer_id
           JOIN plans p ON p.id = s.plan_id
          WHERE s.id = :id
          LIMIT 1'
    );
    $stmt->execute(['id' => $subscriptionId]);

    return $stmt->fetch() ?: null;
};

/** @param list<string> $phones */
$fetchLatestSubscriptionByPhones = static function (PDO $pdo, array $phones): ?array {
    $placeholders = implode(', ', array_fill(0, count($phones), '?'));
    // Prioriza suscripciones vigentes o pendientes sobre registros viejos cancelados.
    $stmt = $pdo->prepare(
        "SELECT s.id, s.status, s.current_period_start, s.current_period_end, s.qr_secret,
                c.full_name, c.phone,
                p.name AS plan_name, p.price_usd, p.daily_refill_cap, p.grace_hours, p.max_bottles_family
           FROM subscriptions s
           JOIN customers c ON c.id = s.customer_id
           JOIN plans p ON p.id = s.plan_id
          WHERE c.phone IN ({$placeholders})
          ORDER BY FIELD(s.status, 'active', 'grace', 'pending_payment', 'suspended', 'cancelled'), s.id DESC
          LIMIT 1"
    );
    $stmt->execute($phones);

    return $stmt->fetch() ?: null;
};

$countRefillsToday = static function (PDO $pdo, int $subscriptionId, string $businessDate): int {
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(bottles), 0) FROM redemptions WHERE subscription_id = :id AND business_date = :day'
    );
    $stmt->execute(['id' => $subscriptionId, 'day' => $businessDate]);

    return (int) $stmt->fetchColumn();
};

$buildWhatsAppUrl = static function (string $storePhone, array $row, array $state): string {
    $expiry = !empty($row['current_period_end'])
        ? (new DateTimeImmutable((string) $row['current_period_end']))->format('d/m/Y')
        : 'Por confirmar';

    $action = match ($state['key']) {
        'pending_payment' => 'Hola Franwil, quiero consultar el estado de verificación de mi pago:',
        'expired', 'grace' => 'Hola Franwil, quiero renovar mi suscripción:',
        default => 'Hola Franwil, escribo sobre mi pase de suscripción:',
    };

    $lines = [
        $action,
        '• Cliente: ' . (string) $row['full_name'],
        '• Plan: ' . (string) $row['plan_name'] . ' ($' . number_format((float) $row['price_usd'], 2) . '/mes)',
        '• Estado actual: ' . $state['label'],
        '• Vencimiento: ' . $expiry,
        '• Suscripción #' . (int) $row['id'],
    ];

    return 'https://wa.me/' . rawurlencode($storePhone) . '?text=' . rawurlencode(implode("\n", $lines));
};

$store = [
    'name'     => 'Franwil Ferretería y +',
    'whatsapp' => '584140000000',
];
$errorMessage = null;
$phoneInput = '';
$passData = null;
$configError = false;

try {
    require $projectRoot . '/vendor/autoload.php';
    $config = require $projectRoot . '/config/app.php';
    $pdo = require $projectRoot . '/config/db.php';
    $qrService = new QrTokenService((string) $config['app_key']);

    $store['name'] = (string) ($config['name'] ?? $store['name']);
    $store['whatsapp'] = (string) ($config['store']['whatsapp'] ?? $store['whatsapp']);

    $now = new DateTimeImmutable('now');
    $today = $now->format('Y-m-d');
    $yesterday = $now->sub(new DateInterval('P1D'))->format('Y-m-d');

    $tokenParam = trim((string) ($_GET['token'] ?? ''));
    $subscription = null;

    if ($tokenParam !== '') {
        $claimedId = $qrService->peekSubscriptionId($tokenParam);
        if ($claimedId !== null) {
            $candidate = $fetchSubscriptionById($pdo, $claimedId);
            $qrSecret = (string) ($candidate['qr_secret'] ?? '');

            // Acepta 'pass' (enlace permanente) o ventana diaria reciente, siempre validando la firma HMAC.
            if ($candidate !== null && $qrSecret !== '' && $qrService->verifyPayload($tokenParam, $qrSecret, ['pass', $today, $yesterday]) !== null) {
                $subscription = $candidate;
            }
        }
        if ($subscription === null) {
            $errorMessage = 'El enlace de tu pase no es válido o venció. Ingresa tu número WhatsApp para consultarlo.';
        }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $phoneInput = trim((string) ($_POST['phone'] ?? ''));
        $candidates = $phoneCandidates($phoneInput);

        if ($candidates === []) {
            $errorMessage = 'Ingresa un número de teléfono válido (10 a 15 dígitos, ej: 04141234567).';
        } else {
            $subscription = $fetchLatestSubscriptionByPhones($pdo, $candidates);
            if ($subscription === null) {
                $errorMessage = 'No encontramos una suscripción asociada a ese teléfono. Verifica el número o activa tu plan.';
            }
        }
    }

    if ($subscription !== null) {
        $state = $resolvePassState($subscription, $now);
        $usedToday = $countRefillsToday($pdo, (int) $subscription['id'], $today);
        $dailyCap = (int) $subscription['daily_refill_cap'];
        $hasQrSecret = is_string($subscription['qr_secret']) && $subscription['qr_secret'] !== '';

        // El QR de canje usa la ventana diaria Y-m-d (ValidateRedemptionController rechaza la ventana 'pass').
        $qrPayload = ($state['show_qr'] && $hasQrSecret)
            ? $qrService->generatePayload((int) $subscription['id'], (string) $subscription['qr_secret'], $today)
            : null;

        // Enlace permanente al pase (no sirve para canjear en caja, solo para abrir mi-pase.php).
        $shareToken = $hasQrSecret
            ? $qrService->generatePayload((int) $subscription['id'], (string) $subscription['qr_secret'], 'pass')
            : null;

        $passData = [
            'row'        => $subscription,
            'state'      => $state,
            'used_today' => $usedToday,
            'daily_cap'  => $dailyCap,
            'remaining'  => max(0, $dailyCap - $usedToday),
            'qr_payload' => $qrPayload,
            'share_path' => $shareToken !== null ? 'mi-pase.php?token=' . rawurlencode($shareToken) : null,
            'wa_url'     => $buildWhatsAppUrl($store['whatsapp'], $subscription, $state),
            'today_fmt'  => $now->format('d/m/Y'),
            'expiry_fmt' => !empty($subscription['current_period_end'])
                ? (new DateTimeImmutable((string) $subscription['current_period_end']))->format('d/m/Y')
                : 'Pendiente de activación',
        ];
    }
} catch (Throwable $e) {
    error_log((string) $e);
    $configError = true;
    $errorMessage = 'El servicio no está disponible temporalmente. Intenta de nuevo en unos minutos.';
}

$whatsappLabel = ($passData !== null && in_array($passData['state']['key'], ['grace', 'expired'], true))
    ? 'Renovar por WhatsApp'
    : 'Renovar / Escribir por WhatsApp';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi Pase Digital | <?= $esc($store['name']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'system-ui', 'sans-serif'] },
                    colors: {
                        navy: {
                            950: '#071426',
                            900: '#0B1F3A',
                            800: '#122D52',
                            700: '#1B4072',
                        },
                        gold: {
                            600: '#D97706',
                            500: '#F59E0B',
                            400: '#FBBF24',
                            100: '#FEF3C7',
                            50:  '#FFFBEB',
                        },
                    },
                },
            },
        };
    </script>
    <?php if ($passData !== null && $passData['qr_payload'] !== null): ?>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
    <?php endif; ?>
</head>
<body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen flex flex-col">
    <header class="bg-navy-950 text-white border-b border-white/10">
        <div class="max-w-md mx-auto px-4 h-16 flex items-center justify-between gap-3">
            <a href="index.php" class="inline-flex items-center gap-1.5 text-sm font-semibold text-slate-200 hover:text-white transition">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m15 18-6-6 6-6"/>
                </svg>
                Inicio
            </a>
            <span class="text-sm font-extrabold tracking-tight">
                FRANWIL <span class="text-gold-400 font-medium">Mi Pase</span>
            </span>
        </div>
    </header>

    <main class="flex-1 w-full max-w-md mx-auto px-4 py-6 sm:py-10">
        <?php if ($errorMessage !== null): ?>
            <div role="alert" class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-800">
                <?= $esc($errorMessage) ?>
            </div>
        <?php endif; ?>

        <?php if ($passData === null): ?>
            <section class="rounded-2xl bg-white border border-slate-200 shadow-sm p-6">
                <div class="w-12 h-12 rounded-xl bg-navy-900 text-gold-400 flex items-center justify-center mb-4">
                    <svg class="w-6 h-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7" rx="1"/>
                        <rect x="14" y="3" width="7" height="7" rx="1"/>
                        <rect x="3" y="14" width="7" height="7" rx="1"/>
                        <path d="M14 14h3v3h-3z"/><path d="M18 18h3v3h-3z"/><path d="M14 20h2"/><path d="M20 14v2"/>
                    </svg>
                </div>

                <h1 class="text-xl font-extrabold text-navy-950">Consulta tu pase digital</h1>
                <p class="mt-1.5 text-sm text-slate-600">
                    Ingresa el número WhatsApp con el que activaste tu suscripción para ver tu estado y código QR de hoy.
                </p>

                <form method="POST" action="mi-pase.php" class="mt-5 space-y-4">
                    <div>
                        <label for="phone" class="block text-sm font-semibold text-navy-900 mb-1.5">Teléfono WhatsApp</label>
                        <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" required maxlength="20"
                               value="<?= $esc($phoneInput) ?>"
                               placeholder="Ej: 04141234567"
                               class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    </div>

                    <button type="submit" <?= $configError ? 'disabled' : '' ?>
                            class="w-full rounded-xl bg-gold-500 hover:bg-gold-400 disabled:opacity-60 text-navy-950 font-extrabold text-base px-5 py-3.5 shadow-sm transition min-h-[50px]">
                        Ver mi pase y QR
                    </button>
                </form>

                <div class="mt-6 pt-5 border-t border-slate-100 text-center space-y-2">
                    <p class="text-xs text-slate-500">¿Aún no tienes un plan activo?</p>
                    <a href="activar.php" class="inline-flex items-center justify-center rounded-lg text-sm font-bold text-navy-900 hover:text-gold-600 transition">
                        Activar Plan Agua Hogar ($6/mes) &rarr;
                    </a>
                </div>
            </section>
        <?php else: ?>
            <?php
                $row = $passData['row'];
                $state = $passData['state'];
                $usedToday = (int) $passData['used_today'];
                $dailyCap = (int) $passData['daily_cap'];
                $progressPct = $dailyCap > 0 ? min(100, (int) round(($usedToday / $dailyCap) * 100)) : 0;
                $capReached = $usedToday >= $dailyCap;
            ?>
            <article class="rounded-2xl overflow-hidden bg-white border border-slate-200 shadow-lg">
                <div class="bg-navy-900 text-white px-5 py-5">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-[11px] font-bold uppercase tracking-wider text-gold-400">
                                <?= $esc((string) $row['plan_name']) ?>
                            </p>
                            <h1 class="text-lg font-extrabold truncate mt-0.5"><?= $esc((string) $row['full_name']) ?></h1>
                            <p class="text-xs text-slate-300 mt-0.5">Suscripción #<?= (int) $row['id'] ?></p>
                        </div>
                        <span class="shrink-0 inline-flex items-center rounded-full border px-3 py-1 text-xs font-extrabold <?= $esc($state['badge_class']) ?>">
                            <?= $esc($state['label']) ?>
                        </span>
                    </div>
                </div>

                <div class="p-5 space-y-5">
                    <div class="grid grid-cols-2 gap-3">
                        <div class="rounded-xl bg-slate-50 border border-slate-200 px-3.5 py-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Vencimiento</p>
                            <p class="text-sm font-extrabold text-navy-950 mt-0.5"><?= $esc($passData['expiry_fmt']) ?></p>
                        </div>
                        <div class="rounded-xl bg-slate-50 border border-slate-200 px-3.5 py-3">
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Botellones</p>
                            <p class="text-sm font-extrabold text-navy-950 mt-0.5">Máx. <?= (int) $row['max_bottles_family'] ?> / familia</p>
                        </div>
                    </div>

                    <?php if ($state['grace_until'] !== null): ?>
                        <div class="rounded-xl bg-gold-50 border border-gold-400/60 px-3.5 py-2.5 text-xs font-medium text-navy-900">
                            Período de gracia activo hasta el <strong><?= $esc($state['grace_until']) ?></strong>.
                        </div>
                    <?php endif; ?>

                    <div class="rounded-xl bg-slate-50 border border-slate-200 px-4 py-3.5">
                        <div class="flex items-center justify-between gap-2 text-xs font-bold">
                            <span class="text-navy-900">Recargas hoy (<?= $esc($passData['today_fmt']) ?>)</span>
                            <span class="<?= $capReached ? 'text-amber-700' : 'text-emerald-700' ?>">
                                <?= $usedToday ?> / <?= $dailyCap ?>
                            </span>
                        </div>
                        <div class="mt-2 h-2.5 w-full rounded-full bg-slate-200 overflow-hidden" role="progressbar"
                             aria-valuenow="<?= $usedToday ?>" aria-valuemin="0" aria-valuemax="<?= $dailyCap ?>">
                            <div class="h-full rounded-full transition-all <?= $capReached ? 'bg-gold-500' : 'bg-emerald-500' ?>"
                                 style="width: <?= $progressPct ?>%"></div>
                        </div>
                        <p class="mt-1.5 text-xs text-slate-600">
                            <?php if ($state['show_qr']): ?>
                                <?= $capReached
                                    ? 'Ya completaste tu límite diario. Mañana se renueva tu cupo.'
                                    : 'Te queda ' . (int) $passData['remaining'] . ((int) $passData['remaining'] === 1 ? ' recarga disponible hoy.' : ' recargas disponibles hoy.') ?>
                            <?php else: ?>
                                Disponible una vez que tu suscripción esté activa.
                            <?php endif; ?>
                        </p>
                    </div>

                    <?php if ($passData['qr_payload'] !== null): ?>
                        <div class="rounded-2xl border-2 border-dashed border-slate-300 bg-white p-5 text-center">
                            <div id="qrcode" class="mx-auto inline-flex items-center justify-center p-2 bg-white rounded-xl <?= $capReached ? 'opacity-50' : '' ?>"></div>
                            <p class="mt-3 text-xs font-semibold text-navy-900">
                                <?= $capReached ? 'Límite diario alcanzado' : 'QR válido hoy ' . $esc($passData['today_fmt']) ?>
                            </p>
                            <p class="mt-1 text-xs text-slate-500"><?= $esc($state['description']) ?></p>
                        </div>
                    <?php else: ?>
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-5 text-center space-y-2">
                            <div class="mx-auto w-11 h-11 rounded-full bg-navy-900/10 text-navy-900 flex items-center justify-center">
                                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/>
                                </svg>
                            </div>
                            <p class="text-sm font-bold text-navy-950">QR no disponible</p>
                            <p class="text-xs text-slate-600 leading-relaxed"><?= $esc($state['description']) ?></p>
                        </div>
                    <?php endif; ?>

                    <a href="<?= $esc($passData['wa_url']) ?>" target="_blank" rel="noopener noreferrer"
                       class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-extrabold text-sm px-5 py-3.5 shadow-sm transition min-h-[50px]">
                        <svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M12 2a10 10 0 0 0-8.66 15l-1.2 4.39 4.5-1.18A10 10 0 1 0 12 2zm5.5 14.12c-.23.65-1.36 1.24-1.88 1.3-.49.05-1.1.08-1.78-.14-.41-.13-.94-.31-1.62-.6-2.85-1.23-4.7-4.11-4.84-4.3-.14-.19-1.16-1.54-1.16-2.94 0-1.4.73-2.09.99-2.37.26-.29.57-.36.76-.36h.55c.17 0 .41-.07.64.49.24.57.81 1.97.88 2.12.07.14.12.31.02.5-.1.19-.14.31-.29.48-.14.17-.3.37-.43.5-.14.14-.29.3-.13.59.17.29.74 1.22 1.59 1.97 1.1.98 2.02 1.28 2.31 1.42.29.14.45.12.62-.07.17-.19.72-.84.91-1.13.19-.29.38-.24.64-.14.26.1 1.66.78 1.95.92.29.14.48.22.55.34.07.12.07.69-.16 1.34z"/>
                        </svg>
                        <?= $esc($whatsappLabel) ?>
                    </a>

                    <div class="flex items-center justify-between gap-3 pt-1 text-xs font-semibold">
                        <a href="mi-pase.php" class="text-slate-500 hover:text-navy-900 transition">
                            Consultar otro número
                        </a>
                        <?php if ($passData['share_path'] !== null): ?>
                            <button type="button" id="copy-pass-link" data-path="<?= $esc($passData['share_path']) ?>"
                                    class="text-navy-900 hover:text-gold-600 transition">
                                Copiar enlace directo
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endif; ?>
    </main>

    <script>
        <?php if ($passData !== null && $passData['qr_payload'] !== null): ?>
        const qrContainer = document.getElementById('qrcode');
        if (qrContainer && typeof QRCode === 'function') {
            new QRCode(qrContainer, {
                text: <?= json_encode($passData['qr_payload'], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>,
                width: 210,
                height: 210,
                colorDark: '#0B1F3A',
                colorLight: '#FFFFFF',
                correctLevel: QRCode.CorrectLevel.M,
            });
        } else if (qrContainer) {
            qrContainer.textContent = 'No se pudo cargar el generador de QR. Verifica tu conexión.';
            qrContainer.className = 'text-xs text-red-600 font-medium';
        }
        <?php endif; ?>

        const copyBtn = document.getElementById('copy-pass-link');
        if (copyBtn) {
            copyBtn.addEventListener('click', async () => {
                const fullUrl = new URL(copyBtn.dataset.path, window.location.href).href;
                try {
                    await navigator.clipboard.writeText(fullUrl);
                    const original = copyBtn.textContent;
                    copyBtn.textContent = 'Enlace copiado';
                    setTimeout(() => { copyBtn.textContent = original; }, 1600);
                } catch {
                    window.prompt('Copia tu enlace directo:', fullUrl);
                }
            });
        }
    </script>
</body>
</html>
