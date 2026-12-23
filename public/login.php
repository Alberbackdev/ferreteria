<?php
// public/login.php
declare(strict_types=1);

use Franwil\Services\AuthService;

$projectRoot = dirname(__DIR__);

header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$allowedNext = [
    'admin/index.php'  => 'admin',
    'admin/pagos.php'  => 'admin',
    'admin/planes.php' => 'admin',
    'caja.php'         => 'cashier',
];

$defaultHome = static fn (string $role): string => $role === 'admin' ? 'admin/index.php' : 'caja.php';

$resolveNext = static function (string $requested, string $role) use ($allowedNext, $defaultHome): string {
    if (!isset($allowedNext[$requested])) {
        return $defaultHome($role);
    }
    if ($allowedNext[$requested] === 'admin' && $role !== 'admin') {
        return $defaultHome($role);
    }
    return $requested;
};

$storeName = 'Franwil Ferretería y +';
$error = null;
$configError = false;
$csrfToken = '';
$nextParam = trim((string) ($_GET['next'] ?? $_POST['next'] ?? ''));

try {
    require $projectRoot . '/vendor/autoload.php';
    $config = require $projectRoot . '/config/app.php';
    $pdo = require $projectRoot . '/config/db.php';

    $storeName = (string) ($config['name'] ?? $storeName);
    $auth = new AuthService($pdo);
    $auth->startSecureSession();

    $existing = $auth->currentUser();
    if ($existing !== null) {
        header('Location: ' . $resolveNext($nextParam, $existing['role']));
        exit;
    }

    if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    $csrfToken = $_SESSION['csrf_token'];

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!hash_equals($csrfToken, (string) ($_POST['csrf_token'] ?? ''))) {
            $error = 'La sesión del formulario expiró. Recarga e intenta de nuevo.';
        } else {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($username === '' || $password === '') {
                $error = 'Ingresa tu usuario y contraseña.';
            } else {
                $user = $auth->login($username, $password);
                if ($user === null) {
                    $error = 'Usuario o contraseña incorrectos.';
                } else {
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                    header('Location: ' . $resolveNext($nextParam, $user['role']));
                    exit;
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log((string) $e);
    $configError = true;
    $error = 'No se pudo conectar con el servidor. Verifica .env y la base de datos.';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Iniciar sesión | <?= $esc($storeName) ?></title>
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
                        navy: { 950: '#071426', 900: '#0B1F3A', 800: '#122D52' },
                        gold: { 600: '#D97706', 500: '#F59E0B', 400: '#FBBF24' },
                    },
                },
            },
        };
    </script>
</head>
<body class="bg-slate-100 text-slate-900 font-sans antialiased min-h-screen flex flex-col">
    <header class="bg-navy-950 text-white border-b border-white/10">
        <div class="max-w-md mx-auto px-4 h-16 flex items-center justify-between">
            <a href="index.php" class="flex items-center gap-2.5">
                <span class="w-8 h-8 rounded-lg bg-gold-500 text-navy-950 flex items-center justify-center shrink-0">
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                    </svg>
                </span>
                <span class="text-sm font-extrabold tracking-tight">FRANWIL <span class="text-gold-400 font-medium">Ferretería y +</span></span>
            </a>
            <a href="index.php" class="text-xs font-semibold text-slate-300 hover:text-white transition">Inicio</a>
        </div>
    </header>

    <main class="flex-1 flex items-center justify-center px-4 py-10">
        <section class="w-full max-w-md rounded-2xl bg-white border border-slate-200 shadow-lg p-6 sm:p-8">
            <div class="mb-6">
                <span class="inline-block rounded-full bg-gold-500/15 text-gold-600 text-[11px] font-bold uppercase tracking-wider px-3 py-1">
                    Panel interno
                </span>
                <h1 class="mt-3 text-2xl font-extrabold text-navy-950">Iniciar sesión</h1>
                <p class="mt-1 text-sm text-slate-600">
                    Acceso compartido para <strong>administración</strong> y <strong>caja</strong>.
                </p>
            </div>

            <?php if ($error !== null): ?>
                <div role="alert" class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-800">
                    <?= $esc($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="login.php" class="space-y-4">
                <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                <input type="hidden" name="next" value="<?= $esc($nextParam) ?>">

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
                    Ingresar
                </button>
            </form>
        </section>
    </main>
</body>
</html>
