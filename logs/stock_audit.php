<?php
/**
 * Audit logs — stock movement history.
 *
 * Owner: Jubaer Alam.
 *
 * Read-only view over pos_analytics_logs_db.stock_audit_logs. Rows are
 * written automatically by the database triggers, never by this page.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$logs = db_logs();

$q = input_string($_GET, 'q');
$changeType = input_string($_GET, 'change_type');
$source = input_string($_GET, 'source');
$from = input_string($_GET, 'from');
$to = input_string($_GET, 'to');

$changeTypes = ['sale', 'void', 'restock', 'manual_adjustment', 'wastage'];
if (!in_array($changeType, $changeTypes, true)) {
    $changeType = '';
}

// reference_type values written by trg_products_au.
$sources = ['sale', 'void', 'manual'];
if (!in_array($source, $sources, true)) {
    $source = '';
}

if (!valid_date($from)) {
    $from = '';
}
if (!valid_date($to)) {
    $to = '';
}
if ($from !== '' && $to !== '' && $from > $to) {
    [$from, $to] = [$to, $from];
}

$where = [];
$params = [];

if ($q !== '') {
    $where[] = '(product_name_snapshot LIKE ? OR notes LIKE ?)';
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
}
if ($changeType !== '') {
    $where[] = 'change_type = ?';
    $params[] = $changeType;
}
if ($source !== '') {
    $where[] = 'reference_type = ?';
    $params[] = $source;
}
if ($from !== '') {
    $where[] = 'DATE(created_at) >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $where[] = 'DATE(created_at) <= ?';
    $params[] = $to;
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$summaryStmt = $logs->prepare(
    "SELECT COUNT(*) AS matching_events,
            COALESCE(SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END), 0) AS units_added,
            COALESCE(SUM(CASE WHEN quantity_change < 0 THEN -quantity_change ELSE 0 END), 0) AS units_removed,
            COUNT(DISTINCT product_id) AS distinct_products
       FROM stock_audit_logs{$whereSql}"
);
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch();

$totalRows = (int)$summary['matching_events'];
$perPage = 20;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT id, product_id, product_name_snapshot, change_type, quantity_change,
               stock_before, stock_after, reference_type, reference_id, notes, created_at
          FROM stock_audit_logs{$whereSql}
         ORDER BY id DESC
         LIMIT ? OFFSET ?";
$stmt = $logs->prepare($sql);
$bindIndex = 1;
foreach ($params as $param) {
    $stmt->bindValue($bindIndex++, $param);
}
$stmt->bindValue($bindIndex++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($bindIndex, $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

$hasFilters = $q !== '' || $changeType !== '' || $source !== '' || $from !== '' || $to !== '';

$page_title = 'Stock audit log';
$page_subtitle = 'Every stock movement recorded automatically by the database triggers, newest first.';
$active_nav = 'logs.stock';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('logs/login_logs.php')) . '">Login activity</a>'
              . '<a class="btn btn-secondary" href="' . e(base_url('reports/sales.php')) . '">Sales report</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<form class="filters" method="get" action="<?= e(base_url('logs/stock_audit.php')) ?>">
    <div class="form-group mb-0">
        <label class="form-label" for="q">Product / notes</label>
        <input class="form-control" type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="e.g. Water">
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="change_type">Change type</label>
        <select class="form-control" id="change_type" name="change_type">
            <option value="">Any type</option>
            <?php foreach ($changeTypes as $type): ?>
                <option value="<?= e($type) ?>"<?= $changeType === $type ? ' selected' : '' ?>>
                    <?= e(change_type_label($type)) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="source">Source</label>
        <select class="form-control" id="source" name="source">
            <option value="">Any source</option>
            <option value="sale"<?= $source === 'sale' ? ' selected' : '' ?>>Sale</option>
            <option value="void"<?= $source === 'void' ? ' selected' : '' ?>>Void</option>
            <option value="manual"<?= $source === 'manual' ? ' selected' : '' ?>>Manual / restock</option>
        </select>
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="from">From date</label>
        <input class="form-control" type="date" id="from" name="from" value="<?= e($from) ?>">
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="to">To date</label>
        <input class="form-control" type="date" id="to" name="to" value="<?= e($to) ?>">
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Filter</button>
        <?php if ($hasFilters): ?>
            <a class="btn btn-ghost" href="<?= e(base_url('logs/stock_audit.php')) ?>">Reset</a>
        <?php endif; ?>
    </div>
</form>

<div class="stat-grid">
    <div class="stat-card accent-blue">
        <div class="stat-label">Matching events</div>
        <div class="stat-value"><?= (int)$summary['matching_events'] ?></div>
        <div class="stat-hint">Rows matching the active filters</div>
    </div>
    <div class="stat-card accent-green">
        <div class="stat-label">Units added</div>
        <div class="stat-value">+<?= (int)$summary['units_added'] ?></div>
        <div class="stat-hint">Restocks and returns to stock</div>
    </div>
    <div class="stat-card accent-red">
        <div class="stat-label">Units removed</div>
        <div class="stat-value">-<?= (int)$summary['units_removed'] ?></div>
        <div class="stat-hint">Sales, voids and adjustments</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Distinct products</div>
        <div class="stat-value"><?= (int)$summary['distinct_products'] ?></div>
        <div class="stat-hint">Products touched in matching rows</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2><?= (int)$totalRows ?> movement<?= $totalRows === 1 ? '' : 's' ?></h2>
            <p>Page <?= (int)$page ?> of <?= (int)$totalPages ?><?= $hasFilters ? ' · filtered result' : '' ?></p>
        </div>
    </div>

    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon">LOG</div>
            <h3>No stock movements match these filters</h3>
            <p>Sales, voids, restocks and manual adjustments will appear here automatically.</p>
            <?php if ($hasFilters): ?>
                <a class="btn btn-secondary" href="<?= e(base_url('logs/stock_audit.php')) ?>">Clear filters</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-compact">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Product</th>
                        <th>Type</th>
                        <th class="num">Change</th>
                        <th class="num">Before → After</th>
                        <th>Reference</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $type = (string)$row['change_type'];
                    $badgeClass = [
                        'sale'              => 'badge-primary',
                        'void'              => 'badge-danger',
                        'restock'           => 'badge-success',
                        'manual_adjustment' => 'badge-warning',
                        'wastage'           => 'badge-muted',
                    ][$type] ?? 'badge-muted';
                    $change = (int)$row['quantity_change'];
                    ?>
                    <tr>
                        <td class="nowrap"><?= e(format_dt($row['created_at'], true)) ?></td>
                        <td>
                            <span class="cell-main"><?= e($row['product_name_snapshot']) ?></span>
                            <span class="cell-sub">Product #<?= (int)$row['product_id'] ?></span>
                        </td>
                        <td><span class="badge <?= e($badgeClass) ?>"><?= e(change_type_label($type)) ?></span></td>
                        <td class="num <?= $change >= 0 ? 'qty-plus' : 'qty-minus' ?>">
                            <?= $change > 0 ? '+' : '' ?><?= $change ?>
                        </td>
                        <td class="num"><?= (int)$row['stock_before'] ?> → <?= (int)$row['stock_after'] ?></td>
                        <td>
                            <span class="chip">
                                <?= e($row['reference_type'] ?: 'manual') ?><?= $row['reference_id'] !== null ? ' #' . (int)$row['reference_id'] : '' ?>
                            </span>
                        </td>
                        <td><?= $row['notes'] ? e($row['notes']) : '<span class="muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <span>Showing <?= (int)($offset + 1) ?>–<?= (int)min($offset + $perPage, $totalRows) ?> of <?= (int)$totalRows ?></span>
                <div class="pagination-links">
                    <?php if ($page > 1): ?>
                        <a href="?<?= e(current_query(['page' => $page - 1])) ?>">‹ Prev</a>
                    <?php else: ?>
                        <span class="disabled">‹ Prev</span>
                    <?php endif; ?>

                    <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
                        <?php if ($i === $page): ?>
                            <span class="current"><?= $i ?></span>
                        <?php else: ?>
                            <a href="?<?= e(current_query(['page' => $i])) ?>"><?= $i ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="?<?= e(current_query(['page' => $page + 1])) ?>">Next ›</a>
                    <?php else: ?>
                        <span class="disabled">Next ›</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
