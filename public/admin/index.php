<?php
// public/admin/index.php
declare(strict_types=1);

define('FRANWIL_ADMIN_BOOTSTRAP', true);
require __DIR__ . '/_layout.php';

$now = new DateTimeImmutable('now');
$nowSql = $now->format('Y-m-d H:i:s');
$today = $now->format('Y-m-d');
$monthStart = $now->format('Y-m-01 00:00:00');

$kpiStmt = $pdo->prepare(
    "SELECT
        SUM(CASE
            WHEN s.status IN ('active','grace') AND s.current_period_end >= :now1 THEN 1
            ELSE 0
        END) AS active_count,
        SUM(CASE
            WHEN s.status IN ('active','grace')
             AND s.current_period_end < :now2
             AND DATE_ADD(s.current_period_end, INTERVAL p.grace_hours HOUR) >= :now3 THEN 1
            ELSE 0
        END) AS grace_count,
        SUM(CASE
            WHEN s.status = 'suspended'
              OR (s.status IN ('active','grace') AND DATE_ADD(s.current_period_end, INTERVAL p.grace_hours HOUR) < :now4) THEN 1
            ELSE 0
        END) AS expired_count
       FROM subscriptions s
       JOIN plans p ON p.id = s.plan_id"
);
$kpiStmt->execute(['now1' => $nowSql, 'now2' => $nowSql, 'now3' => $nowSql, 'now4' => $nowSql]);
$subStats = $kpiStmt->fetch() ?: [];

$refillsStmt = $pdo->prepare('SELECT COALESCE(SUM(bottles), 0) FROM redemptions WHERE business_date = :today');
$refillsStmt->execute(['today' => $today]);
$refillsToday = (int) $refillsStmt->fetchColumn();

$revenueStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount_usd), 0)
       FROM payments
      WHERE status = 'confirmed'
        AND COALESCE(verified_at, paid_at) >= :month_start"
);
$revenueStmt->execute(['month_start' => $monthStart]);
$monthlyRevenue = (float) $revenueStmt->fetchColumn();

$recentRefills = $pdo->query(
    'SELECT r.id, r.bottles, r.redeemed_at, r.subscription_id,
            c.full_name AS customer_name, c.phone AS customer_phone,
            p.name AS plan_name,
            a.username AS cashier_username
       FROM redemptions r
       JOIN customers c ON c.id = r.customer_id
       JOIN subscriptions s ON s.id = r.subscription_id
       JOIN plans p ON p.id = s.plan_id
       LEFT JOIN admins a ON a.id = r.redeemed_by
      ORDER BY r.redeemed_at DESC, r.id DESC
      LIMIT 20'
)->fetchAll();

$kpis = [
    [
        'label' => 'Suscripciones activas',
        'value' => (string) (int) ($subStats['active_count'] ?? 0),
        'tone'  => 'border-emerald-500 text-emerald-700',
        'sub'   => 'Al día hoy',
    ],
    [
        'label' => 'En gracia',
        'value' => (string) (int) ($subStats['grace_count'] ?? 0),
        'tone'  => 'border-gold-500 text-amber-700',
        'sub'   => 'Pendientes por renovar',
    ],
    [
        'label' => 'Vencidas',
        'value' => (string) (int) ($subStats['expired_count'] ?? 0),
        'tone'  => 'border-red-500 text-red-700',
        'sub'   => 'Fuera de gracia / suspendidas',
    ],
    [
        'label' => 'Recargas del día',
        'value' => (string) $refillsToday,
        'tone'  => 'border-sky-500 text-sky-700',
        'sub'   => $now->format('d/m/Y'),
    ],
    [
        'label' => 'Ingresos del mes',
        'value' => '$' . number_format($monthlyRevenue, 2),
        'tone'  => 'border-navy-900 text-navy-950',
        'sub'   => 'Pagos confirmados',
    ],
];

