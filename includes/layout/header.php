<?php
/**
 * Shared layout header (sidebar + topbar).
 *
 * Expected variables (all optional):
 *   $page_title     string  Browser/page heading
 *   $page_subtitle  string  Small text under the heading
 *   $page_actions   string  Trusted HTML for buttons on the right of the heading
 *   $active_nav     string  Nav key to highlight, e.g. 'inventory.products'
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__, 2));
}

$user = current_user();
$page_title = $page_title ?? 'Dashboard';
$page_subtitle = $page_subtitle ?? '';
$page_actions = $page_actions ?? '';
$active_nav = $active_nav ?? '';

$roleLabels = ['admin' => 'Administrator', 'manager' => 'Manager', 'cashier' => 'Cashier'];
$roleLabel = $user ? ($roleLabels[$user['role']] ?? ucfirst($user['role'])) : '';

$initials = '';
if ($user) {
    $parts = preg_split('/\s+/', trim($user['full_name']));
    foreach (array_slice($parts ?: [], 0, 2) as $part) {
        $initials .= strtoupper(function_exists('mb_substr') ? mb_substr($part, 0, 1) : substr($part, 0, 1));
    }
}

$icons = [
    'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
    'box'       => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5"/><path d="M12 13v8"/>',
    'alert'     => '<path d="M10.3 3.6L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.6a2 2 0 0 0-3.4 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
    'restock'   => '<path d="M12 3v12"/><path d="M7 10l5 5 5-5"/><path d="M4 21h16"/>',
    'truck'     => '<rect x="1" y="5" width="15" height="12" rx="1"/><path d="M16 9h4l3 4v4h-7z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
    'chart'     => '<line x1="4" y1="20" x2="20" y2="20"/><rect x="6" y="11" width="3" height="9"/><rect x="11" y="6" width="3" height="14"/><rect x="16" y="14" width="3" height="6"/>',
    'list'      => '<line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><circle cx="4" cy="6" r="1"/><circle cx="4" cy="12" r="1"/><circle cx="4" cy="18" r="1"/>',
    'shield'    => '<path d="M12 2l8 3v6c0 5-3.4 9.2-8 11-4.6-1.8-8-6-8-11V5z"/><path d="M9 12l2 2 4-4"/>',
    'cart'      => '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2 3h3l2.6 12.4a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 7H6"/>',
    'clock'     => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 16 14"/>',
    'users'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'database'  => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/>',
];

$navSections = [];
if ($user && has_role(['manager', 'admin'])) {
    $navSections = [
        'Overview' => [
            ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'index.php', 'icon' => 'dashboard'],
        ],
        'Inventory' => [
            ['key' => 'inventory.products', 'label' => 'Products', 'href' => 'inventory/products.php', 'icon' => 'box'],
            ['key' => 'inventory.low_stock', 'label' => 'Low-stock alerts', 'href' => 'inventory/low_stock.php', 'icon' => 'alert'],
            ['key' => 'inventory.restock', 'label' => 'Restock & adjust', 'href' => 'inventory/restock.php', 'icon' => 'restock'],
            ['key' => 'inventory.suppliers', 'label' => 'Suppliers', 'href' => 'inventory/suppliers.php', 'icon' => 'truck'],
        ],
        'Analytics' => [
            ['key' => 'reports.sales', 'label' => 'Sales & revenue', 'href' => 'reports/sales.php', 'icon' => 'chart'],
            ['key' => 'logs.stock', 'label' => 'Stock audit log', 'href' => 'logs/stock_audit.php', 'icon' => 'list'],
            ['key' => 'logs.login', 'label' => 'Login activity', 'href' => 'logs/login_logs.php', 'icon' => 'shield'],
        ],
    ];

    if (has_role('admin')) {
        $navSections['Administration'] = [
            ['key' => 'admin.users', 'label' => 'User accounts', 'href' => 'admin/users.php', 'icon' => 'users'],
            ['key' => 'admin.db_status', 'label' => 'Database status', 'href' => 'admin/db_status.php', 'icon' => 'database'],
        ];
    }
} elseif ($user && has_role(['cashier'])) {
    $navSections = [
        'Counter' => [
            ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'index.php', 'icon' => 'dashboard'],
            ['key' => 'pos', 'label' => 'POS terminal', 'href' => 'pos.php', 'icon' => 'cart'],
            ['key' => 'counter.queue', 'label' => 'Kiosk queue', 'href' => 'counter/queue.php', 'icon' => 'clock'],
        ],
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($page_title) ?> · Inventory &amp; POS</title>
    <script src="<?= e(asset('assets/js/theme.js')) ?>"></script>
    <link rel="stylesheet" href="<?= e(asset('assets/css/fonts.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('assets/css/style.css')) ?>">
</head>
<body class="<?= $user ? 'app-body' : 'auth-body' ?>">
<?php if ($user): ?>
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Main navigation">
        <a class="brand" href="<?= e(base_url('index.php')) ?>">
            <span class="brand-mark">POS</span>
            <span class="brand-text">
                <strong>Retail Control</strong>
                <small>Inventory &amp; Point of Sale</small>
            </span>
        </a>

        <nav class="nav">
            <?php foreach ($navSections as $navSectionLabel => $navSectionItems): ?>
                <div class="nav-section">
                    <div class="nav-section-title"><?= e($navSectionLabel) ?></div>
                    <?php foreach ($navSectionItems as $navItem): ?>
                        <a class="nav-link<?= $active_nav === $navItem['key'] ? ' active' : '' ?>"
                           href="<?= e(base_url($navItem['href'])) ?>"
                           <?= $active_nav === $navItem['key'] ? 'aria-current="page"' : '' ?>>
                            <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $icons[$navItem['icon']] ?? '' ?></svg>
                            <span><?= e($navItem['label']) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
            <div class="sidebar-note">CSE311.6L · Group 06</div>
        </div>
    </aside>
    <div class="sidebar-backdrop" id="sidebarBackdrop"></div>

    <div class="app-main">
        <header class="topbar">
            <button class="icon-btn nav-toggle" id="navToggle" type="button" aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false">
                <span></span><span></span><span></span>
            </button>
            <div class="topbar-heading">
                <span class="topbar-eyebrow"><?= e($roleLabel) ?> workspace</span>
                <span class="topbar-page"><?= e($page_title) ?></span>
            </div>
            <div class="topbar-user">
                <div class="user-chip">
                    <span class="avatar" aria-hidden="true"><?= e($initials ?: '?') ?></span>
                    <span class="user-meta">
                        <strong><?= e($user['full_name']) ?></strong>
                        <small><?= e($roleLabel) ?> · @<?= e($user['username']) ?></small>
                    </span>
                </div>
                <button class="icon-btn theme-toggle" type="button" data-theme-toggle aria-label="Switch color theme" title="Switch color theme">
                    <span data-theme-icon aria-hidden="true">◐</span>
                </button>
                <form method="post" action="<?= e(base_url('logout.php')) ?>" class="logout-form">
                    <?= csrf_field() ?>
                    <button class="btn btn-ghost btn-sm" type="submit">Sign out</button>
                </form>
            </div>
        </header>

        <main class="content">
            <div class="page-head">
                <div>
                    <h1><?= e($page_title) ?></h1>
                    <?php if ($page_subtitle !== ''): ?>
                        <p class="page-subtitle"><?= e($page_subtitle) ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($page_actions !== ''): ?>
                    <div class="page-actions"><?= $page_actions ?></div>
                <?php endif; ?>
            </div>

            <?php foreach (get_flashes() as $flash): ?>
                <?php $fType = in_array($flash['type'], ['success', 'error', 'warning', 'info'], true) ? $flash['type'] : 'info'; ?>
                <div class="alert alert-<?= e($fType) ?>" role="alert">
                    <span><?= e($flash['message']) ?></span>
                    <button type="button" class="alert-close" data-dismiss aria-label="Dismiss">&times;</button>
                </div>
            <?php endforeach; ?>
<?php else: ?>
<main class="auth-main">
    <button class="icon-btn theme-toggle auth-theme-toggle" type="button" data-theme-toggle aria-label="Switch color theme" title="Switch color theme">
        <span data-theme-icon aria-hidden="true">◐</span>
    </button>
    <?php foreach (get_flashes() as $flash): ?>
        <?php $fType = in_array($flash['type'], ['success', 'error', 'warning', 'info'], true) ? $flash['type'] : 'info'; ?>
        <div class="alert alert-<?= e($fType) ?> auth-alert" role="alert">
            <span><?= e($flash['message']) ?></span>
            <button type="button" class="alert-close" data-dismiss aria-label="Dismiss">&times;</button>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
