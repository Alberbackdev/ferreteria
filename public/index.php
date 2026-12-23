<?php
// public/index.php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);

/** @return callable(string):string */
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

/** @return array{store:array<string,string>,plan:array<string,int|float|string>} */
$loadLandingData = static function (string $root): array {
    $fallback = [
        'store' => [
            'name'     => 'Franwil Ferretería y +',
            'whatsapp' => '584140000000',
            'address'  => 'Franwil Ferretería y +',
            'hours'    => 'Lun–Sáb 8:00 a.m. – 6:00 p.m.',
        ],
        'plan' => [
            'id'                 => 1,
            'name'               => 'Plan Agua Hogar',
            'price_usd'          => 6.00,
            'billing_days'       => 30,
            'max_bottles_family' => 3,
            'daily_refill_cap'   => 1,
            'grace_hours'        => 48,
        ],
    ];

    try {
        $config = require $root . '/config/app.php';
        $pdo = require $root . '/config/db.php';

        $stmt = $pdo->query(
            "SELECT id, name, price_usd, billing_days, max_bottles_family, daily_refill_cap, grace_hours
               FROM plans
              WHERE is_active = 1
              ORDER BY id ASC
              LIMIT 1"
        );
        $row = $stmt ? $stmt->fetch() : false;

        return [
            'store' => [
                'name'     => (string) ($config['name'] ?? $fallback['store']['name']),
                'whatsapp' => (string) ($config['store']['whatsapp'] ?? $fallback['store']['whatsapp']),
                'address'  => (string) ($config['store']['address'] ?? $fallback['store']['address']),
                'hours'    => (string) ($config['store']['hours'] ?? $fallback['store']['hours']),
            ],
            'plan' => $row !== false ? [
                'id'                 => (int) $row['id'],
                'name'               => (string) $row['name'],
                'price_usd'          => (float) $row['price_usd'],
                'billing_days'       => (int) $row['billing_days'],
                'max_bottles_family' => (int) $row['max_bottles_family'],
                'daily_refill_cap'   => (int) $row['daily_refill_cap'],
                'grace_hours'        => (int) $row['grace_hours'],
            ] : $fallback['plan'],
        ];
    } catch (Throwable) {
        // Permite previsualizar la landing aunque .env o la BD aún no estén configurados en XAMPP.
        return $fallback;
    }
};

$formatPrice = static fn (float $amount): string => fmod($amount, 1.0) === 0.0
    ? number_format($amount, 0)
    : number_format($amount, 2);

$buildWhatsAppUrl = static fn (string $phone, string $message): string =>
    'https://wa.me/' . rawurlencode($phone) . '?text=' . rawurlencode($message);

$data = $loadLandingData($projectRoot);
$store = $data['store'];
$plan = $data['plan'];

$priceLabel = $formatPrice((float) $plan['price_usd']);
$activateUrl = 'activar.php?plan_id=' . (int) $plan['id'];
$dailyCapLabel = (int) $plan['daily_refill_cap'] === 1
    ? '1 recarga por día'
    : (int) $plan['daily_refill_cap'] . ' recargas por día';

$upcomingPlans = [
    [
        'tag'      => 'Consumibles',
        'name'     => 'Hogar Seguro',
        'subtitle' => 'Todo lo esencial de mantenimiento para tu casa, mes a mes.',
        'items'    => [
            'Reposición programada de consumibles del hogar',
            'Bombillos, baterías, cintas y básicos eléctricos',
            'Precio fijo mensual con retiro rápido en tienda',
        ],
        'wa_text'  => 'Hola Franwil, avísame cuando esté disponible el plan Hogar Seguro.',
    ],
    [
        'tag'      => 'Contratistas',
        'name'     => 'Club Maestro',
        'subtitle' => 'Pensado para albañiles, plomeros, electricistas y técnicos.',
        'items'    => [
            'Descuentos preferenciales en materiales y consumibles',
            'Atención prioritaria y apartado rápido por WhatsApp',
            'Beneficios exclusivos en herramientas y accesorios',
        ],
        'wa_text'  => 'Hola Franwil, quiero información cuando lancen el Club Maestro.',
    ],
];