$renderAdminHeader('Resumen', 'index');
?>
<div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 mb-6">
    <div>
        <h1 class="text-2xl font-extrabold text-navy-950">Panel general</h1>
        <p class="text-sm text-slate-600 mt-0.5">Estado en tiempo real de suscripciones, recargas e ingresos.</p>
    </div>

    <?php if ($pendingPaymentsCount > 0): ?>
        <a href="pagos.php"
           class="inline-flex items-center justify-center gap-2 rounded-xl bg-gold-500 hover:bg-gold-400 text-navy-950 font-extrabold text-sm px-4 py-2.5 shadow-sm transition">
            <?= $pendingPaymentsCount ?> pago<?= $pendingPaymentsCount === 1 ? '' : 's' ?> pendiente<?= $pendingPaymentsCount === 1 ? '' : 's' ?> &rarr;
        </a>
    <?php endif; ?>
</div>

<section class="grid grid-cols-2 lg:grid-cols-5 gap-3 sm:gap-4 mb-8">
    <?php foreach ($kpis as $kpi): ?>
        <article class="rounded-2xl bg-white border border-slate-200 border-t-4 <?= $esc($kpi['tone']) ?> p-4 shadow-sm">
            <p class="text-xs font-semibold text-slate-500"><?= $esc($kpi['label']) ?></p>
            <p class="mt-2 text-2xl sm:text-3xl font-extrabold tracking-tight"><?= $esc($kpi['value']) ?></p>
            <p class="mt-1 text-[11px] text-slate-400"><?= $esc($kpi['sub']) ?></p>
        </article>
    <?php endforeach; ?>
</section>

<section class="rounded-2xl bg-white border border-slate-200 shadow-sm overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
        <div>
            <h2 class="text-base font-extrabold text-navy-950">Últimas 20 recargas</h2>
            <p class="text-xs text-slate-500">Registro inmutable del ledger de canjes.</p>
        </div>
        <a href="../caja.php" class="text-xs font-bold text-navy-900 hover:text-gold-600 transition">Abrir caja &rarr;</a>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="bg-slate-50 text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-200">
                <tr>
                    <th class="px-5 py-3">Fecha y hora</th>
                    <th class="px-5 py-3">Cliente</th>
                    <th class="px-5 py-3">Plan</th>
                    <th class="px-5 py-3 text-center">Botellones</th>
                    <th class="px-5 py-3">Cajero</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php if ($recentRefills === []): ?>
                    <tr>
                        <td colspan="5" class="px-5 py-10 text-center text-sm text-slate-500">
                            Aún no hay recargas registradas.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($recentRefills as $item): ?>
                        <tr class="hover:bg-slate-50/80">
                            <td class="px-5 py-3 whitespace-nowrap text-xs font-semibold text-slate-700">
                                <?= $esc((new DateTimeImmutable((string) $item['redeemed_at']))->format('d/m/Y h:i a')) ?>
                            </td>
                            <td class="px-5 py-3">
                                <span class="block font-bold text-navy-950"><?= $esc((string) $item['customer_name']) ?></span>
                                <span class="block text-xs text-slate-500"><?= $esc((string) ($item['customer_phone'] ?? 'Sin teléfono')) ?> &bull; #<?= (int) $item['subscription_id'] ?></span>
                            </td>
                            <td class="px-5 py-3 text-slate-700 whitespace-nowrap">
                                <?= $esc((string) $item['plan_name']) ?>
                            </td>
                            <td class="px-5 py-3 text-center">
                                <span class="inline-flex items-center justify-center rounded-full bg-emerald-100 text-emerald-900 font-extrabold text-xs px-2.5 py-0.5">
                                    <?= (int) $item['bottles'] ?>
                                </span>
                            </td>
                            <td class="px-5 py-3 text-xs font-semibold text-slate-600 whitespace-nowrap">
                                <?= $esc((string) ($item['cashier_username'] ?? '—')) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php
$renderAdminFooter();
