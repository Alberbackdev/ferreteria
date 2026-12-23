<?php
// public/admin/planes.php
declare(strict_types=1);

define('FRANWIL_ADMIN_BOOTSTRAP', true);
require __DIR__ . '/_layout.php';

$validatePlanInput = static function (array $input): array {
    $errors = [];

    $name = trim((string) ($input['name'] ?? ''));
    if (mb_strlen($name) < 3 || mb_strlen($name) > 100) {
        $errors[] = 'El nombre del plan debe tener entre 3 y 100 caracteres.';
    }

    $price = filter_var($input['price_usd'] ?? null, FILTER_VALIDATE_FLOAT);
    if ($price === false || $price < 0 || $price > 99999.99) {
        $errors[] = 'El precio en USD no es válido.';
    }

    $billingDays = filter_var($input['billing_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
    if ($billingDays === false) {
        $errors[] = 'Los días de vigencia deben estar entre 1 y 365.';
    }

    $maxBottles = filter_var($input['max_bottles_family'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
    if ($maxBottles === false) {
        $errors[] = 'El máximo de botellones debe estar entre 1 y 50.';
    }

    $dailyCap = filter_var($input['daily_refill_cap'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
    if ($dailyCap === false) {
        $errors[] = 'El tope diario debe estar entre 1 y 50.';
    }

    $graceHours = filter_var($input['grace_hours'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 720]]);
    if ($graceHours === false) {
        $errors[] = 'Las horas de gracia deben estar entre 0 y 720.';
    }

    return [
        'errors' => $errors,
        'data'   => [
            'name'               => $name,
            'price_usd'          => round((float) $price, 2),
            'billing_days'       => (int) $billingDays,
            'max_bottles_family' => (int) $maxBottles,
            'daily_refill_cap'   => (int) $dailyCap,
            'grace_hours'        => (int) $graceHours,
            'is_active'          => isset($input['is_active']) ? 1 : 0,
        ],
    ];
};

$flash = $_SESSION['planes_flash'] ?? null;
unset($_SESSION['planes_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
        $_SESSION['planes_flash'] = ['type' => 'error', 'message' => 'Sesión del formulario expirada.'];
        header('Location: planes.php');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');
    $validated = $validatePlanInput($_POST);

    if ($validated['errors'] !== []) {
        $_SESSION['planes_flash'] = ['type' => 'error', 'message' => implode(' ', $validated['errors'])];
        header('Location: planes.php');
        exit;
    }

    try {
        if ($action === 'create') {
            $pdo->prepare(
                'INSERT INTO plans (name, price_usd, billing_days, max_bottles_family, daily_refill_cap, grace_hours, is_active)
                 VALUES (:name, :price_usd, :billing_days, :max_bottles_family, :daily_refill_cap, :grace_hours, :is_active)'
            )->execute($validated['data']);
            $_SESSION['planes_flash'] = ['type' => 'ok', 'message' => 'Plan "' . $validated['data']['name'] . '" creado.'];
        } elseif ($action === 'update') {
            $planId = filter_var($_POST['plan_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($planId === false) {
                $_SESSION['planes_flash'] = ['type' => 'error', 'message' => 'ID de plan inválido.'];
            } else {
                $pdo->prepare(
                    'UPDATE plans
                        SET name = :name, price_usd = :price_usd, billing_days = :billing_days,
                            max_bottles_family = :max_bottles_family, daily_refill_cap = :daily_refill_cap,
                            grace_hours = :grace_hours, is_active = :is_active
                      WHERE id = :id'
                )->execute($validated['data'] + ['id' => $planId]);
                $_SESSION['planes_flash'] = ['type' => 'ok', 'message' => 'Plan actualizado correctamente.'];
            }
        }
    } catch (PDOException $e) {
        $message = ($e->errorInfo[1] ?? null) === 1062
            ? 'Ya existe un plan con ese nombre.'
            : 'No se pudo guardar el plan.';
        $_SESSION['planes_flash'] = ['type' => 'error', 'message' => $message];
    }

    header('Location: planes.php');
    exit;
}

$plans = $pdo->query(
    'SELECT p.*, COUNT(s.id) AS subscriptions_count
       FROM plans p
       LEFT JOIN subscriptions s ON s.plan_id = p.id
      GROUP BY p.id
      ORDER BY p.is_active DESC, p.id ASC'
)->fetchAll();

$renderAdminHeader('Planes', 'planes');
?>
<div class="mb-6">
    <h1 class="text-2xl font-extrabold text-navy-950">Gestión de planes</h1>
    <p class="text-sm text-slate-600 mt-0.5">Edita precios y topes operativos o crea nuevos planes ferreteros.</p>
</div>

<?php if (is_array($flash)): ?>
    <div role="alert" class="mb-6 rounded-xl border px-4 py-3 text-sm font-medium <?= $flash['type'] === 'ok' ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-red-200 bg-red-50 text-red-800' ?>">
        <?= $esc((string) $flash['message']) ?>
    </div>
<?php endif; ?>

<section class="rounded-2xl bg-white border border-slate-200 shadow-sm p-5 sm:p-6 mb-6">
    <h2 class="text-base font-extrabold text-navy-950 mb-4">Crear nuevo plan</h2>
    <form method="POST" action="planes.php" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
        <input type="hidden" name="action" value="create">

        <div class="sm:col-span-2">
            <label for="new-name" class="block text-xs font-bold text-navy-900 mb-1">Nombre del plan</label>
            <input id="new-name" name="name" type="text" required maxlength="100" placeholder="Ej: Hogar Seguro"
                   class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-gold-500">
        </div>

        <div>
            <label for="new-price" class="block text-xs font-bold text-navy-900 mb-1">Precio (USD)</label>
            <input id="new-price" name="price_usd" type="number" step="0.01" min="0" required value="6.00"
                   class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-gold-500">
        </div>

        <div>
            <label for="new-days" class="block text-xs font-bold text-navy-900 mb-1">Vigencia (días)</label>
            <input id="new-days" name="billing_days" type="number" min="1" max="365" required value="30"
                   class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-gold-500">
        </div>

        <div>
            <label for="new-bottles" class="block text-xs font-bold text-navy-900 mb-1">Máx. botellones / familia</label>
            <input id="new-bottles" name="max_bottles_family" type="number" min="1" max="50" required value="3"
                   class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-gold-500">
        </div>

        <div>
            <label for="new-cap" class="block text-xs font-bold text-navy-900 mb-1">Tope diario recargas</label>
            <input id="new-cap" name="daily_refill_cap" type="number" min="1" max="50" required value="1"
                   class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-gold-500">
        </div>

        <div>
            <label for="new-grace" class="block text-xs font-bold text-navy-900 mb-1">Horas de gracia</label>
            <input id="new-grace" name="grace_hours" type="number" min="0" max="720" required value="48"
                   class="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-gold-500">
        </div>

        <div class="flex items-end justify-between gap-3">
            <label class="inline-flex items-center gap-2 text-xs font-bold text-navy-900 pb-2.5 cursor-pointer">
                <input type="checkbox" name="is_active" value="1" checked class="rounded border-slate-300 text-gold-500 focus:ring-gold-500">
                Activo
            </label>
            <button type="submit" class="rounded-xl bg-gold-500 hover:bg-gold-400 text-navy-950 font-extrabold text-sm px-4 py-2.5 transition">
                Crear plan
            </button>
        </div>
    </form>
</section>

<section class="space-y-4">
    <?php foreach ($plans as $plan): ?>
        <?php $planId = (int) $plan['id']; ?>
        <article class="rounded-2xl bg-white border border-slate-200 shadow-sm p-5">
            <form method="POST" action="planes.php" class="space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="plan_id" value="<?= $planId ?>">

                <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-slate-100">
                    <div class="flex items-center gap-2.5">
                        <span class="rounded-full px-2.5 py-0.5 text-[11px] font-extrabold <?= (int) $plan['is_active'] === 1 ? 'bg-emerald-100 text-emerald-900' : 'bg-slate-200 text-slate-600' ?>">
                            <?= (int) $plan['is_active'] === 1 ? 'Activo' : 'Inactivo' ?>
                        </span>
                        <span class="text-xs font-semibold text-slate-500">
                            ID #<?= $planId ?> &bull; <?= (int) $plan['subscriptions_count'] ?> suscripción(es)
                        </span>
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs font-bold text-navy-900 cursor-pointer">
                        <input type="checkbox" name="is_active" value="1" <?= (int) $plan['is_active'] === 1 ? 'checked' : '' ?>
                               class="rounded border-slate-300 text-gold-500 focus:ring-gold-500">
                        Visible para clientes
                    </label>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-7">
                    <div class="lg:col-span-2">
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Nombre</label>
                        <input name="name" type="text" required maxlength="100" value="<?= $esc((string) $plan['name']) ?>"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold text-navy-950 focus:outline-none focus:ring-2 focus:ring-gold-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Precio USD</label>
                        <input name="price_usd" type="number" step="0.01" min="0" required value="<?= number_format((float) $plan['price_usd'], 2, '.', '') ?>"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-gold-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Días ciclo</label>
                        <input name="billing_days" type="number" min="1" max="365" required value="<?= (int) $plan['billing_days'] ?>"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-gold-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Máx. botellones</label>
                        <input name="max_bottles_family" type="number" min="1" max="50" required value="<?= (int) $plan['max_bottles_family'] ?>"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-gold-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Tope diario</label>
                        <input name="daily_refill_cap" type="number" min="1" max="50" required value="<?= (int) $plan['daily_refill_cap'] ?>"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-gold-500">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-wide text-slate-500 mb-1">Gracia (h)</label>
                        <input name="grace_hours" type="number" min="0" max="720" required value="<?= (int) $plan['grace_hours'] ?>"
                               class="w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-gold-500">
                    </div>
                </div>

                <div class="flex justify-end">
                    <button type="submit" class="rounded-xl bg-navy-900 hover:bg-navy-800 text-white font-bold text-xs px-4 py-2.5 transition">
                        Guardar cambios
                    </button>
                </div>
            </form>
        </article>
    <?php endforeach; ?>
</section>
<?php
$renderAdminFooter();
