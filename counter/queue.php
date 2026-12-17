<?php
/**
 * Counter — kiosk order queue.
 *
 * Owner: Ariful Anam Afridi.
 *
 * Polls `vw_kiosk_pending_orders` (submitted kiosk orders only). Cashiers open
 * an order in counter/process.php to confirm payment. Every index.php /
 * header.php URL for cashiers points here.
 *
 * `?format=json` returns the same queue for the auto-refresh script.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$allowedRoles = ['cashier', 'manager', 'admin'];

/**
 * Short human label for a waiting time in seconds.
 */
function queue_wait_label(int $seconds): string
{
    if ($seconds < 60) {
        return 'just now';
    }

    $minutes = (int)floor($seconds / 60);
    if ($minutes < 60) {
        return $minutes . ' min';
    }

    $hours = (int)floor($minutes / 60);
    $remaining = $minutes % 60;

    return $hours . ' h' . ($remaining > 0 ? ' ' . $remaining . ' min' : '');
}

// ---------------------------------------------------------------------
// JSON feed for queue auto-refresh.
// ---------------------------------------------------------------------
if (input_string($_GET, 'format') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');

    if (!is_logged_in() || !has_role($allowedRoles)) {
        http_response_code(is_logged_in() ? 403 : 401);
        echo json_encode(['ok' => false, 'error' => 'Sign in to view the kiosk queue.']);
        exit;
    }

    try {
        $rows = db_store()->query(
            'SELECT id, order_no, customer_name, kiosk_code, submitted_at, total_amount, item_count, total_units
               FROM vw_kiosk_pending_orders
              ORDER BY submitted_at ASC, id ASC'
        )->fetchAll();

        $now = time();
        $orders = [];
        $units = 0;
        $oldest = 0;

        foreach ($rows as $index => $row) {
            $submittedTs = $row['submitted_at'] !== null ? strtotime((string)$row['submitted_at']) : $now;
            $submittedTs = $submittedTs !== false ? $submittedTs : $now;
            $waitSeconds = max(0, $now - $submittedTs);

            if ($index === 0) {
                $oldest = $waitSeconds;
            }
            $units += (int)$row['total_units'];

            $orders[] = [
                'id'            => (int)$row['id'],
                'order_no'      => (string)$row['order_no'],
                'customer_name' => (string)($row['customer_name'] ?? ''),
                'kiosk_code'    => (string)$row['kiosk_code'],
                'submitted_at'  => (string)$row['submitted_at'],
                'submitted_time' => date('H:i', $submittedTs),
                'wait_seconds'  => $waitSeconds,
                'wait_label'    => queue_wait_label($waitSeconds),
                'item_count'    => (int)$row['item_count'],
                'total_units'   => (int)$row['total_units'],
                'total_amount'  => (float)$row['total_amount'],
            ];
        }

        echo json_encode([
            'ok'          => true,
            'orders'      => $orders,
            'stats'       => [
                'count'          => count($orders),
                'units'          => $units,
                'oldest_seconds' => $oldest,
                'oldest_label'   => count($orders) > 0 ? queue_wait_label($oldest) : '—',
            ],
            'server_time' => date('H:i:s'),
        ]);
    } catch (Throwable $e) {
        error_log('Kiosk queue feed failure: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'The queue is temporarily unavailable.']);
    }
    exit;
}

// ---------------------------------------------------------------------
// HTML page.
// ---------------------------------------------------------------------
$user = require_role($allowedRoles);
$store = db_store();

$pending = $store->query(
    'SELECT id, order_no, customer_name, kiosk_code, submitted_at, total_amount, item_count, total_units
       FROM vw_kiosk_pending_orders
      ORDER BY submitted_at ASC, id ASC'
)->fetchAll();

$now = time();
$pendingUnits = 0;
$oldestSeconds = 0;
foreach ($pending as $index => $row) {
    $pendingUnits += (int)$row['total_units'];
    if ($index === 0) {
        $ts = $row['submitted_at'] !== null ? strtotime((string)$row['submitted_at']) : $now;
        $oldestSeconds = $ts !== false ? max(0, $now - $ts) : 0;
    }
}

$confirmedToday = $store->query(
    "SELECT ko.id, ko.order_no, ko.customer_name, ko.confirmed_at, ko.total_amount,
            t.trans_no, u.full_name AS cashier_name
       FROM kiosk_orders ko
       LEFT JOIN transactions t ON t.kiosk_order_id = ko.id
       LEFT JOIN users u ON u.id = ko.confirmed_by
      WHERE ko.status = 'confirmed' AND DATE(ko.confirmed_at) = CURDATE()
      ORDER BY ko.confirmed_at DESC
      LIMIT 8"
)->fetchAll();

$page_title = 'Kiosk order queue';
$page_subtitle = 'Submitted customer carts waiting at the counter. Stock is not touched until you confirm payment.';
$active_nav = 'counter.queue';
$page_actions = '<a class="btn btn-primary" href="' . e(base_url('pos.php')) . '">Open POS terminal</a>';

require __DIR__ . '/../includes/layout/header.php';
?>
<link rel="stylesheet" href="<?= e(asset('assets/css/counter.css')) ?>">

<div class="stat-grid">
    <div class="stat-card accent-amber">
        <div class="stat-label">Orders waiting</div>
        <div class="stat-value" id="queueStatCount"><?= count($pending) ?></div>
        <div class="stat-hint">Submitted kiosk carts</div>
    </div>
    <div class="stat-card accent-blue">
        <div class="stat-label">Units waiting</div>
        <div class="stat-value" id="queueStatUnits"><?= (int)$pendingUnits ?></div>
        <div class="stat-hint">Across all pending carts</div>
    </div>
    <div class="stat-card accent-red">
        <div class="stat-label">Oldest waiting</div>
        <div class="stat-value" id="queueStatOldest"><?= e(count($pending) > 0 ? queue_wait_label($oldestSeconds) : '—') ?></div>
        <div class="stat-hint">Time since the oldest submission</div>
    </div>
    <div class="stat-card accent-green">
        <div class="stat-label">Confirmed today</div>
        <div class="stat-value"><?= count($confirmedToday) ?></div>
        <div class="stat-hint">Shown in the recent list below</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2>Waiting for payment</h2>
            <p>New orders appear here automatically. Open one to review live stock and confirm.</p>
        </div>
        <div class="page-actions">
            <span class="queue-live"><span class="queue-live-dot"></span><span id="queueUpdated">Auto-refresh every 8s</span></span>
            <button class="btn btn-secondary btn-sm" type="button" id="queueRefreshBtn">Refresh now</button>
        </div>
    </div>

    <div class="table-wrap">
        <table class="table table-compact" id="queueTable">
            <thead>
                <tr>
                    <th>Order</th>
                    <th>Customer</th>
                    <th>Kiosk</th>
                    <th>Submitted</th>
                    <th>Waiting</th>
                    <th class="num">Lines</th>
                    <th class="num">Units</th>
                    <th class="num">Total</th>
                    <th class="text-right">Action</th>
                </tr>
            </thead>
            <tbody id="queueBody">
            <?php if (!$pending): ?>
                <tr id="queueEmptyRow">
                    <td colspan="9" class="queue-empty">
                        No kiosk orders are waiting right now. New submissions will appear here automatically.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($pending as $row):
                    $ts = $row['submitted_at'] !== null ? strtotime((string)$row['submitted_at']) : $now;
                    $wait = $ts !== false ? max(0, $now - $ts) : 0;
                    $waitLabel = queue_wait_label($wait);
                    $isLate = $wait >= 300;
                    $customerLabel = trim((string)($row['customer_name'] ?? '')) !== ''
                        ? (string)$row['customer_name']
                        : 'Walk-in customer';
                    ?>
                    <tr>
                        <td><span class="queue-order-no"><?= e($row['order_no']) ?></span></td>
                        <td><span class="cell-main"><?= e($customerLabel) ?></span></td>
                        <td><span class="chip"><?= e($row['kiosk_code']) ?></span></td>
                        <td class="nowrap"><?= e(format_dt($row['submitted_at'])) ?></td>
                        <td><span class="badge <?= $isLate ? 'badge-danger' : 'badge-warning' ?>"><?= e($waitLabel) ?></span></td>
                        <td class="num"><?= (int)$row['item_count'] ?></td>
                        <td class="num"><?= (int)$row['total_units'] ?></td>
                        <td class="num"><strong><?= e(money($row['total_amount'])) ?></strong></td>
                        <td class="text-right">
                            <a class="btn btn-primary btn-sm" href="<?= e(base_url('counter/process.php?order=' . (int)$row['id'])) ?>">Process</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2>Confirmed at the counter today</h2>
            <p>Latest kiosk orders converted into real sales by <code>sp_confirm_kiosk_order</code>.</p>
        </div>
    </div>

    <?php if (!$confirmedToday): ?>
        <div class="empty-state">
            <div class="empty-icon">K</div>
            <h3>No kiosk orders confirmed today yet</h3>
            <p>Process a submitted order above and it will be listed here with its receipt number.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-compact">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Customer</th>
                        <th>Receipt</th>
                        <th>Confirmed by</th>
                        <th>Confirmed at</th>
                        <th class="num">Total</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($confirmedToday as $row):
                    $customerLabel = trim((string)($row['customer_name'] ?? '')) !== ''
                        ? (string)$row['customer_name']
                        : 'Walk-in customer';
                    ?>
                    <tr>
                        <td><span class="queue-order-no"><?= e($row['order_no']) ?></span></td>
                        <td><span class="cell-main"><?= e($customerLabel) ?></span></td>
                        <td><span class="chip"><?= e($row['trans_no'] ?? '—') ?></span></td>
                        <td><?= e($row['cashier_name'] ?? '—') ?></td>
                        <td class="nowrap"><?= e(format_dt($row['confirmed_at'])) ?></td>
                        <td class="num"><strong><?= e(money($row['total_amount'])) ?></strong></td>
                        <td class="text-right">
                            <a class="btn btn-secondary btn-sm" href="<?= e(base_url('counter/process.php?order=' . (int)$row['id'])) ?>">View receipt</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<script src="<?= e(asset('assets/js/queue.js')) ?>"
        data-endpoint="<?= e(base_url('counter/queue.php?format=json')) ?>"
        data-process-url="<?= e(base_url('counter/process.php')) ?>"></script>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
