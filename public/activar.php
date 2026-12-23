<?php
// public/activar.php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$requestedPlanId = filter_input(INPUT_GET, 'plan_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

/** @return array{store:array<string,string>,plan:array<string,int|float|string>} */
$loadActivationData = static function (string $root, int $preferredPlanId): array {
    $fallback = [
        'store' => [
            'name'             => 'Franwil Ferretería y +',
            'whatsapp'         => '584140000000',
            'pago_movil_bank'  => 'Configurar banco en .env',
            'pago_movil_phone' => '0414-0000000',
            'pago_movil_rif'   => 'J-00000000-0',
            'transfer_bank'    => 'Configurar banco en .env',
            'transfer_account' => '0000-0000-00-0000000000',
            'transfer_holder'  => 'Franwil Ferretería y +',
            'transfer_rif'     => 'J-00000000-0',
            'address'          => 'Franwil Ferretería y +',
            'hours'            => 'Lun–Sáb 8:00 a.m. – 6:00 p.m.',
        ],
        'plan' => [
            'id'                 => $preferredPlanId > 0 ? $preferredPlanId : 1,
            'name'               => 'Plan Agua Hogar',
            'price_usd'          => 6.00,
            'billing_days'       => 30,
            'max_bottles_family' => 3,
        ],
    ];

    try {
        $config = require $root . '/config/app.php';
        $pdo = require $root . '/config/db.php';

        $stmt = $preferredPlanId > 0
            ? $pdo->prepare('SELECT id, name, price_usd, billing_days, max_bottles_family FROM plans WHERE id = :id AND is_active = 1 LIMIT 1')
            : $pdo->query('SELECT id, name, price_usd, billing_days, max_bottles_family FROM plans WHERE is_active = 1 ORDER BY id ASC LIMIT 1');

        if ($stmt && $preferredPlanId > 0) {
            $stmt->execute(['id' => $preferredPlanId]);
        }
        $row = $stmt ? $stmt->fetch() : false;

        return [
            'store' => array_merge($fallback['store'], ['name' => (string) ($config['name'] ?? $fallback['store']['name'])], $config['store'] ?? []),
            'plan'  => $row !== false ? [
                'id'                 => (int) $row['id'],
                'name'               => (string) $row['name'],
                'price_usd'          => (float) $row['price_usd'],
                'billing_days'       => (int) $row['billing_days'],
                'max_bottles_family' => (int) $row['max_bottles_family'],
            ] : $fallback['plan'],
        ];
    } catch (Throwable) {
        // Permite revisar la interfaz en local antes de completar .env o importar la BD.
        return $fallback;
    }
};

$data = $loadActivationData($projectRoot, (int) $requestedPlanId);
$store = $data['store'];
$plan = $data['plan'];
$priceFormatted = number_format((float) $plan['price_usd'], 2);

