<?php
// public/admin/_layout.php
declare(strict_types=1);

use Franwil\Services\AuthService;

if (!defined('FRANWIL_ADMIN_BOOTSTRAP')) {
    http_response_code(403);
    exit;
}

header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$projectRoot = dirname(__DIR__, 2);
require $projectRoot . '/vendor/autoload.php';

$config = require $projectRoot . '/config/app.php';
$pdo = require $projectRoot . '/config/db.php';
$auth = new AuthService($pdo);
$auth->startSecureSession();

$adminUser = $auth->currentUser();
if ($adminUser === null || $adminUser['role'] !== 'admin') {
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $next = rawurlencode('admin/' . $script);
    header('Location: ../login.php?next=' . $next);
    exit;
}

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pendingPaymentsCount = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'pending'")->fetchColumn();

$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$renderAdminHeader = static function (string $title, string $activeNav) use ($adminUser, $csrfToken, $pendingPaymentsCount, $config, $esc): void {
    $navItems = [
        ['key' => 'index',  'href' => 'index.php',  'label' => 'Resumen'],
        ['key' => 'pagos',  'href' => 'pagos.php',  'label' => 'Pagos', 'badge' => $pendingPaymentsCount],
        ['key' => 'planes', 'href' => 'planes.php', 'label' => 'Planes'],
        ['key' => 'caja',   'href' => '../caja.php', 'label' => 'Ir a Caja'],
    ];
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $esc($title) ?> | Admin <?= $esc((string) ($config['name'] ?? 'Franwil')) ?></title>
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
                        navy: { 950: '#071426', 900: '#0B1F3A', 800: '#122D52', 700: '#1B4072' },
                        gold: { 600: '#D97706', 500: '#F59E0B', 400: '#FBBF24', 100: '#FEF3C7', 50: '#FFFBEB' },
                    },
                },
            },
        };
    </script>
</head>
<body class="bg-slate-100 text-slate-900 font-sans antialiased min-h-screen">
    <header class="bg-navy-950 text-white border-b border-white/10 sticky top-0 z-30">
        <div class="max-w-6xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
            <a href="index.php" class="flex items-center gap-2.5 shrink-0">
                <span class="w-8 h-8 rounded-lg bg-gold-500 text-navy-950 flex items-center justify-center">
                    <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
                    </svg>
                </span>
                <span class="leading-tight">
                    <span class="block text-sm font-extrabold tracking-tight">FRANWIL <span class="text-gold-400">Admin</span></span>
                    <span class="hidden sm:block text-[11px] text-slate-300"><?= $esc($adminUser['full_name']) ?></span>
                </span>
            </a>

            <nav class="hidden md:flex items-center gap-1" aria-label="Menú administrativo">
                <?php foreach ($navItems as $item): ?>
                    <?php $isActive = $activeNav === $item['key']; ?>
                    <a href="<?= $esc($item['href']) ?>"
                       class="inline-flex items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-semibold transition <?= $isActive ? 'bg-gold-500 text-navy-950' : 'text-slate-200 hover:bg-white/10 hover:text-white' ?>">
                        <?= $esc($item['label']) ?>
                        <?php if (!empty($item['badge'])): ?>
                            <span class="rounded-full px-2 py-0.5 text-[11px] font-extrabold <?= $isActive ? 'bg-navy-950 text-gold-400' : 'bg-gold-500 text-navy-950' ?>">
                                <?= (int) $item['badge'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <form method="POST" action="../logout.php" class="shrink-0">
                <input type="hidden" name="csrf_token" value="<?= $esc($csrfToken) ?>">
                <button type="submit" class="rounded-lg border border-white/20 hover:bg-white/10 text-xs font-bold text-white px-3 py-2 transition">
                    Salir
                </button>
            </form>
        </div>

        <nav class="md:hidden border-t border-white/10 px-3 py-2 flex items-center gap-1.5 overflow-x-auto" aria-label="Menú móvil">
            <?php foreach ($navItems as $item): ?>
                <?php $isActive = $activeNav === $item['key']; ?>
                <a href="<?= $esc($item['href']) ?>"
                   class="shrink-0 inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-bold transition <?= $isActive ? 'bg-gold-500 text-navy-950' : 'text-slate-200 bg-white/5' ?>">
                    <?= $esc($item['label']) ?>
                    <?php if (!empty($item['badge'])): ?>
                        <span class="rounded-full px-1.5 py-0.5 text-[10px] font-extrabold <?= $isActive ? 'bg-navy-950 text-gold-400' : 'bg-gold-500 text-navy-950' ?>">
                            <?= (int) $item['badge'] ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>
    </header>
    <main class="max-w-6xl mx-auto px-4 sm:px-6 py-6 sm:py-8">
    <?php
};

$renderAdminFooter = static function (): void {
    echo "</main>\n</body>\n</html>\n";
};
