<?php
/**
 * Role-aware dashboard.
 *   Managers/admins: inventory & sales overview, audit snapshot.
 *   Cashiers: counter/kiosk shortcuts only (no inventory, pricing or reports).
 */

require_once __DIR__ . '/includes/bootstrap.php';
require_login();

$user = current_user();
$page_title = 'Dashboard';
$active_nav = 'dashboard';
$isManager = has_role(['manager', 'admin']);

$today = date('Y-m-d');

if ($isManager) {
    $page_subtitle = 'Welcome back, ' . $user['full_name'] . '. Here is today\'s store overview.';
    $page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/low_stock.php')) . '">Review low stock</a>'
                  . '<a class="btn btn-primary" href="' . e(base_url('reports/sales.php')) . '">Open sales report</a>';

    $store = db_store();
    $logs = db_logs();

    $totalProducts = (int)$store->query('SELECT COUNT(*) FROM products')->fetchColumn();
    $activeProducts = (int)$store->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
    $lowStockCount = (int)$store->query('SELECT COUNT(*) FROM vw_low_stock')->fetchColumn();

    $stmt = $store->prepare('SELECT COALESCE(SUM(net_sales), 0) FROM vw_daily_sales WHERE sales_date = ?');
    $stmt->execute([$today]);
    $todayNet = (float)$stmt->fetchColumn();

    $stmtLogs = $logs->prepare('SELECT COUNT(*) FROM stock_audit_logs WHERE DATE(created_at) = ?');
    $stmtLogs->execute([$today]);
    $todayMovements = (int)$stmtLogs->fetchColumn();

    $lowStock = $store->query(
        'SELECT id, sku, name, stock_qty, min_stock_alert
           FROM vw_low_stock
          ORDER BY stock_qty ASC
          LIMIT 5'
    )->fetchAll();

    $recentMovements = $logs->query(
        'SELECT id, product_name_snapshot, change_type, quantity_change, stock_before, stock_after, created_at
           FROM stock_audit_logs
          ORDER BY id DESC
          LIMIT 6'
    )->fetchAll();

    $loginEvents = $logs->prepare(
        'SELECT COUNT(*) FROM user_login_logs WHERE event_type = ? AND DATE(event_at) = ?'
    );
    $loginEvents->execute(['failed_login', $today]);
    $failedLoginsToday = (int)$loginEvents->fetchColumn();
} else {
    $page_subtitle = 'Welcome back, ' . $user['full_name'] . '. Open the counter tools when you are ready.';
    $page_actions = '<a class="btn btn-primary" href="' . e(base_url('pos.php')) . '">Open POS terminal</a>'
                  . '<a class="btn btn-secondary" href="' . e(base_url('counter/queue.php')) . '">View kiosk queue</a>';

    $store = db_store();
    $pendingCount = (int)$store->query('SELECT COUNT(*) FROM vw_kiosk_pending_orders')->fetchColumn();
    $stmt = $store->prepare(
        'SELECT COUNT(*) FROM transactions WHERE cashier_id = ? AND DATE(trans_date) = ? AND status = ?'
    );
    $stmt->execute([$user['id'], $today, 'completed']);
    $mySalesToday = (int)$stmt->fetchColumn();
}

