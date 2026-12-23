<?php
// public/caja.php
declare(strict_types=1);

use Franwil\Services\AuthService;

$projectRoot = dirname(__DIR__);

header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$storeName = 'Franwil Ferretería y +';
$user = null;
$authError = null;
$configError = false;
$csrfToken = '';

try {
    require $projectRoot . '/vendor/autoload.php';
    $config = require $projectRoot . '/config/app.php';
    $pdo = require $projectRoot . '/config/db.php';

    $storeName = (string) ($config['name'] ?? $storeName);
    $auth = new AuthService($pdo);
    $auth->startSecureSession();

    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    $csrfToken = $_SESSION['csrf_token'];

    $verifyCsrf = static fn (): bool => hash_equals(
        $csrfToken,
        (string) ($_POST['csrf_token'] ?? '')
    );

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');

        if (!$verifyCsrf()) {
            $authError = 'La sesión del formulario expiró. Recarga e intenta de nuevo.';
        } elseif ($action === 'logout') {
            $auth->logout();
            header('Location: caja.php');
            exit;
        } elseif ($action === 'login') {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($username === '' || $password === '') {
                $authError = 'Ingresa tu usuario y contraseña.';
            } elseif ($auth->login($username, $password) === null) {
                $authError = 'Usuario o contraseña incorrectos.';
            } else {
                // Rota el token CSRF al elevar privilegios y redirige (PRG) para evitar reenvío del POST.
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: caja.php');
                exit;
            }
        }
    }

    $current = $auth->currentUser();
    if ($current !== null && in_array($current['role'], ['cashier', 'admin'], true)) {
        $user = $current;
    }
} catch (Throwable $e) {
    error_log((string) $e);
    $configError = true;
    $authError = 'No se pudo conectar con el servidor. Verifica .env y la base de datos.';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0">
    <title>Caja — Validador QR | <?= $esc($storeName) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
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
    <?php if ($user !== null): ?>
        <script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js" crossorigin="anonymous"></script>
    <?php endif; ?>
</head>
<body class="bg-slate-100 text-slate-900 font-sans antialiased min-h-screen flex flex-col">
    <header class="bg-navy-950 text-white border-b border-white/10">
        <div class="max-w-lg mx-auto px-4 h-16 flex items-center justify-between gap-3">
            <div class="flex items-center gap-2.5 min-w-0">
                <span class="w-8 h-8 rounded-lg bg-gold-500 text-navy-950 flex items-center justify-center shrink-0">
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="3" width="7" height="7" rx="1"/>
                        <rect x="14" y="3" width="7" height="7" rx="1"/>
                        <rect x="3" y="14" width="7" height="7" rx="1"/>
                        <path d="M14 14h3v3h-3z"/><path d="M18 18h3v3h-3z"/>
                    </svg>
                </span>
                <div class="leading-tight truncate">
                    <span class="block text-sm font-extrabold">FRANWIL <span class="text-gold-400">Caja</span></span>
                    <?php if ($user !== null): ?>
                        <span class="block text-[11px] text-slate-300 truncate">
                            <?= $esc($user['full_name']) ?> (<?= $esc($user['role']) ?>)
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($user !== null): ?>
                <form method="POST" action="caja.php">
                    <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                    <input type="hidden" name="action" value="logout">
                    <button type="submit"
                            class="rounded-lg border border-white/20 hover:bg-white/10 text-xs font-bold text-white px-3 py-2 transition">
                        Salir
                    </button>
                </form>
            <?php else: ?>
                <a href="index.php" class="text-xs font-semibold text-slate-300 hover:text-white transition">Inicio</a>
            <?php endif; ?>
        </div>
    </header>

    <main class="flex-1 w-full max-w-lg mx-auto px-4 py-5 sm:py-8">
        <?php if ($user === null): ?>
            <section class="rounded-2xl bg-white border border-slate-200 shadow-sm p-6 mt-4">
                <h1 class="text-xl font-extrabold text-navy-950">Acceso de mostrador</h1>
                <p class="mt-1 text-sm text-slate-600">
                    Inicia sesión con tu cuenta de <strong>cajero</strong> o <strong>administrador</strong> para validar recargas.
                </p>

                <?php if ($authError !== null): ?>
                    <div role="alert" class="mt-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-800">
                        <?= $esc($authError) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="caja.php" class="mt-5 space-y-4">
                    <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                    <input type="hidden" name="action" value="login">

                    <div>
                        <label for="username" class="block text-sm font-semibold text-navy-900 mb-1.5">Usuario</label>
                        <input id="username" name="username" type="text" autocomplete="username" required autofocus
                               class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    </div>

                    <div>
                        <label for="password" class="block text-sm font-semibold text-navy-900 mb-1.5">Contraseña</label>
                        <input id="password" name="password" type="password" autocomplete="current-password" required
                               class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    </div>

                    <button type="submit" <?= $configError ? 'disabled' : '' ?>
                            class="w-full rounded-xl bg-navy-900 hover:bg-navy-800 disabled:opacity-60 text-white font-extrabold text-base px-5 py-3.5 transition min-h-[52px]">
                        Entrar a Caja
                    </button>
                </form>
            </section>
        <?php else: ?>
            <div class="space-y-4">
                <section class="rounded-2xl bg-white border border-slate-200 shadow-sm p-4 sm:p-5">
                    <div class="flex items-center justify-between gap-3 mb-3">
                        <h1 class="text-base font-extrabold text-navy-950">Escáner QR</h1>
                        <div class="flex items-center gap-2 text-xs font-semibold text-slate-600">
                            <label for="units-select">Unidades:</label>
                            <select id="units-select" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 font-bold text-navy-950 focus:outline-none focus:ring-2 focus:ring-gold-500">
                                <option value="1" selected>1</option>
                                <option value="2">2</option>
                                <option value="3">3</option>
                            </select>
                        </div>
                    </div>

                    <div id="qr-reader" class="overflow-hidden rounded-xl bg-navy-950 min-h-[220px] flex items-center justify-center text-center text-xs text-slate-300">
                        <span id="qr-placeholder" class="px-6">Toca "Iniciar cámara" para escanear el pase del cliente.</span>
                    </div>

                    <p id="camera-status" class="mt-2.5 text-xs text-slate-500 text-center hidden"></p>

                    <div class="mt-3 flex gap-2.5">
                        <button type="button" id="btn-start-scan"
                                class="flex-1 rounded-xl bg-gold-500 hover:bg-gold-400 text-navy-950 font-extrabold text-sm px-4 py-3.5 shadow-sm transition min-h-[50px]">
                            Iniciar cámara
                        </button>
                        <button type="button" id="btn-stop-scan"
                                class="hidden flex-1 rounded-xl bg-navy-900 hover:bg-navy-800 text-white font-bold text-sm px-4 py-3.5 transition min-h-[50px]">
                            Detener cámara
                        </button>
                    </div>
                </section>

                <section class="rounded-2xl bg-white border border-slate-200 shadow-sm p-4 sm:p-5">
                    <div class="grid grid-cols-2 gap-1.5 rounded-xl bg-slate-100 p-1 mb-4" role="tablist">
                        <button type="button" role="tab" data-tab="phone" aria-selected="true"
                                class="rounded-lg py-2.5 text-xs font-extrabold transition">
                            Buscar por teléfono
                        </button>
                        <button type="button" role="tab" data-tab="manual" aria-selected="false"
                                class="rounded-lg py-2.5 text-xs font-extrabold transition">
                            Pegar código QR
                        </button>
                    </div>

                    <div data-tab-panel="phone" class="space-y-3">
                        <form id="phone-search-form" class="flex gap-2">
                            <input id="phone-input" type="tel" inputmode="tel" maxlength="20" placeholder="Ej: 04141234567"
                                   class="flex-1 min-w-0 rounded-xl border border-slate-300 px-3.5 py-3 text-base focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                            <button type="submit" id="btn-search-phone"
                                    class="shrink-0 rounded-xl bg-navy-900 hover:bg-navy-800 text-white font-bold text-sm px-4 py-3 transition min-h-[48px]">
                                Buscar
                            </button>
                        </form>
                        <div id="phone-result" class="hidden rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3"></div>
                    </div>

                    <div data-tab-panel="manual" class="hidden space-y-3">
                        <form id="manual-code-form" class="space-y-3">
                            <textarea id="manual-payload" rows="2" placeholder="Pega aquí el payload del QR..."
                                      class="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm font-mono focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500"></textarea>
                            <button type="submit" id="btn-validate-manual"
                                    class="w-full rounded-xl bg-navy-900 hover:bg-navy-800 text-white font-bold text-sm px-4 py-3 transition min-h-[48px]">
                                Validar código
                            </button>
                        </form>
                    </div>
                </section>
            </div>

            <div id="result-overlay" role="dialog" aria-modal="true" aria-live="assertive"
                 class="hidden fixed inset-0 z-50 flex flex-col items-center justify-center p-6 text-center transition">
                <div class="w-full max-w-md space-y-6">
                    <div id="result-icon" class="mx-auto w-24 h-24 rounded-full bg-white/20 flex items-center justify-center"></div>

                    <div class="space-y-2">
                        <p id="result-badge" class="inline-block rounded-full bg-black/15 px-4 py-1 text-xs font-extrabold uppercase tracking-widest"></p>
                        <h2 id="result-title" class="text-3xl sm:text-4xl font-black tracking-tight leading-tight"></h2>
                        <p id="result-subtitle" class="text-lg font-bold opacity-95"></p>
                        <p id="result-detail" class="text-sm font-semibold opacity-85"></p>
                    </div>

                    <div class="space-y-2.5 pt-2">
                        <button type="button" id="btn-retry"
                                class="hidden w-full rounded-2xl bg-white text-navy-950 font-black text-base px-6 py-4 shadow-lg min-h-[56px]">
                            Reintentar envío
                        </button>
                        <button type="button" id="btn-next-scan"
                                class="w-full rounded-2xl bg-white text-navy-950 font-black text-lg px-6 py-4 shadow-xl active:scale-[0.99] transition min-h-[58px]">
                            Listo — Siguiente cliente
                        </button>
                    </div>
                </div>
            </div>

            <script>
                const ENDPOINTS = Object.freeze({
                    redeem: 'api/validate_redemption.php',
                    lookup: 'api/lookup_subscription.php',
                });

                const STATUS_LABELS = Object.freeze({
                    active: 'Activa',
                    grace: 'En Gracia',
                    pending_payment: 'Pendiente de Pago',
                    suspended: 'Vencida',
                    cancelled: 'Cancelada',
                });

                let html5QrCode = null;
                let isScanning = false;
                let isRequestInFlight = false;
                let pendingRetry = null;

                const overlay = document.getElementById('result-overlay');
                const resultIcon = document.getElementById('result-icon');
                const resultBadge = document.getElementById('result-badge');
                const resultTitle = document.getElementById('result-title');
                const resultSubtitle = document.getElementById('result-subtitle');
                const resultDetail = document.getElementById('result-detail');
                const retryBtn = document.getElementById('btn-retry');
                const nextBtn = document.getElementById('btn-next-scan');
                const unitsSelect = document.getElementById('units-select');
                const startBtn = document.getElementById('btn-start-scan');
                const stopBtn = document.getElementById('btn-stop-scan');
                const cameraStatus = document.getElementById('camera-status');
                const qrPlaceholder = document.getElementById('qr-placeholder');
                const phoneResult = document.getElementById('phone-result');

                const createUuid = () => {
                    if (window.crypto?.randomUUID) return window.crypto.randomUUID();
                    // Respaldo RFC 4122 v4 para accesos HTTP por IP local donde crypto.randomUUID no existe.
                    const bytes = new Uint8Array(16);
                    window.crypto.getRandomValues(bytes);
                    bytes[6] = (bytes[6] & 0x0f) | 0x40;
                    bytes[8] = (bytes[8] & 0x3f) | 0x80;
                    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
                    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
                };

                const playFeedbackTone = (tone) => {
                    try {
                        const AudioCtx = window.AudioContext || window.webkitAudioContext;
                        if (!AudioCtx) return;
                        const ctx = new AudioCtx();
                        const play = (freq, start, duration) => {
                            const osc = ctx.createOscillator();
                            const gain = ctx.createGain();
                            osc.frequency.value = freq;
                            gain.gain.value = 0.08;
                            osc.connect(gain);
                            gain.connect(ctx.destination);
                            osc.start(ctx.currentTime + start);
                            osc.stop(ctx.currentTime + start + duration);
                        };
                        if (tone === 'approved') play(880, 0, 0.16);
                        else if (tone === 'grace') { play(620, 0, 0.12); play(620, 0.16, 0.16); }
                        else play(220, 0, 0.35);
                    } catch {
                        // Audio opcional: nunca debe bloquear la operación de caja.
                    }
                };

                const setIconSvg = (paths) => {
                    resultIcon.innerHTML = `<svg class="w-14 h-14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${paths}</svg>`;
                };

                const showOverlay = ({ theme, badge, title, subtitle, detail, allowRetry = false }) => {
                    const classes = theme === 'green'
                        ? 'bg-emerald-600 text-white'
                        : theme === 'yellow'
                            ? 'bg-amber-400 text-navy-950'
                            : 'bg-red-600 text-white';

                    overlay.className = `fixed inset-0 z-50 flex flex-col items-center justify-center p-6 text-center ${classes}`;
                    resultBadge.textContent = badge;
                    resultTitle.textContent = title;
                    resultSubtitle.textContent = subtitle;
                    resultDetail.textContent = detail;
                    retryBtn.classList.toggle('hidden', !allowRetry);

                    if (theme === 'green') setIconSvg('<path d="M20 6 9 17l-5-5"/>');
                    else if (theme === 'yellow') setIconSvg('<path d="M12 9v4"/><path d="M12 17h.01"/><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>');
                    else setIconSvg('<path d="M18 6 6 18"/><path d="m6 6 12 12"/>');
                };

                const showCameraStatus = (msg) => {
                    cameraStatus.textContent = msg;
                    cameraStatus.classList.remove('hidden');
                };

                const stopScanner = async () => {
                    if (html5QrCode && isScanning) {
                        try {
                            await html5QrCode.stop();
                        } catch {
                            // Puede ya estar detenido si la cámara perdió permiso.
                        }
                    }
                    isScanning = false;
                    startBtn.classList.remove('hidden');
                    stopBtn.classList.add('hidden');
                    qrPlaceholder.classList.remove('hidden');
                };

                const startScanner = async () => {
                    if (isScanning) return;
                    if (typeof Html5Qrcode !== 'function') {
                        showCameraStatus('No se pudo cargar el escáner. Usa el campo de teléfono o código manual.');
                        return;
                    }

                    qrPlaceholder.classList.add('hidden');
                    cameraStatus.classList.add('hidden');
                    html5QrCode = html5QrCode || new Html5Qrcode('qr-reader');

                    try {
                        await html5QrCode.start(
                            { facingMode: 'environment' },
                            { fps: 10, qrbox: { width: 230, height: 230 } },
                            (decodedText) => {
                                if (!isRequestInFlight) redeemPayload(decodedText.trim());
                            },
                            () => {}
                        );
                        isScanning = true;
                        startBtn.classList.add('hidden');
                        stopBtn.classList.remove('hidden');
                    } catch {
                        qrPlaceholder.classList.remove('hidden');
                        showCameraStatus('No se pudo abrir la cámara (requiere permiso y HTTPS o localhost). Usa teléfono o código manual.');
                    }
                };

                const redeemPayload = async (payload, reuseUuid = null) => {
                    if (!payload || isRequestInFlight) return;
                    isRequestInFlight = true;

                    // Pausa inmediata para que la cámara no dispare múltiples canjes con el mismo frame.
                    if (html5QrCode && isScanning) {
                        try { html5QrCode.pause(true); } catch {}
                    }

                    const requestUuid = reuseUuid || createUuid();
                    const units = Number(unitsSelect.value) || 1;
                    pendingRetry = { payload, requestUuid };

                    try {
                        const response = await fetch(ENDPOINTS.redeem, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                            body: JSON.stringify({ payload, request_uuid: requestUuid, units }),
                        });

                        const json = await response.json().catch(() => null);

                        if (response.status === 401 && json?.error?.code === 'UNAUTHENTICATED') {
                            playFeedbackTone('rejected');
                            showOverlay({
                                theme: 'red',
                                badge: 'Sesión vencida',
                                title: 'RECHAZADO',
                                subtitle: 'Vuelve a iniciar sesión para continuar.',
                                detail: 'Recarga la página para entrar nuevamente.',
                            });
                            return;
                        }

                        const data = json?.data;
                        if (data && data.allowed === true) {
                            pendingRetry = null;
                            const remainingText = data.remaining_today !== null && data.remaining_today !== undefined
                                ? `Restan ${data.remaining_today} recarga(s) hoy · Canje #${data.redemption_id}`
                                : `Canje #${data.redemption_id}`;

                            if (data.code === 'OK_GRACE') {
                                playFeedbackTone('grace');
                                showOverlay({
                                    theme: 'yellow',
                                    badge: 'Período de gracia',
                                    title: 'APROBADO EN GRACIA',
                                    subtitle: 'Recordar renovación',
                                    detail: remainingText,
                                });
                            } else {
                                playFeedbackTone('approved');
                                showOverlay({
                                    theme: 'green',
                                    badge: data.code === 'IDEMPOTENT_OK' ? 'Ya registrado' : 'Canje válido',
                                    title: data.code === 'IDEMPOTENT_OK' ? 'YA REGISTRADO' : 'APROBADO',
                                    subtitle: data.code === 'IDEMPOTENT_OK'
                                        ? 'Este escaneo ya fue procesado (no duplicar entrega)'
                                        : 'Entregar recarga',
                                    detail: remainingText,
                                });
                            }
                            return;
                        }

                        pendingRetry = null;
                        playFeedbackTone('rejected');
                        const reason = data?.message || json?.error?.message || 'No se pudo validar el código.';
                        const code = data?.code || json?.error?.code || `HTTP_${response.status}`;
                        showOverlay({
                            theme: 'red',
                            badge: code,
                            title: 'RECHAZADO',
                            subtitle: reason,
                            detail: data?.remaining_today === 0 ? 'Límite diario completado.' : 'No entregar recarga.',
                        });
                    } catch {
                        playFeedbackTone('rejected');
                        showOverlay({
                            theme: 'red',
                            badge: 'Sin conexión',
                            title: 'ERROR DE RED',
                            subtitle: 'No se pudo confirmar con el servidor.',
                            detail: 'Reintenta: usamos el mismo ID para evitar duplicados.',
                            allowRetry: true,
                        });
                    } finally {
                        isRequestInFlight = false;
                    }
                };

                const renderPhoneResult = (info) => {
                    phoneResult.replaceChildren();
                    phoneResult.classList.remove('hidden');

                    const statusLabel = STATUS_LABELS[info.effective_status] || info.effective_status;
                    const badgeClass = info.effective_status === 'active'
                        ? 'bg-emerald-100 text-emerald-900'
                        : info.effective_status === 'grace'
                            ? 'bg-gold-100 text-navy-950'
                            : 'bg-red-100 text-red-800';

                    const head = document.createElement('div');
                    head.className = 'flex items-start justify-between gap-2';
                    const nameBox = document.createElement('div');
                    const nameEl = document.createElement('p');
                    nameEl.className = 'text-sm font-extrabold text-navy-950';
                    nameEl.textContent = info.customer_name;
                    const subEl = document.createElement('p');
                    subEl.className = 'text-xs text-slate-600';
                    subEl.textContent = `${info.document_id} · ${info.plan_name}`;
                    nameBox.append(nameEl, subEl);

                    const badge = document.createElement('span');
                    badge.className = `shrink-0 rounded-full px-2.5 py-1 text-[11px] font-extrabold ${badgeClass}`;
                    badge.textContent = statusLabel;
                    head.append(nameBox, badge);

                    const meta = document.createElement('p');
                    meta.className = 'text-xs font-semibold text-slate-700';
                    meta.textContent = `Hoy: ${info.used_today}/${info.daily_cap} · Vence: ${info.current_period_end || 'Sin activar'}`;

                    phoneResult.append(head, meta);

                    if (info.qr_payload) {
                        const btn = document.createElement('button');
                        btn.type = 'button';
                        btn.className = 'w-full rounded-xl bg-gold-500 hover:bg-gold-400 text-navy-950 font-extrabold text-sm px-4 py-3 transition min-h-[48px]';
                        btn.textContent = 'Validar y registrar recarga';
                        btn.addEventListener('click', () => redeemPayload(info.qr_payload));
                        phoneResult.append(btn);
                    } else {
                        const note = document.createElement('p');
                        note.className = 'text-xs font-bold text-red-700';
                        note.textContent = 'Suscripción sin QR activo (pendiente de pago o inactiva).';
                        phoneResult.append(note);
                    }
                };

                const setTab = (tabName) => {
                    document.querySelectorAll('[data-tab]').forEach((btn) => {
                        const active = btn.dataset.tab === tabName;
                        btn.setAttribute('aria-selected', String(active));
                        btn.className = active
                            ? 'rounded-lg py-2.5 text-xs font-extrabold bg-white text-navy-950 shadow-sm transition'
                            : 'rounded-lg py-2.5 text-xs font-extrabold text-slate-500 hover:text-navy-900 transition';
                    });
                    document.querySelectorAll('[data-tab-panel]').forEach((panel) => {
                        panel.classList.toggle('hidden', panel.dataset.tabPanel !== tabName);
                    });
                };

                document.querySelectorAll('[data-tab]').forEach((btn) => {
                    btn.addEventListener('click', () => setTab(btn.dataset.tab));
                });

                startBtn.addEventListener('click', startScanner);
                stopBtn.addEventListener('click', stopScanner);

                retryBtn.addEventListener('click', () => {
                    if (pendingRetry) redeemPayload(pendingRetry.payload, pendingRetry.requestUuid);
                });

                nextBtn.addEventListener('click', () => {
                    overlay.classList.add('hidden');
                    pendingRetry = null;
                    document.getElementById('manual-payload').value = '';
                    if (html5QrCode && isScanning) {
                        try { html5QrCode.resume(); } catch {}
                    }
                });

                document.getElementById('manual-code-form').addEventListener('submit', (event) => {
                    event.preventDefault();
                    const payload = document.getElementById('manual-payload').value.trim();
                    if (payload) redeemPayload(payload);
                });

                document.getElementById('phone-search-form').addEventListener('submit', async (event) => {
                    event.preventDefault();
                    const phone = document.getElementById('phone-input').value.trim();
                    if (!phone) return;

                    phoneResult.classList.remove('hidden');
                    phoneResult.textContent = 'Buscando...';

                    try {
                        const response = await fetch(ENDPOINTS.lookup, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                            body: JSON.stringify({ phone }),
                        });
                        const json = await response.json().catch(() => null);
                        if (!response.ok || !json?.ok) {
                            phoneResult.textContent = json?.error?.message || 'No se pudo buscar el cliente.';
                            return;
                        }
                        renderPhoneResult(json.data);
                    } catch {
                        phoneResult.textContent = 'Error de conexión al buscar el teléfono.';
                    }
                });

                setTab('phone');
            </script>
        <?php endif; ?>
    </main>
</body>
</html>
