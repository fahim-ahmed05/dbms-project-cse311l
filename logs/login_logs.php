<?php
/**
 * Audit logs — login activity.
 *
 * Owner: Jubaer Alam.
 *
 * Read-only view over pos_analytics_logs_db.user_login_logs. Rows are written
 * by login.php, logout.php and auth_attempt() in includes/auth.php.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$logs = db_logs();

$q = input_string($_GET, 'q');
$eventType = input_string($_GET, 'event_type');
$from = input_string($_GET, 'from');
$to = input_string($_GET, 'to');

$eventTypes = ['login', 'failed_login', 'logout'];
if (!in_array($eventType, $eventTypes, true)) {
    $eventType = '';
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
    $where[] = '(username LIKE ? OR ip_address LIKE ?)';
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
}
if ($eventType !== '') {
    $where[] = 'event_type = ?';
    $params[] = $eventType;
}
if ($from !== '') {
    $where[] = 'DATE(event_at) >= ?';
    $params[] = $from;
}
if ($to !== '') {
    $where[] = 'DATE(event_at) <= ?';
    $params[] = $to;
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$summaryStmt = $logs->prepare(
    "SELECT COUNT(*) AS matching_events,
            COALESCE(SUM(CASE WHEN event_type = 'login' THEN 1 ELSE 0 END), 0) AS successful_logins,
            COALESCE(SUM(CASE WHEN event_type = 'failed_login' THEN 1 ELSE 0 END), 0) AS failed_attempts,
            COALESCE(SUM(CASE WHEN event_type = 'logout' THEN 1 ELSE 0 END), 0) AS sign_outs
       FROM user_login_logs{$whereSql}"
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

$sql = "SELECT id, user_id, username, event_type, ip_address, user_agent, event_at
          FROM user_login_logs{$whereSql}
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

$hasFilters = $q !== '' || $eventType !== '' || $from !== '' || $to !== '';

$eventLabels = [
    'login'        => ['Signed in', 'badge-success'],
    'failed_login' => ['Failed attempt', 'badge-danger'],
    'logout'       => ['Signed out', 'badge-muted'],
];

$page_title = 'Login activity';
$page_subtitle = 'Sign-in, failed attempt and sign-out history from the analytics database.';
$active_nav = 'logs.login';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('logs/stock_audit.php')) . '">Stock audit log</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<form class="filters" method="get" action="<?= e(base_url('logs/login_logs.php')) ?>">
    <div class="form-group mb-0">
        <label class="form-label" for="q">Username / IP address</label>
        <input class="form-control" type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="e.g. cashier1 or 127.0.0.1">
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="event_type">Event type</label>
        <select class="form-control" id="event_type" name="event_type">
            <option value="">Any event</option>
            <option value="login"<?= $eventType === 'login' ? ' selected' : '' ?>>Signed in</option>
            <option value="failed_login"<?= $eventType === 'failed_login' ? ' selected' : '' ?>>Failed attempt</option>
            <option value="logout"<?= $eventType === 'logout' ? ' selected' : '' ?>>Signed out</option>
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
            <a class="btn btn-ghost" href="<?= e(base_url('logs/login_logs.php')) ?>">Reset</a>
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
        <div class="stat-label">Successful sign-ins</div>
        <div class="stat-value"><?= (int)$summary['successful_logins'] ?></div>
        <div class="stat-hint">Completed logins</div>
    </div>
    <div class="stat-card accent-red">
        <div class="stat-label">Failed attempts</div>
        <div class="stat-value"><?= (int)$summary['failed_attempts'] ?></div>
        <div class="stat-hint">Wrong password or unknown user</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Sign-outs</div>
        <div class="stat-value"><?= (int)$summary['sign_outs'] ?></div>
        <div class="stat-hint">Manual and timed-out sessions</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2><?= (int)$totalRows ?> event<?= $totalRows === 1 ? '' : 's' ?></h2>
            <p>Page <?= (int)$page ?> of <?= (int)$totalPages ?><?= $hasFilters ? ' · filtered result' : '' ?></p>
        </div>
    </div>

    <?php if (!$rows): ?>
        <div class="empty-state">
            <div class="empty-icon">LOG</div>
            <h3>No login events match these filters</h3>
            <p>Sign-in, failed attempt and sign-out events are recorded automatically.</p>
            <?php if ($hasFilters): ?>
                <a class="btn btn-secondary" href="<?= e(base_url('logs/login_logs.php')) ?>">Clear filters</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-compact">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>User</th>
                        <th>Event</th>
                        <th>IP address</th>
                        <th>Browser / user agent</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row):
                    $label = $eventLabels[$row['event_type']] ?? [$row['event_type'], 'badge-muted'];
                    $agent = (string)($row['user_agent'] ?? '');
                    $agentShort = function_exists('mb_strimwidth')
                        ? mb_strimwidth($agent, 0, 80, '…')
                        : (strlen($agent) > 80 ? substr($agent, 0, 79) . '…' : $agent);
                    ?>
                    <tr>
                        <td class="nowrap"><?= e(format_dt($row['event_at'], true)) ?></td>
                        <td>
                            <span class="cell-main"><?= e($row['username']) ?></span>
                            <span class="cell-sub"><?= $row['user_id'] !== null ? 'User #' . (int)$row['user_id'] : 'Unknown account' ?></span>
                        </td>
                        <td><span class="badge <?= e($label[1]) ?>"><?= e($label[0]) ?></span></td>
                        <td class="nowrap"><?= $row['ip_address'] ? e($row['ip_address']) : '<span class="muted">—</span>' ?></td>
                        <td class="cell-sub"<?= $agent !== '' ? ' title="' . e($agent) . '"' : '' ?>>
                            <?= $agentShort !== '' ? e($agentShort) : '<span class="muted">—</span>' ?>
                        </td>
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
