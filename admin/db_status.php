<?php
/**
 * Administrator-only status page: proves the two-database layer works.
 *
 * Shows, without ever printing the password:
 *   - both schemas reachable, their server version and round-trip latency
 *   - whether both connections land on the SAME server instance (required for
 *     the cross-database atomicity guaranteed by the triggers / procedures)
 *   - every table uses InnoDB
 *   - the imported views, triggers and routines match the expected counts
 *
 * Owner: Fahim Ahmed (two-DB connection layer).
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['admin']);

$page_title = 'Database status';
$page_subtitle = 'Two-database connection layer health check.';
$active_nav = 'admin.db_status';

$report = db_diagnostics();

$ok = static function (bool $condition): string {
    return $condition
        ? '<span class="badge badge-success">Yes</span>'
        : '<span class="badge badge-danger">No</span>';
};

require __DIR__ . '/../includes/layout/header.php';
?>
<?php if ($report['error'] !== null): ?>
    <div class="alert alert-error" role="alert"><span><?= e($report['error']) ?></span></div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card accent-green">
        <div class="stat-label">Server</div>
        <div class="stat-value" style="font-size:1.15rem"><?= e((string)$report['server_version']) ?></div>
        <div class="stat-hint"><?= e($report['host']) ?> · user <?= e($report['user']) ?></div>
    </div>
    <div class="stat-card accent-blue">
        <div class="stat-label">Same server instance</div>
        <div class="stat-value" style="font-size:1.15rem"><?= $ok($report['same_server'] === true) ?></div>
        <div class="stat-hint">Required for cross-database atomicity (server_id <?= e((string)$report['server_id']) ?>)</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Schemas reachable</div>
        <div class="stat-value"><?= count($report['databases']) ?></div>
        <div class="stat-hint">pos_store_db · pos_analytics_logs_db</div>
    </div>
    <div class="stat-card accent-amber">
        <div class="stat-label">All tables InnoDB</div>
        <div class="stat-value" style="font-size:1.15rem">
            <?= $ok($report['databases'] !== [] && !array_filter(array_column($report['databases'], 'all_innodb'), static fn ($v) => $v !== true)) ?>
        </div>
        <div class="stat-hint">Foreign keys &amp; rollback are only guaranteed on InnoDB</div>
    </div>
</div>

<div class="card mt-16">
    <div class="card-header">
        <div>
            <h2>Schema inventory</h2>
            <p>Expected counts come from <code>sql/*.sql</code>; import order is in <code>sql/README.md</code>.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Database</th><th>Version</th><th class="num">Tables</th><th class="num">Views</th>
                    <th class="num">Triggers</th><th class="num">Routines</th><th class="num">Latency</th><th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($report['databases'] as $role => $db): ?>
                <tr>
                    <td>
                        <span class="cell-main"><?= e($db['name']) ?></span>
                        <span class="cell-sub"><?= e($role === 'store' ? 'db_store()' : 'db_logs()') ?></span>
                    </td>
                    <td><?= e($db['version']) ?></td>
                    <td class="num"><?= (int)$db['objects']['tables'] ?> <span class="cell-sub">/ <?= (int)$db['expected']['tables'] ?></span></td>
                    <td class="num"><?= (int)$db['objects']['views'] ?> <span class="cell-sub">/ <?= (int)$db['expected']['views'] ?></span></td>
                    <td class="num"><?= (int)$db['objects']['triggers'] ?> <span class="cell-sub">/ <?= (int)$db['expected']['triggers'] ?></span></td>
                    <td class="num"><?= (int)$db['objects']['routines'] ?> <span class="cell-sub">/ <?= (int)$db['expected']['routines'] ?></span></td>
                    <td class="num"><?= e((string)$db['latency_ms']) ?> ms</td>
                    <td>
                        <?php if ($db['missing'] === []): ?>
                            <span class="badge badge-success">Complete</span>
                        <?php else: ?>
                            <span class="badge badge-danger">Missing <?= e(implode(', ', array_map(
                                static fn ($k, $v) => $v . ' ' . $k,
                                array_keys($db['missing']),
                                array_values($db['missing'])
                            ))) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="note-box mt-16">
    <strong>How the layer works.</strong> Two PDO handles (<code>db_store()</code>, <code>db_logs()</code>) point at the
    same MariaDB instance, so a trigger inside <code>pos_store_db</code> can write to
    <code>pos_analytics_logs_db.stock_audit_logs</code> in the same transaction. <code>db_transaction()</code> refuses to
    nest, which is why the kiosk confirmation and the daily archive are delegated to the stored procedures that own
    their own <code>START TRANSACTION</code> / <code>COMMIT</code>.
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