$clientBootstrap = json_encode([
    'planId'        => (int) $plan['id'],
    'planName'      => (string) $plan['name'],
    'priceUsd'      => $priceFormatted,
    'whatsapp'      => (string) $store['whatsapp'],
    'apiEndpoint'   => 'api/submit_payment.php',
    'instructions'  => [
        'pago_movil' => [
            'title' => 'Datos para Pago Móvil',
            'note'  => 'Realiza el pago equivalente a $' . $priceFormatted . ' y anota los últimos 4 a 8 dígitos de la referencia.',
            'rows'  => [
                ['label' => 'Banco',    'value' => (string) $store['pago_movil_bank'],  'copyable' => false],
                ['label' => 'Teléfono', 'value' => (string) $store['pago_movil_phone'], 'copyable' => true],
                ['label' => 'RIF / CI', 'value' => (string) $store['pago_movil_rif'],   'copyable' => true],
                ['label' => 'Monto',    'value' => '$' . $priceFormatted . ' (al cambio BCV)', 'copyable' => false],
            ],
        ],
        'transfer' => [
            'title' => 'Datos para Transferencia Bancaria',
            'note'  => 'Transfiere el equivalente a $' . $priceFormatted . ' e ingresa el número de referencia.',
            'rows'  => [
                ['label' => 'Banco',   'value' => (string) $store['transfer_bank'],    'copyable' => false],
                ['label' => 'Cuenta',  'value' => (string) $store['transfer_account'], 'copyable' => true],
                ['label' => 'Titular', 'value' => (string) $store['transfer_holder'],  'copyable' => false],
                ['label' => 'RIF / CI','value' => (string) $store['transfer_rif'],     'copyable' => true],
            ],
        ],
        'cash' => [
            'title' => 'Pago en Efectivo en Tienda',
            'note'  => 'Acércate a caja con $' . $priceFormatted . ' exacto o equivalente. No necesitas referencia ni comprobante.',
            'rows'  => [
                ['label' => 'Tienda',  'value' => (string) $store['address'], 'copyable' => false],
                ['label' => 'Horario', 'value' => (string) $store['hours'],   'copyable' => false],
            ],
        ],
        'card' => [
            'title' => 'Pago con Tarjeta en Punto de Venta',
            'note'  => 'Después de pasar tu tarjeta en tienda, ingresa el número de aprobación o últimos dígitos del voucher.',
            'rows'  => [
                ['label' => 'Monto',  'value' => '$' . $priceFormatted,       'copyable' => false],
                ['label' => 'Tienda', 'value' => (string) $store['address'],  'copyable' => false],
            ],
        ],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

$methods = [
    ['id' => 'pago_movil', 'label' => 'Pago Móvil',    'hint' => 'Inmediato'],
    ['id' => 'transfer',   'label' => 'Transferencia', 'hint' => 'Bancaria'],
    ['id' => 'cash',       'label' => 'Efectivo',      'hint' => 'En tienda'],
    ['id' => 'card',       'label' => 'Tarjeta',       'hint' => 'Punto de venta'],
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activar <?= $esc((string) $plan['name']) ?> | <?= $esc((string) $store['name']) ?></title>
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
</head>
<body class="bg-slate-50 text-slate-900 font-sans antialiased min-h-screen flex flex-col">
    <header class="bg-navy-950 text-white border-b border-white/10">
        <div class="max-w-xl mx-auto px-4 h-16 flex items-center justify-between gap-3">
            <a href="index.php" class="inline-flex items-center gap-1.5 text-sm font-semibold text-slate-200 hover:text-white transition">
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m15 18-6-6 6-6"/>
                </svg>
                Volver
            </a>
            <span class="text-sm font-extrabold tracking-tight">
                FRANWIL <span class="text-gold-400 font-medium">Ferretería y +</span>
            </span>
        </div>
    </header>

    <main class="flex-1 w-full max-w-xl mx-auto px-4 py-6 sm:py-10">
        <div class="rounded-2xl bg-navy-900 text-white p-4 sm:p-5 flex items-center justify-between gap-4 shadow-sm">
            <div>
                <p class="text-[11px] font-bold uppercase tracking-wider text-gold-400">¡Tapa gratis al activar!</p>
                <h1 class="text-lg sm:text-xl font-extrabold leading-tight mt-0.5"><?= $esc((string) $plan['name']) ?></h1>
                <p class="text-xs text-slate-300 mt-0.5">
                    <?= (int) $plan['billing_days'] ?> días &bull; Máx. <?= (int) $plan['max_bottles_family'] ?> botellones por familia
                </p>
            </div>
            <div class="text-right shrink-0">
                <span class="block text-2xl font-extrabold text-gold-400 leading-none">$<?= $esc($priceFormatted) ?></span>
                <span class="block text-[11px] text-slate-300 mt-1">al mes</span>
            </div>
        </div>

        <ol class="mt-6 grid grid-cols-3 gap-2 text-center" aria-label="Progreso de activación">
            <li data-step-indicator="1" class="rounded-xl px-2 py-2.5 text-xs font-bold border transition">
                <span class="block text-[11px] opacity-80">Paso 1</span>
                Tus datos
            </li>
            <li data-step-indicator="2" class="rounded-xl px-2 py-2.5 text-xs font-bold border transition">
                <span class="block text-[11px] opacity-80">Paso 2</span>
                Pago
            </li>
            <li data-step-indicator="3" class="rounded-xl px-2 py-2.5 text-xs font-bold border transition">
                <span class="block text-[11px] opacity-80">Paso 3</span>
                WhatsApp
            </li>
        </ol>

        <div id="global-alert" role="alert" class="hidden mt-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 font-medium"></div>

        <form id="activation-form" novalidate class="mt-5 rounded-2xl bg-white border border-slate-200 shadow-sm p-5 sm:p-6">
            <input type="hidden" name="plan_id" value="<?= (int) $plan['id'] ?>">

            <section data-step-panel="1" class="space-y-4">
                <div>
                    <h2 class="text-lg font-extrabold text-navy-950">¿A nombre de quién activamos?</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Todos los campos son obligatorios para continuar.</p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="first_names" class="block text-sm font-semibold text-navy-900 mb-1.5">Nombres <span class="text-gold-600">*</span></label>
                        <input id="first_names" name="first_names" type="text" autocomplete="given-name" required maxlength="75"
                               placeholder="Ej: Alberto José"
                               class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                        <p data-error-for="first_names" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                    </div>

                    <div>
                        <label for="last_names" class="block text-sm font-semibold text-navy-900 mb-1.5">Apellidos <span class="text-gold-600">*</span></label>
                        <input id="last_names" name="last_names" type="text" autocomplete="family-name" required maxlength="75"
                               placeholder="Ej: Graterol"
                               class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                        <p data-error-for="last_names" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                    </div>
                </div>

                <div>
                    <label for="document_id" class="block text-sm font-semibold text-navy-900 mb-1.5">Cédula <span class="text-gold-600">*</span></label>
                    <input id="document_id" name="document_id" type="text" autocomplete="off" required maxlength="20"
                           placeholder="Ej: V-12345678"
                           class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 uppercase focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    <p data-error-for="document_id" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                </div>

                <div>
                    <label for="phone" class="block text-sm font-semibold text-navy-900 mb-1.5">Teléfono <span class="text-gold-600">*</span></label>
                    <input id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" required maxlength="20"
                           placeholder="Ej: 04141234567"
                           class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    <p data-error-for="phone" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                </div>

                <div>
                    <label for="email" class="block text-sm font-semibold text-navy-900 mb-1.5">Correo <span class="text-gold-600">*</span></label>
                    <input id="email" name="email" type="email" inputmode="email" autocomplete="email" required maxlength="150"
                           placeholder="Ej: alberto@correo.com"
                           class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    <p data-error-for="email" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                </div>

                <button type="button" id="btn-next-step"
                        class="w-full rounded-xl bg-navy-900 hover:bg-navy-800 text-white font-bold text-base px-5 py-3.5 transition min-h-[50px]">
                    Continuar al pago &rarr;
                </button>
            </section>

            <section data-step-panel="2" class="hidden space-y-5">
                <div>
                    <h2 class="text-lg font-extrabold text-navy-950">Selecciona tu método de pago</h2>
                    <p class="text-xs text-slate-500 mt-0.5">Sigue las instrucciones y registra tu pago abajo.</p>
                </div>

                <fieldset>
                    <legend class="sr-only">Método de pago</legend>
                    <div class="grid grid-cols-2 gap-2.5">
                        <?php foreach ($methods as $index => $method): ?>
                            <label class="relative cursor-pointer">
                                <input type="radio" name="method" value="<?= $esc($method['id']) ?>"
                                       class="peer sr-only" <?= $index === 0 ? 'checked' : '' ?>>
                                <span class="block rounded-xl border-2 border-slate-200 bg-white px-3.5 py-3 transition
                                             peer-checked:border-gold-500 peer-checked:bg-gold-50 peer-focus-visible:ring-2 peer-focus-visible:ring-gold-500">
                                    <span class="block text-sm font-bold text-navy-950"><?= $esc($method['label']) ?></span>
                                    <span class="block text-[11px] text-slate-500 mt-0.5"><?= $esc($method['hint']) ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p data-error-for="method" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                </fieldset>

                <div id="payment-instructions" class="rounded-xl bg-navy-900/5 border border-navy-900/15 p-4 space-y-3"></div>

                <div id="reference-group">
                    <label for="reference" class="block text-sm font-semibold text-navy-900 mb-1.5">
                        Número de referencia <span id="reference-req-tag" class="text-gold-600">*</span>
                    </label>
                    <input id="reference" name="reference" type="text" maxlength="100"
                           placeholder="Ej: 123456"
                           class="w-full rounded-xl border border-slate-300 px-3.5 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-gold-500 focus:border-gold-500">
                    <p data-error-for="reference" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                </div>

                <div>
                    <label for="proof" class="block text-sm font-semibold text-navy-900 mb-1.5">
                        Comprobante <span class="text-xs font-normal text-slate-500">(opcional · JPG, PNG o PDF, máx. 5 MB)</span>
                    </label>
                    <label for="proof" class="flex items-center justify-between gap-3 rounded-xl border border-dashed border-slate-300 hover:border-gold-500 bg-slate-50 px-4 py-3.5 cursor-pointer transition">
                        <span id="proof-label" class="text-sm text-slate-600 truncate">Toca para adjuntar captura o PDF</span>
                        <span class="shrink-0 rounded-lg bg-white border border-slate-200 px-3 py-1.5 text-xs font-bold text-navy-900">Subir</span>
                    </label>
                    <input id="proof" name="proof" type="file" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" class="sr-only">
                    <p data-error-for="proof" class="hidden mt-1 text-xs font-medium text-red-600"></p>
                </div>

                <div class="flex gap-3 pt-1">
                    <button type="button" id="btn-prev-step"
                            class="rounded-xl border border-slate-300 hover:bg-slate-50 text-slate-700 font-semibold text-sm px-4 py-3.5 transition min-h-[50px]">
                        &larr; Atrás
                    </button>
                    <button type="submit" id="btn-submit"
                            class="flex-1 inline-flex items-center justify-center gap-2 rounded-xl bg-gold-500 hover:bg-gold-400 disabled:opacity-60 disabled:cursor-not-allowed text-navy-950 font-extrabold text-base px-5 py-3.5 shadow-sm transition min-h-[50px]">
                        <span id="btn-submit-text">Enviar y activar</span>
                    </button>
                </div>
            </section>
        </form>

        <section id="step-success" data-step-panel="3" class="hidden mt-5 rounded-2xl bg-white border border-slate-200 shadow-sm p-6 text-center space-y-5">
            <div class="mx-auto w-14 h-14 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center">
                <svg class="w-8 h-8" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M20 6 9 17l-5-5"/>
                </svg>
            </div>

            <div>
                <h2 class="text-xl font-extrabold text-navy-950">¡Solicitud registrada!</h2>
                <p class="text-sm text-slate-600 mt-1.5">
                    Avísanos por WhatsApp para verificar tu pago y activar tu código QR en minutos.
                </p>
            </div>

            <dl id="success-summary" class="rounded-xl bg-slate-50 border border-slate-200 p-4 text-left text-sm space-y-2"></dl>

            <a id="whatsapp-link" href="#" target="_blank" rel="noopener noreferrer"
               class="w-full inline-flex items-center justify-center gap-2.5 rounded-xl bg-[#16A34A] hover:bg-[#15803D] text-white font-extrabold text-base px-5 py-4 shadow-md transition min-h-[54px]">
                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                    <path d="M12 2a10 10 0 0 0-8.66 15l-1.2 4.39 4.5-1.18A10 10 0 1 0 12 2zm5.5 14.12c-.23.65-1.36 1.24-1.88 1.3-.49.05-1.1.08-1.78-.14-.41-.13-.94-.31-1.62-.6-2.85-1.23-4.7-4.11-4.84-4.3-.14-.19-1.16-1.54-1.16-2.94 0-1.4.73-2.09.99-2.37.26-.29.57-.36.76-.36h.55c.17 0 .41-.07.64.49.24.57.81 1.97.88 2.12.07.14.12.31.02.5-.1.19-.14.31-.29.48-.14.17-.3.37-.43.5-.14.14-.29.3-.13.59.17.29.74 1.22 1.59 1.97 1.1.98 2.02 1.28 2.31 1.42.29.14.45.12.62-.07.17-.19.72-.84.91-1.13.19-.29.38-.24.64-.14.26.1 1.66.78 1.95.92.29.14.48.22.55.34.07.12.07.69-.16 1.34z"/>
                </svg>
                Avisar de mi pago por WhatsApp
            </a>

            <a href="index.php" class="block text-sm font-semibold text-navy-900 hover:underline">
                Volver al inicio
            </a>
        </section>
    </main>

    <script>
        const CONFIG = <?= $clientBootstrap ?>;

        const METHOD_LABELS = Object.freeze({
            pago_movil: 'Pago Móvil',
            transfer: 'Transferencia',
            cash: 'Efectivo en tienda',
            card: 'Tarjeta / Punto de venta',
        });

        const STEP_ONE_FIELDS = Object.freeze(['first_names', 'last_names', 'document_id', 'phone', 'email']);
        const MAX_PROOF_BYTES = 5 * 1024 * 1024;
        const ALLOWED_EXTENSIONS = Object.freeze(['jpg', 'jpeg', 'png', 'pdf']);

        const form = document.getElementById('activation-form');
        const successPanel = document.getElementById('step-success');
        const globalAlert = document.getElementById('global-alert');
        const instructionsBox = document.getElementById('payment-instructions');
        const referenceGroup = document.getElementById('reference-group');
        const referenceInput = document.getElementById('reference');
        const proofInput = document.getElementById('proof');
        const proofLabel = document.getElementById('proof-label');
        const submitBtn = document.getElementById('btn-submit');
        const submitBtnText = document.getElementById('btn-submit-text');

        let currentStep = 1;

        const createEl = (tag, className, text = '') => {
            const el = document.createElement(tag);
            if (className) el.className = className;
            if (text) el.textContent = text;
            return el;
        };

        const setStep = (step) => {
            currentStep = step;
            document.querySelectorAll('[data-step-indicator]').forEach((item) => {
                const n = Number(item.dataset.stepIndicator);
                item.className = n === step
                    ? 'rounded-xl px-2 py-2.5 text-xs font-bold border border-gold-500 bg-gold-50 text-navy-950 transition'
                    : n < step
                        ? 'rounded-xl px-2 py-2.5 text-xs font-bold border border-emerald-200 bg-emerald-50 text-emerald-800 transition'
                        : 'rounded-xl px-2 py-2.5 text-xs font-bold border border-slate-200 bg-white text-slate-400 transition';
            });

            document.querySelectorAll('[data-step-panel]').forEach((panel) => {
                panel.classList.toggle('hidden', Number(panel.dataset.stepPanel) !== step);
            });

            form.classList.toggle('hidden', step === 3);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        };

        const showAlert = (message) => {
            globalAlert.textContent = message;
            globalAlert.classList.remove('hidden');
        };

        const clearErrors = () => {
            globalAlert.classList.add('hidden');
            globalAlert.textContent = '';
            document.querySelectorAll('[data-error-for]').forEach((el) => {
                el.classList.add('hidden');
                el.textContent = '';
            });
            form.querySelectorAll('input').forEach((input) => {
                input.classList.remove('border-red-500');
                input.removeAttribute('aria-invalid');
            });
        };

        const applyFieldErrors = (details) => {
            let firstInvalidStep = null;

            Object.entries(details).forEach(([field, message]) => {
                const errorEl = document.querySelector(`[data-error-for="${field}"]`);
                const inputEl = form.querySelector(`[name="${field}"]`);
                if (errorEl) {
                    errorEl.textContent = String(message);
                    errorEl.classList.remove('hidden');
                }
                if (inputEl && inputEl.type !== 'radio' && inputEl.type !== 'file') {
                    inputEl.classList.add('border-red-500');
                    inputEl.setAttribute('aria-invalid', 'true');
                }
                if (STEP_ONE_FIELDS.includes(field)) firstInvalidStep = 1;
            });

            if (firstInvalidStep === 1) setStep(1);
        };

        const validateStepOne = () => {
            clearErrors();
            const errors = {};
            const firstNames = form.first_names.value.trim();
            const lastNames = form.last_names.value.trim();
            const docNormalized = form.document_id.value.replace(/[^0-9A-Za-z]/g, '').toUpperCase();
            const phoneDigits = form.phone.value.replace(/\D+/g, '');
            const email = form.email.value.trim();

            if (firstNames.length < 2) errors.first_names = 'Ingresa tus nombres.';
            if (lastNames.length < 2) errors.last_names = 'Ingresa tus apellidos.';
            if (!/^[VEJGP]?\d{5,10}$/.test(docNormalized)) errors.document_id = 'Ingresa una cédula válida (ej: V-12345678).';
            if (phoneDigits.length < 10 || phoneDigits.length > 15) errors.phone = 'Ingresa un teléfono válido (10 a 15 dígitos).';
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) errors.email = 'Ingresa un correo electrónico válido.';

            if (Object.keys(errors).length > 0) {
                applyFieldErrors(errors);
                return false;
            }
            return true;
        };

        const selectedMethod = () => form.querySelector('input[name="method"]:checked')?.value || 'pago_movil';

        const copyValue = async (button, value) => {
            try {
                await navigator.clipboard.writeText(value);
                const previous = button.textContent;
                button.textContent = 'Copiado';
                setTimeout(() => { button.textContent = previous; }, 1400);
            } catch {
                button.textContent = 'Manual';
            }
        };

        const renderInstructions = (method) => {
            const info = CONFIG.instructions[method];
            instructionsBox.replaceChildren();

            instructionsBox.appendChild(createEl('h3', 'text-sm font-extrabold text-navy-950', info.title));
            const list = createEl('dl', 'space-y-2 text-sm');

            info.rows.forEach(({ label, value, copyable }) => {
                const row = createEl('div', 'flex items-center justify-between gap-2 bg-white rounded-lg border border-slate-200 px-3 py-2');
                const textWrap = createEl('div', 'min-w-0');
                textWrap.appendChild(createEl('dt', 'text-[11px] font-semibold uppercase tracking-wide text-slate-500', label));
                textWrap.appendChild(createEl('dd', 'font-bold text-navy-950 break-all', value));
                row.appendChild(textWrap);

                if (copyable) {
                    const copyBtn = createEl('button', 'shrink-0 rounded-md bg-navy-900 hover:bg-navy-800 text-white text-[11px] font-bold px-2.5 py-1.5 transition', 'Copiar');
                    copyBtn.type = 'button';
                    copyBtn.addEventListener('click', () => copyValue(copyBtn, value));
                    row.appendChild(copyBtn);
                }
                list.appendChild(row);
            });

            instructionsBox.appendChild(list);
            instructionsBox.appendChild(createEl('p', 'text-xs text-slate-600 leading-relaxed', info.note));

            // El backend exige referencia para todo método distinto a efectivo.
            const needsReference = method !== 'cash';
            referenceGroup.classList.toggle('hidden', !needsReference);
            referenceInput.required = needsReference;
            if (!needsReference) referenceInput.value = '';
        };

        const buildWhatsAppMessage = (payload, result) => {
            const lines = [
                'Hola Franwil, acabo de registrar mi pago:',
                `• Plan: ${CONFIG.planName} ($${result.amount_usd})`,
                `• Cliente: ${payload.fullName} (${payload.documentId})`,
                `• Método: ${METHOD_LABELS[payload.method] || payload.method}`,
                payload.reference ? `• Referencia: ${payload.reference}` : null,
                `• Pago #${result.payment_id} / Suscripción #${result.subscription_id}`,
                '',
                'Quedo atento a la verificación para recibir mi QR.',
            ].filter((line) => line !== null);

            return `https://wa.me/${CONFIG.whatsapp}?text=${encodeURIComponent(lines.join('\n'))}`;
        };

        const renderSuccess = (payload, result) => {
            const summary = document.getElementById('success-summary');
            summary.replaceChildren();

            const rows = [
                ['Nº de pago', `#${result.payment_id}`],
                ['Plan', `${CONFIG.planName} ($${result.amount_usd})`],
                ['Cliente', `${payload.fullName} · ${payload.documentId}`],
                ['Método', METHOD_LABELS[payload.method] || payload.method],
                payload.reference ? ['Referencia', payload.reference] : null,
                ['Estado', 'Pendiente de verificación'],
            ].filter(Boolean);

            rows.forEach(([label, value]) => {
                const row = createEl('div', 'flex justify-between gap-3');
                row.appendChild(createEl('dt', 'text-slate-500 font-medium', label));
                row.appendChild(createEl('dd', 'text-navy-950 font-bold text-right', value));
                summary.appendChild(row);
            });

            document.getElementById('whatsapp-link').href = buildWhatsAppMessage(payload, result);
            setStep(3);
        };

        const validateProofFile = (file) => {
            if (!file) return null;
            const ext = file.name.split('.').pop()?.toLowerCase() || '';
            if (!ALLOWED_EXTENSIONS.includes(ext)) return 'El comprobante debe ser JPG, PNG o PDF.';
            if (file.size > MAX_PROOF_BYTES) return 'El comprobante supera el máximo de 5 MB.';
            return null;
        };

        document.getElementById('btn-next-step').addEventListener('click', () => {
            if (validateStepOne()) setStep(2);
        });

        document.getElementById('btn-prev-step').addEventListener('click', () => {
            clearErrors();
            setStep(1);
        });

        form.querySelectorAll('input[name="method"]').forEach((radio) => {
            radio.addEventListener('change', () => renderInstructions(radio.value));
        });

        proofInput.addEventListener('change', () => {
            const file = proofInput.files?.[0];
            if (!file) {
                proofLabel.textContent = 'Toca para adjuntar captura o PDF';
                return;
            }
            const sizeKb = Math.max(1, Math.round(file.size / 1024));
            proofLabel.textContent = `${file.name} (${sizeKb} KB)`;
        });

        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (currentStep === 1) {
                if (validateStepOne()) setStep(2);
                return;
            }
            if (!validateStepOne()) return;

            const method = selectedMethod();
            const reference = referenceInput.value.trim();
            const proofFile = proofInput.files?.[0] || null;
            const clientErrors = {};

            if (method !== 'cash' && reference === '') {
                clientErrors.reference = 'Ingresa la referencia del pago.';
            }
            const proofError = validateProofFile(proofFile);
            if (proofError) clientErrors.proof = proofError;

            if (Object.keys(clientErrors).length > 0) {
                applyFieldErrors(clientErrors);
                return;
            }

            submitBtn.disabled = true;
            submitBtnText.textContent = 'Enviando...';

            try {
                const formData = new FormData(form);
                if (!proofFile) formData.delete('proof');

                const response = await fetch(CONFIG.apiEndpoint, {
                    method: 'POST',
                    body: formData,
                    headers: { Accept: 'application/json' },
                });

                const json = await response.json().catch(() => null);
                if (!response.ok || !json?.ok) {
                    const details = json?.error?.details;
                    if (details && typeof details === 'object') {
                        applyFieldErrors(details);
                    }
                    showAlert(json?.error?.message || 'No pudimos registrar tu pago. Intenta nuevamente.');
                    return;
                }

                renderSuccess(
                    {
                        fullName: `${form.first_names.value.trim()} ${form.last_names.value.trim()}`,
                        documentId: form.document_id.value.trim().toUpperCase(),
                        method,
                        reference,
                    },
                    json.data
                );
            } catch {
                showAlert('Error de conexión con el servidor. Verifica tu internet e intenta de nuevo.');
            } finally {
                submitBtn.disabled = false;
                submitBtnText.textContent = 'Enviar y activar';
            }
        });

        renderInstructions(selectedMethod());
        setStep(1);
    </script>
</body>
</html>