require __DIR__ . '/includes/layout/header.php';
?>
<?php if ($isManager): ?>
    <div class="stat-grid">
        <div class="stat-card accent-green">
            <div class="stat-label">Net sales today</div>
            <div class="stat-value"><?= e(money($todayNet)) ?></div>
            <div class="stat-hint">Completed counter &amp; kiosk sales</div>
        </div>
        <div class="stat-card accent-red">
            <div class="stat-label">Low-stock items</div>
            <div class="stat-value"><?= (int)$lowStockCount ?></div>
            <div class="stat-hint">At or below reorder threshold</div>
        </div>
        <div class="stat-card">
            <div class="stat-label">Active products</div>
            <div class="stat-value"><?= (int)$activeProducts ?></div>
            <div class="stat-hint"><?= (int)($totalProducts - $activeProducts) ?> inactive in catalog</div>
        </div>
        <div class="stat-card accent-blue">
            <div class="stat-label">Stock movements today</div>
            <div class="stat-value"><?= (int)$todayMovements ?></div>
            <div class="stat-hint"><?= (int)$failedLoginsToday ?> failed sign-in attempt<?= $failedLoginsToday === 1 ? '' : 's' ?> today</div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <h2>Quick actions</h2>
                <p>Jump straight to the management tools you use most.</p>
            </div>
        </div>
        <div class="quick-links">
            <a class="quick-link" href="<?= e(base_url('inventory/products.php')) ?>">
                <span class="q-icon">PR</span>
                <span>Manage products<small>Prices, costs, categories &amp; suppliers</small></span>
            </a>
            <a class="quick-link" href="<?= e(base_url('inventory/restock.php')) ?>">
                <span class="q-icon">RS</span>
                <span>Restock / adjust<small>Receive shipments &amp; log every change</small></span>
            </a>
            <a class="quick-link" href="<?= e(base_url('reports/sales.php')) ?>">
                <span class="q-icon">RP</span>
                <span>Sales &amp; revenue<small>Daily totals, profit, top sellers, archive</small></span>
            </a>
            <a class="quick-link" href="<?= e(base_url('logs/stock_audit.php')) ?>">
                <span class="q-icon">AL</span>
                <span>Stock audit log<small>Every sale, void, restock &amp; adjustment</small></span>
            </a>
            <?php if (has_role('admin')): ?>
                <a class="quick-link" href="<?= e(base_url('admin/users.php')) ?>">
                    <span class="q-icon">US</span>
                    <span>User accounts<small>Create, deactivate or delete employee logins</small></span>
                </a>
                <a class="quick-link" href="<?= e(base_url('admin/db_status.php')) ?>">
                    <span class="q-icon">DB</span>
                    <span>Database status<small>Two-schema connection health check</small></span>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="grid grid-2 mt-16">
        <div class="card">
            <div class="card-header">
                <div>
                    <h2>Reorder alerts</h2>
                    <p>Products at or below their minimum stock level.</p>
                </div>
                <a class="card-link" href="<?= e(base_url('inventory/low_stock.php')) ?>">View all →</a>
            </div>
            <?php if (!$lowStock): ?>
                <div class="empty-state">
                    <div class="empty-icon">OK</div>
                    <h3>All stock levels are healthy</h3>
                    <p>No active product is at or below its reorder threshold.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table-compact">
                        <thead>
                            <tr><th>Product</th><th class="num">In stock</th><th class="num">Min alert</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($lowStock as $item): ?>
                            <tr>
                                <td>
                                    <span class="cell-main"><?= e($item['name']) ?></span>
                                    <span class="cell-sub"><?= e($item['sku']) ?></span>
                                </td>
                                <td class="num"><span class="badge badge-danger"><?= (int)$item['stock_qty'] ?></span></td>
                                <td class="num"><?= (int)$item['min_stock_alert'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header">
                <div>
                    <h2>Latest stock movements</h2>
                    <p>Written automatically by database triggers into the audit database.</p>
                </div>
                <a class="card-link" href="<?= e(base_url('logs/stock_audit.php')) ?>">Full log →</a>
            </div>
            <?php if (!$recentMovements): ?>
                <div class="empty-state">
                    <div class="empty-icon">LOG</div>
                    <h3>No stock movements yet</h3>
                    <p>Sales and restocks will appear here automatically.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table-compact">
                        <thead>
                            <tr><th>Product</th><th>Type</th><th class="num">Change</th><th class="num">After</th></tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recentMovements as $m): ?>
                            <tr>
                                <td>
                                    <span class="cell-main"><?= e($m['product_name_snapshot']) ?></span>
                                    <span class="cell-sub"><?= e(format_dt($m['created_at'])) ?></span>
                                </td>
                                <td><span class="badge badge-muted"><?= e(change_type_label($m['change_type'])) ?></span></td>
                                <td class="num <?= (int)$m['quantity_change'] >= 0 ? 'qty-plus' : 'qty-minus' ?>">
                                    <?= (int)$m['quantity_change'] > 0 ? '+' : '' ?><?= (int)$m['quantity_change'] ?>
                                </td>
                                <td class="num"><?= (int)$m['stock_after'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="stat-grid">
        <div class="stat-card accent-amber">
            <div class="stat-label">Kiosk orders waiting</div>
            <div class="stat-value"><?= (int)$pendingCount ?></div>
            <div class="stat-hint">Submitted carts waiting for payment</div>
        </div>
        <div class="stat-card accent-green">
            <div class="stat-label">My completed sales today</div>
            <div class="stat-value"><?= (int)$mySalesToday ?></div>
            <div class="stat-hint">Transactions confirmed under your account</div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <h2>Counter tools</h2>
                <p>Cashier accounts can sell at the POS terminal and process kiosk orders.</p>
            </div>
        </div>
        <div class="quick-links">
            <a class="quick-link" href="<?= e(base_url('pos.php')) ?>">
                <span class="q-icon">POS</span>
                <span>POS terminal<small>Scan or search items and take payment</small></span>
            </a>
            <a class="quick-link" href="<?= e(base_url('counter/queue.php')) ?>">
                <span class="q-icon">Q</span>
                <span>Kiosk order queue<small><?= (int)$pendingCount ?> order<?= $pendingCount === 1 ? '' : 's' ?> waiting now</small></span>
            </a>
        </div>
    </div>

    <div class="note-box mt-16">
        <strong>Need inventory or reports?</strong> Those areas are restricted to manager and administrator accounts.
        Ask a manager if you need a stock adjustment or a report.
    </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