$steps = [
    [
        'num'   => '1',
        'title' => 'Activa tu plan',
        'desc'  => 'Deja tus datos y reporta tu pago (Pago Móvil, transferencia, efectivo o tarjeta) en menos de 2 minutos.',
    ],
    [
        'num'   => '2',
        'title' => 'Recibe tu QR',
        'desc'  => 'Validamos tu pago y te enviamos tu pase digital directo a tu WhatsApp.',
    ],
    [
        'num'   => '3',
        'title' => 'Recarga en tienda',
        'desc'  => 'Trae tu botellón, muestra tu código QR y llévate agua purificada al instante.',
    ],
];
?>
<!DOCTYPE html>
<html lang="es" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $esc($plan['name']) ?> — Solo $<?= $esc($priceLabel) ?>/mes | <?= $esc($store['name']) ?></title>
    <meta name="description" content="Recargas ilimitadas de agua purificada en <?= $esc($store['name']) ?> por solo $<?= $esc($priceLabel) ?>/mes. Máximo <?= (int) $plan['max_bottles_family'] ?> botellones por familia y ¡tapa gratis!">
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
<body class="bg-white text-slate-900 font-sans antialiased pb-20 sm:pb-0">
    <header class="sticky top-0 z-40 bg-navy-950/95 backdrop-blur border-b border-white/10">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
            <a href="index.php" class="flex items-center gap-2.5 text-white">
                <span class="w-9 h-9 rounded-lg bg-gold-500 text-navy-950 flex items-center justify-center shadow-sm shrink-0">
                    <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                    </svg>
                </span>
                <span class="leading-tight">
                    <span class="block text-sm font-extrabold tracking-tight">FRANWIL</span>
                    <span class="block text-[11px] font-medium text-gold-400">Ferretería y +</span>
                </span>
            </a>

            <a href="<?= $esc($activateUrl) ?>"
               class="inline-flex items-center justify-center rounded-lg bg-gold-500 hover:bg-gold-400 active:scale-[0.99] text-navy-950 font-bold text-sm px-4 py-2 transition">
                Activar plan
            </a>
        </div>
    </header>

    <main>
        <section class="relative overflow-hidden bg-navy-900 text-white">
            <div class="absolute inset-0 bg-[radial-gradient(circle_at_top_right,rgba(245,158,11,0.20),transparent_50%)] pointer-events-none"></div>
            <div class="max-w-5xl mx-auto px-4 sm:px-6 py-12 sm:py-20 relative">
                <div class="grid gap-10 lg:grid-cols-12 lg:items-center">
                    <div class="lg:col-span-7">
                        <div class="inline-flex items-center gap-2 rounded-full bg-gold-500/15 border border-gold-400/40 px-3.5 py-1.5 text-xs font-semibold text-gold-400 mb-5">
                            <span class="w-2 h-2 rounded-full bg-gold-400"></span>
                            <?= $esc($plan['name']) ?> &bull; ¡Tapa gratis!
                        </div>

                        <h1 class="text-3xl sm:text-5xl font-extrabold tracking-tight leading-[1.1]">
                            Agua purificada todo el mes por
                            <span class="text-gold-400">solo $<?= $esc($priceLabel) ?>/mes</span>
                        </h1>

                        <p class="mt-4 text-base sm:text-lg text-slate-200 max-w-xl leading-relaxed">
                            Recargas ilimitadas de agua purificada para tu casa, hasta
                            <strong class="text-white"><?= (int) $plan['max_bottles_family'] ?> botellones por familia</strong>,
                            sin hacer filas largas y con tu <strong class="text-gold-400">¡tapa nueva gratis!</strong>
                        </p>

                        <div class="mt-7 flex flex-col sm:flex-row gap-3">
                            <a href="<?= $esc($activateUrl) ?>"
                               class="inline-flex items-center justify-center gap-2 rounded-xl bg-gold-500 hover:bg-gold-400 text-navy-950 font-extrabold text-base px-6 py-4 shadow-lg shadow-gold-500/20 transition min-h-[52px]">
                                Activar mi plan por $<?= $esc($priceLabel) ?>
                                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>
                                </svg>
                            </a>
                            <a href="#como-funciona"
                               class="inline-flex items-center justify-center rounded-xl border border-white/25 hover:border-white/50 text-white font-semibold text-base px-6 py-4 transition min-h-[52px]">
                                Ver cómo funciona
                            </a>
                        </div>

                        <p class="mt-4 text-xs text-slate-300">
                            Vigencia de <?= (int) $plan['billing_days'] ?> días &bull; <?= $esc($dailyCapLabel) ?> por suscripción &bull; <?= (int) $plan['grace_hours'] ?>h de gracia al renovar.
                        </p>
                    </div>

                    <div class="lg:col-span-5">
                        <div class="rounded-2xl bg-white text-slate-900 p-6 sm:p-7 shadow-2xl border-t-4 border-gold-500">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="text-xs font-bold uppercase tracking-wider text-gold-600">Plan destacado</p>
                                    <h2 class="text-xl font-extrabold text-navy-900 mt-0.5"><?= $esc($plan['name']) ?></h2>
                                </div>
                                <span class="rounded-full bg-gold-100 text-navy-900 text-xs font-extrabold px-3 py-1 whitespace-nowrap">
                                    ¡Tapa gratis!
                                </span>
                            </div>

                            <div class="mt-5 flex items-baseline gap-1.5 border-b border-slate-200 pb-5">
                                <span class="text-5xl font-extrabold text-navy-950 tracking-tight">$<?= $esc($priceLabel) ?></span>
                                <span class="text-sm font-semibold text-slate-500">/ mes (<?= (int) $plan['billing_days'] ?> días)</span>
                            </div>

                            <ul class="mt-5 space-y-3 text-sm text-slate-700">
                                <li class="flex items-start gap-2.5">
                                    <svg class="w-5 h-5 text-gold-600 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                                    <span><strong>Recargas ilimitadas</strong> de agua purificada durante el mes <span class="text-slate-500">(<?= $esc($dailyCapLabel) ?>)</span></span>
                                </li>
                                <li class="flex items-start gap-2.5">
                                    <svg class="w-5 h-5 text-gold-600 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                                    <span>Máximo <strong><?= (int) $plan['max_bottles_family'] ?> botellones por familia</strong></span>
                                </li>
                                <li class="flex items-start gap-2.5">
                                    <svg class="w-5 h-5 text-gold-600 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                                    <span><strong>¡Tapa gratis!</strong> incluida con tu activación</span>
                                </li>
                                <li class="flex items-start gap-2.5">
                                    <svg class="w-5 h-5 text-gold-600 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                                    <span><strong><?= (int) $plan['grace_hours'] ?> horas de gracia</strong> para renovar sin quedarte sin agua</span>
                                </li>
                            </ul>

                            <a href="<?= $esc($activateUrl) ?>"
                               class="mt-6 w-full inline-flex items-center justify-center rounded-xl bg-navy-900 hover:bg-navy-800 text-white font-bold text-sm px-5 py-3.5 transition min-h-[48px]">
                                Quiero mi <?= $esc($plan['name']) ?>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section id="como-funciona" class="py-14 sm:py-20 bg-slate-50 border-b border-slate-200">
            <div class="max-w-5xl mx-auto px-4 sm:px-6">
                <div class="text-center max-w-xl mx-auto">
                    <p class="text-xs font-bold uppercase tracking-widest text-gold-600">Sin complicaciones</p>
                    <h2 class="mt-2 text-2xl sm:text-3xl font-extrabold text-navy-950">Empieza en solo 3 pasos</h2>
                </div>

                <div class="mt-10 grid gap-5 sm:grid-cols-3">
                    <?php foreach ($steps as $step): ?>
                        <article class="rounded-2xl bg-white p-6 border border-slate-200 shadow-sm">
                            <span class="w-10 h-10 rounded-xl bg-navy-900 text-gold-400 font-extrabold text-lg flex items-center justify-center">
                                <?= $esc($step['num']) ?>
                            </span>
                            <h3 class="mt-4 text-lg font-bold text-navy-950"><?= $esc($step['title']) ?></h3>
                            <p class="mt-2 text-sm text-slate-600 leading-relaxed"><?= $esc($step['desc']) ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section id="proximamente" class="py-14 sm:py-20 bg-white">
            <div class="max-w-5xl mx-auto px-4 sm:px-6">
                <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
                    <div>
                        <p class="text-xs font-bold uppercase tracking-widest text-gold-600">Más soluciones Franwil</p>
                        <h2 class="mt-1.5 text-2xl sm:text-3xl font-extrabold text-navy-950">Próximamente</h2>
                    </div>
                    <p class="text-sm text-slate-600 max-w-md">
                        Estamos preparando nuevos planes pensados para el hogar y los profesionales de la obra.
                    </p>
                </div>

                <div class="mt-8 grid gap-5 md:grid-cols-2">
                    <?php foreach ($upcomingPlans as $upcoming): ?>
                        <article class="rounded-2xl border border-slate-200 bg-slate-50 p-6 flex flex-col justify-between">
                            <div>
                                <div class="flex items-center justify-between gap-3">
                                    <span class="inline-flex items-center rounded-full bg-navy-900 text-white text-[11px] font-bold uppercase tracking-wider px-3 py-1">
                                        <?= $esc($upcoming['tag']) ?>
                                    </span>
                                    <span class="inline-flex items-center rounded-full bg-gold-100 text-navy-900 text-[11px] font-bold px-3 py-1">
                                        Próximamente
                                    </span>
                                </div>

                                <h3 class="mt-4 text-xl font-extrabold text-navy-950"><?= $esc($upcoming['name']) ?></h3>
                                <p class="mt-1.5 text-sm text-slate-600"><?= $esc($upcoming['subtitle']) ?></p>

                                <ul class="mt-4 space-y-2 text-sm text-slate-700">
                                    <?php foreach ($upcoming['items'] as $item): ?>
                                        <li class="flex items-start gap-2">
                                            <span class="w-1.5 h-1.5 rounded-full bg-gold-500 mt-2 shrink-0"></span>
                                            <span><?= $esc($item) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>

                            <a href="<?= $esc($buildWhatsAppUrl($store['whatsapp'], $upcoming['wa_text'])) ?>"
                               target="_blank" rel="noopener noreferrer"
                               class="mt-6 inline-flex items-center justify-center rounded-xl border border-navy-900/20 hover:border-navy-900 bg-white text-navy-900 font-semibold text-sm px-4 py-3 transition">
                                Avísame por WhatsApp cuando salga
                            </a>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <section class="py-12 bg-slate-50 border-t border-slate-200">
            <div class="max-w-3xl mx-auto px-4 sm:px-6">
                <h2 class="text-xl sm:text-2xl font-extrabold text-navy-950 text-center">Preguntas rápidas</h2>
                <div class="mt-6 space-y-3">
                    <details class="group rounded-xl bg-white border border-slate-200 p-4">
                        <summary class="font-semibold text-navy-950 cursor-pointer flex items-center justify-between gap-3">
                            <span>¿Cuántos botellones puedo traer?</span>
                            <span class="text-gold-600 text-lg leading-none group-open:rotate-45 transition">+</span>
                        </summary>
                        <p class="mt-2.5 text-sm text-slate-600">
                            El plan cubre hasta <?= (int) $plan['max_bottles_family'] ?> botellones registrados por familia, con <?= $esc($dailyCapLabel) ?> durante los <?= (int) $plan['billing_days'] ?> días de vigencia.
                        </p>
                    </details>
                    <details class="group rounded-xl bg-white border border-slate-200 p-4">
                        <summary class="font-semibold text-navy-950 cursor-pointer flex items-center justify-between gap-3">
                            <span>¿Qué métodos de pago aceptan?</span>
                            <span class="text-gold-600 text-lg leading-none group-open:rotate-45 transition">+</span>
                        </summary>
                        <p class="mt-2.5 text-sm text-slate-600">
                            Aceptamos Pago Móvil, transferencia bancaria, efectivo en tienda y tarjeta en punto de venta.
                        </p>
                    </details>
                    <details class="group rounded-xl bg-white border border-slate-200 p-4">
                        <summary class="font-semibold text-navy-950 cursor-pointer flex items-center justify-between gap-3">
                            <span>¿Cuándo se activa mi suscripción?</span>
                            <span class="text-gold-600 text-lg leading-none group-open:rotate-45 transition">+</span>
                        </summary>
                        <p class="mt-2.5 text-sm text-slate-600">
                            Al enviar tu pago y avisarnos por WhatsApp, nuestro equipo lo verifica y activa tus <?= (int) $plan['billing_days'] ?> días a partir de la confirmación.
                        </p>
                    </details>
                </div>
            </div>
        </section>
    </main>

    <footer class="bg-navy-950 text-slate-300 py-10">
        <div class="max-w-5xl mx-auto px-4 sm:px-6 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 text-sm">
            <div>
                <p class="font-bold text-white"><?= $esc($store['name']) ?></p>
                <p class="text-slate-400 mt-0.5"><?= $esc($store['address']) ?> &bull; <?= $esc($store['hours']) ?></p>
            </div>
            <a href="<?= $esc($buildWhatsAppUrl($store['whatsapp'], 'Hola Franwil, tengo una consulta sobre el Plan Agua Hogar.')) ?>"
               target="_blank" rel="noopener noreferrer"
               class="inline-flex items-center justify-center rounded-lg bg-white/10 hover:bg-white/20 text-white font-semibold px-4 py-2.5 transition">
                Escríbenos por WhatsApp
            </a>
        </div>
    </footer>

    <div class="sm:hidden fixed bottom-0 inset-x-0 z-40 bg-white/95 backdrop-blur border-t border-slate-200 px-4 py-3 shadow-[0_-4px_16px_rgba(11,31,58,0.08)]">
        <a href="<?= $esc($activateUrl) ?>"
           class="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-gold-500 active:bg-gold-400 text-navy-950 font-extrabold text-sm px-4 py-3.5 shadow-sm">
            Activar <?= $esc($plan['name']) ?> &mdash; $<?= $esc($priceLabel) ?>/mes
        </a>
    </div>
</body>
</html>
