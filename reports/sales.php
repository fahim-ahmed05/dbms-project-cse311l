<?php
/**
 * Reports — sales analytics, revenue trends, profit and end-of-day archive.
 * Managers/admins only.
 *
 * Reads:
 *   pos_store_db.vw_daily_sales, pos_store_db.vw_top_selling_products
 *   plus aggregate queries over transactions / transaction_items / products
 *   pos_analytics_logs_db.daily_sales_archival
 * Writes:
 *   CALL sp_archive_daily_sales(?) — procedure manages its own transaction,
 *   so the CALL is never wrapped in a PHP beginTransaction().
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$store = db_store();
$logs = db_logs();
$today = date('Y-m-d');

// ---------------------------------------------------------------------
// POST: archive / refresh a day's summary via the stored procedure.
// ---------------------------------------------------------------------
if (is_post() && input_string($_POST, 'action') === 'archive') {
    require_csrf();

    $archiveDate = input_string($_POST, 'archive_date');
    if (!valid_date($archiveDate)) {
        flash('error', 'Choose a valid date to archive.');
    } elseif ($archiveDate > $today) {
        flash('error', 'Cannot archive a future date.');
    } else {
        try {
            // Native CALL; the procedure lives in the analytics database and
            // runs its own START TRANSACTION / COMMIT.
            $stmt = $store->prepare('CALL pos_analytics_logs_db.sp_archive_daily_sales(?)');
            $stmt->execute([$archiveDate]);
            $stmt->closeCursor();
            flash('success', 'Daily sales summary for ' . $archiveDate . ' archived (or refreshed) in daily_sales_archival.');
        } catch (Throwable $e) {
            flash('error', 'Archiving failed: ' . $e->getMessage());
        }
    }

    $qs = current_query();
    redirect('reports/sales.php' . ($qs !== '' ? '?' . $qs : ''));
}

// ---------------------------------------------------------------------
// Date range (defaults to the current calendar month).
// ---------------------------------------------------------------------
$from = input_string($_GET, 'from');
$to = input_string($_GET, 'to');
if (!valid_date($from)) {
    $from = date('Y-m-01');
}
if (!valid_date($to)) {
    $to = $today;
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

// ---------------------------------------------------------------------
// 1) Daily sales from the database VIEW.
// ---------------------------------------------------------------------
$stmt = $store->prepare(
    'SELECT sales_date, total_transactions, gross_sales, total_discount, net_sales
       FROM vw_daily_sales
      WHERE sales_date BETWEEN ? AND ?
      ORDER BY sales_date DESC'
);
$stmt->execute([$from, $to]);
$dailyRows = $stmt->fetchAll();

$totals = [
    'transactions' => 0,
    'gross'        => 0.0,
    'discount'     => 0.0,
    'net'          => 0.0,
];
foreach ($dailyRows as $row) {
    $totals['transactions'] += (int)$row['total_transactions'];
    $totals['gross']        += (float)$row['gross_sales'];
    $totals['discount']     += (float)$row['total_discount'];
    $totals['net']          += (float)$row['net_sales'];
}

// ---------------------------------------------------------------------
// 2) Items sold & profit (aggregate over line items + current cost price).
// ---------------------------------------------------------------------
$stmt = $store->prepare(
    "SELECT COALESCE(SUM(ti.quantity), 0) AS items_sold,
            COALESCE(SUM((ti.unit_price - p.cost_price) * ti.quantity), 0) AS profit
       FROM transaction_items ti
       JOIN transactions t ON t.id = ti.transaction_id
       JOIN products p     ON p.id = ti.product_id
      WHERE t.status = 'completed'
        AND DATE(t.trans_date) BETWEEN ? AND ?"
);
$stmt->execute([$from, $to]);
$itemTotals = $stmt->fetch();
$itemsSold = (int)$itemTotals['items_sold'];
$totalProfit = (float)$itemTotals['profit'];
$margin = $totals['net'] > 0 ? ($totalProfit / $totals['net']) * 100 : 0.0;

// ---------------------------------------------------------------------
// 3) Per-day units & profit, merged with the view rows for the table.
// ---------------------------------------------------------------------
$stmt = $store->prepare(
    "SELECT DATE(t.trans_date) AS sales_date,
            SUM(ti.quantity) AS units_sold,
            SUM((ti.unit_price - p.cost_price) * ti.quantity) AS profit
       FROM transaction_items ti
       JOIN transactions t ON t.id = ti.transaction_id
       JOIN products p     ON p.id = ti.product_id
      WHERE t.status = 'completed'
        AND DATE(t.trans_date) BETWEEN ? AND ?
      GROUP BY DATE(t.trans_date)"
);
$stmt->execute([$from, $to]);
$dayStats = [];
foreach ($stmt->fetchAll() as $row) {
    $dayStats[$row['sales_date']] = [
        'units'  => (int)$row['units_sold'],
        'profit' => (float)$row['profit'],
    ];
}

// Chronological copy for the trend chart.
$dailyAsc = array_reverse($dailyRows);
$maxNet = 0.0;
foreach ($dailyAsc as $row) {
    $maxNet = max($maxNet, (float)$row['net_sales']);
}

// ---------------------------------------------------------------------
// 4) Top 5 best sellers from the database VIEW (all-time).
// ---------------------------------------------------------------------
$topSellers = $store->query(
    'SELECT id, sku, name, units_sold, revenue
       FROM vw_top_selling_products'
)->fetchAll();

// ---------------------------------------------------------------------
// 5) Archived summaries from the analytics database.
// ---------------------------------------------------------------------
$archived = $logs->query(
    'SELECT id, sales_date, total_transactions, total_items_sold,
            gross_sales, total_discount, net_sales, total_profit, archived_at
       FROM daily_sales_archival
      ORDER BY sales_date DESC
      LIMIT 14'
)->fetchAll();

$rangeLabel = date('d M Y', strtotime($from)) . ' – ' . date('d M Y', strtotime($to));

$page_title = 'Sales & revenue';
$page_subtitle = 'Daily sales totals, profit margins, best sellers and end-of-day archival.';
$active_nav = 'reports.sales';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('logs/stock_audit.php')) . '">Stock audit log</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<form class="filters" method="get" action="<?= e(base_url('reports/sales.php')) ?>">
    <div class="form-group mb-0">
        <label class="form-label" for="from">From date</label>
        <input class="form-control" type="date" id="from" name="from" value="<?= e($from) ?>" max="<?= e($today) ?>">
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="to">To date</label>
        <input class="form-control" type="date" id="to" name="to" value="<?= e($to) ?>" max="<?= e($today) ?>">
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Update report</button>
    </div>
    <div class="filter-actions" style="grid-column: 1 / -1; flex-wrap: wrap">
        <span class="form-hint">Quick range:</span>
        <a class="btn btn-ghost btn-sm" href="?from=<?= e($today) ?>&amp;to=<?= e($today) ?>">Today</a>
        <a class="btn btn-ghost btn-sm" href="?from=<?= e(date('Y-m-d', strtotime('-6 days'))) ?>&amp;to=<?= e($today) ?>">Last 7 days</a>
        <a class="btn btn-ghost btn-sm" href="?from=<?= e(date('Y-m-01')) ?>&amp;to=<?= e($today) ?>">This month</a>
        <a class="btn btn-ghost btn-sm" href="?from=<?= e(date('Y-m-d', strtotime('-29 days'))) ?>&amp;to=<?= e($today) ?>">Last 30 days</a>
    </div>
</form>

<div class="note-box mb-16">
    <strong>Reporting period:</strong> <?= e($rangeLabel) ?>
    <span class="muted">· Daily totals come from <code>vw_daily_sales</code>; profit uses each product's current cost price.</span>
</div>

<div class="stat-grid">
    <div class="stat-card accent-green">
        <div class="stat-label">Net sales</div>
        <div class="stat-value"><?= e(money($totals['net'])) ?></div>
        <div class="stat-hint">After discounts</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Gross sales</div>
        <div class="stat-value"><?= e(money($totals['gross'])) ?></div>
        <div class="stat-hint">Discounts: <?= e(money($totals['discount'])) ?></div>
    </div>
    <div class="stat-card accent-blue">
        <div class="stat-label">Completed transactions</div>
        <div class="stat-value"><?= (int)$totals['transactions'] ?></div>
        <div class="stat-hint"><?= (int)$itemsSold ?> item<?= $itemsSold === 1 ? '' : 's' ?> sold</div>
    </div>
    <div class="stat-card accent-amber">
        <div class="stat-label">Gross profit</div>
        <div class="stat-value"><?= e(money($totalProfit)) ?></div>
        <div class="stat-hint">Margin: <?= number_format($margin, 1) ?>% of net sales</div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2>Revenue trend</h2>
            <p>Net sales per day in the selected period.</p>
        </div>
        <span class="badge badge-primary"><?= count($dailyAsc) ?> day<?= count($dailyAsc) === 1 ? '' : 's' ?> with sales</span>
    </div>
    <?php if (!$dailyAsc): ?>
        <div class="empty-state">
            <div class="empty-icon">CH</div>
            <h3>No completed sales in this period</h3>
            <p>Choose a wider date range or complete a sale at the POS terminal.</p>
        </div>
    <?php else: ?>
        <div class="chart-bars" role="img" aria-label="Net sales per day from <?= e($from) ?> to <?= e($to) ?>">
            <?php foreach ($dailyAsc as $row):
                $net = (float)$row['net_sales'];
                $pct = $maxNet > 0 ? max(3, ($net / $maxNet) * 100) : 3;
                $showValue = count($dailyAsc) <= 14;
                ?>
                <div class="chart-col" title="<?= e($row['sales_date']) ?>: <?= e(money($net)) ?>">
                    <?php if ($showValue): ?>
                        <span class="chart-value"><?= e(number_format($net, 0)) ?></span>
                    <?php endif; ?>
                    <div class="chart-bar-wrap">
                        <div class="chart-bar" style="height: <?= e(number_format($pct, 1, '.', '')) ?>%"></div>
                    </div>
                    <span class="chart-label"><?= e(date('m/d', strtotime($row['sales_date']))) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2>Daily sales breakdown</h2>
            <p>Totals per day from <code>vw_daily_sales</code> merged with line-item profit.</p>
        </div>
    </div>
    <?php if (!$dailyRows): ?>
        <div class="empty-state">
            <div class="empty-icon">RP</div>
            <h3>Nothing to break down yet</h3>
            <p>Completed transactions in the selected period will appear here.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th class="num">Transactions</th>
                        <th class="num">Items sold</th>
                        <th class="num">Gross sales</th>
                        <th class="num">Discounts</th>
                        <th class="num">Net sales</th>
                        <th class="num">Profit</th>
                        <th class="num">Margin</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($dailyRows as $row):
                    $stats = $dayStats[$row['sales_date']] ?? ['units' => 0, 'profit' => 0.0];
                    $dayNet = (float)$row['net_sales'];
                    $dayMargin = $dayNet > 0 ? ($stats['profit'] / $dayNet) * 100 : 0.0;
                    ?>
                    <tr>
                        <td class="nowrap"><span class="cell-main"><?= e(date('D, d M Y', strtotime($row['sales_date']))) ?></span></td>
                        <td class="num"><?= (int)$row['total_transactions'] ?></td>
                        <td class="num"><?= (int)$stats['units'] ?></td>
                        <td class="num"><?= e(money($row['gross_sales'])) ?></td>
                        <td class="num"><?= e(money($row['total_discount'])) ?></td>
                        <td class="num"><strong><?= e(money($row['net_sales'])) ?></strong></td>
                        <td class="num"><?= e(money($stats['profit'])) ?></td>
                        <td class="num"><?= number_format($dayMargin, 1) ?>%</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td>Period total</td>
                        <td class="num"><?= (int)$totals['transactions'] ?></td>
                        <td class="num"><?= (int)$itemsSold ?></td>
                        <td class="num"><?= e(money($totals['gross'])) ?></td>
                        <td class="num"><?= e(money($totals['discount'])) ?></td>
                        <td class="num"><?= e(money($totals['net'])) ?></td>
                        <td class="num"><?= e(money($totalProfit)) ?></td>
                        <td class="num"><?= number_format($margin, 1) ?>%</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="grid grid-2 mt-16">
    <div class="card">
        <div class="card-header">
            <div>
                <h2>Top 5 best-selling products</h2>
                <p>All-time ranking from <code>vw_top_selling_products</code>.</p>
            </div>
        </div>
        <?php if (!$topSellers): ?>
            <div class="empty-state">
                <div class="empty-icon">TOP</div>
                <h3>No sales recorded yet</h3>
                <p>Complete a sale to populate the best-seller ranking.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table-compact">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Product</th>
                            <th class="num">Units sold</th>
                            <th class="num">Revenue</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($topSellers as $i => $t): ?>
                        <tr>
                            <td><span class="badge <?= $i === 0 ? 'badge-warning' : 'badge-muted' ?>"><?= $i + 1 ?></span></td>
                            <td>
                                <span class="cell-main"><?= e($t['name']) ?></span>
                                <span class="cell-sub"><?= e($t['sku']) ?></span>
                            </td>
                            <td class="num"><strong><?= (int)$t['units_sold'] ?></strong></td>
                            <td class="num"><?= e(money($t['revenue'])) ?></td>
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
                <h2>End-of-day archive</h2>
                <p>Calls <code>sp_archive_daily_sales(date)</code> to refresh the summary row in the analytics database.</p>
            </div>
        </div>
        <form method="post" action="<?= e(base_url('reports/sales.php' . (current_query() !== '' ? '?' . current_query() : ''))) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="archive">
            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label" for="archive_date">Sales date to archive</label>
                    <input class="form-control" type="date" id="archive_date" name="archive_date"
                           value="<?= e($to) ?>" max="<?= e($today) ?>" required>
                </div>
                <div class="form-group" style="justify-content:flex-end">
                    <span class="form-label">Action</span>
                    <button class="btn btn-primary" type="submit">Archive / refresh day</button>
                </div>
            </div>
        </form>
        <div class="note-box">
            <strong>Safe to re-run.</strong> Archiving the same date again recalculates the row from the current
            completed transactions and updates the existing summary (upsert) — no duplicates are created.
            The stored procedure runs in its own transaction and spans both databases atomically.
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div>
            <h2>Archived daily summaries</h2>
            <p>Most recent 14 rows from <code>pos_analytics_logs_db.daily_sales_archival</code>.</p>
        </div>
    </div>
    <?php if (!$archived): ?>
        <div class="empty-state">
            <div class="empty-icon">AR</div>
            <h3>No archived summaries yet</h3>
            <p>Use the end-of-day archive form above to snapshot a day's sales.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table-compact">
                <thead>
                    <tr>
                        <th>Sales date</th>
                        <th class="num">Transactions</th>
                        <th class="num">Items sold</th>
                        <th class="num">Gross sales</th>
                        <th class="num">Discounts</th>
                        <th class="num">Net sales</th>
                        <th class="num">Profit</th>
                        <th>Archived at</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($archived as $a): ?>
                    <tr>
                        <td class="nowrap">
                            <span class="cell-main"><?= e(date('d M Y', strtotime($a['sales_date']))) ?></span>
                            <span class="cell-sub"><?= e($a['sales_date']) ?></span>
                        </td>
                        <td class="num"><?= (int)$a['total_transactions'] ?></td>
                        <td class="num"><?= (int)$a['total_items_sold'] ?></td>
                        <td class="num"><?= e(money($a['gross_sales'])) ?></td>
                        <td class="num"><?= e(money($a['total_discount'])) ?></td>
                        <td class="num"><strong><?= e(money($a['net_sales'])) ?></strong></td>
                        <td class="num"><?= e(money($a['total_profit'])) ?></td>
                        <td class="nowrap"><?= e(format_dt($a['archived_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
