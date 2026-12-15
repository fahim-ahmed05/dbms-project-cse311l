<?php
/**
 * Inventory — restock & stock adjustment.
 *
 * Stock is changed ONLY by `UPDATE products SET stock_qty = stock_qty + ?`.
 * The database trigger trg_products_au then writes the movement to
 * pos_analytics_logs_db.stock_audit_logs in the same statement/transaction:
 *   increase -> change_type 'restock'
 *   decrease -> change_type 'manual_adjustment'
 * PHP never inserts an audit row itself (no double logging).
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$store = db_store();
$logs = db_logs();

$selectedId = (int)($_GET['product_id'] ?? $_POST['product_id'] ?? 0);
$selectedMode = input_string($_GET, 'mode') === 'out' ? 'out' : 'in';
$selectedQty = input_string($_GET, 'qty');
if (!preg_match('/^\d{1,7}$/', $selectedQty) || (int)$selectedQty < 1) {
    $selectedQty = '';
}

if (is_post()) {
    require_csrf();

    $productId = (int)($_POST['product_id'] ?? 0);
    $mode = input_string($_POST, 'mode');
    $qtyRaw = input_string($_POST, 'quantity');

    if ($productId <= 0) {
        flash('error', 'Choose a product to adjust.');
        redirect('inventory/restock.php');
    }
    if (!in_array($mode, ['in', 'out'], true)) {
        flash('error', 'Choose whether stock is coming in or going out.');
        redirect('inventory/restock.php?product_id=' . $productId);
    }
    if (!preg_match('/^\d{1,7}$/', $qtyRaw) || (int)$qtyRaw <= 0) {
        flash('error', 'Quantity must be a whole number greater than zero.');
        redirect('inventory/restock.php?product_id=' . $productId . '&mode=' . urlencode($mode));
    }

    $qty = (int)$qtyRaw;
    $delta = $mode === 'in' ? $qty : -$qty;

    try {
        $store->beginTransaction();

        $stmt = $store->prepare('SELECT id, name, stock_qty FROM products WHERE id = ? FOR UPDATE');
        $stmt->execute([$productId]);
        $product = $stmt->fetch();

        if (!$product) {
            $store->rollBack();
            flash('error', 'Product not found.');
            redirect('inventory/restock.php');
        }

        $before = (int)$product['stock_qty'];
        $after = $before + $delta;

        if ($after < 0) {
            $store->rollBack();
            flash('error', 'Cannot remove ' . $qty . ' units of "' . $product['name'] . '": only ' . $before . ' in stock.');
            redirect('inventory/restock.php?product_id=' . $productId . '&mode=out');
        }

        // Fires trg_products_au (stock audit log) inside the same transaction.
        $upd = $store->prepare('UPDATE products SET stock_qty = stock_qty + ? WHERE id = ?');
        $upd->execute([$delta, $productId]);

        $store->commit();

        if ($mode === 'in') {
            flash('success', 'Restocked "' . $product['name'] . '": +' . $qty . ' units. Stock is now ' . $after . '.');
        } else {
            flash('success', 'Stock adjusted for "' . $product['name'] . '": -' . $qty . ' units. Stock is now ' . $after . '.');
        }
        redirect('inventory/restock.php?product_id=' . $productId);
    } catch (Throwable $e) {
        if ($store->inTransaction()) {
            $store->rollBack();
        }
        flash('error', 'Stock update failed. Please try again.');
        redirect('inventory/restock.php?product_id=' . $productId);
    }
}

$products = $store->query(
    'SELECT p.id, p.sku, p.name, p.stock_qty, p.min_stock_alert, p.is_active, c.name AS category_name
       FROM products p
       JOIN categories c ON c.id = p.category_id
      ORDER BY p.is_active DESC, p.name ASC'
)->fetchAll();

$selectedProduct = null;
foreach ($products as $p) {
    if ((int)$p['id'] === $selectedId) {
        $selectedProduct = $p;
        break;
    }
}

$recentMovements = $logs->query(
    'SELECT id, product_id, product_name_snapshot, change_type, quantity_change,
            stock_before, stock_after, reference_type, reference_id, created_at
       FROM stock_audit_logs
      ORDER BY id DESC
      LIMIT 8'
)->fetchAll();

$page_title = 'Restock & adjust';
$page_subtitle = 'Receive shipments or write off damaged stock. Every change is audited automatically by the database.';
$active_nav = 'inventory.restock';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/low_stock.php')) . '">Low-stock alerts</a>'
              . '<a class="btn btn-secondary" href="' . e(base_url('logs/stock_audit.php')) . '">Open audit log</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<div class="grid grid-2">
    <div class="card">
        <div class="card-header">
            <div>
                <h2>Record a stock movement</h2>
                <p>The trigger writes stock_before, stock_after and the change type to the audit database.</p>
            </div>
        </div>

        <?php if ($selectedProduct): ?>
            <div class="note-box mb-16">
                <strong><?= e($selectedProduct['name']) ?></strong>
                <span class="chip"><?= e($selectedProduct['sku']) ?></span><br>
                Current stock: <strong><?= (int)$selectedProduct['stock_qty'] ?> units</strong>
                · Minimum alert: <?= (int)$selectedProduct['min_stock_alert'] ?>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e(base_url('inventory/restock.php')) ?>">
            <?= csrf_field() ?>

            <div class="form-group">
                <label class="form-label" for="product_id">Product <span class="req">*</span></label>
                <select class="form-control" id="product_id" name="product_id" required>
                    <option value="">Select a product…</option>
                    <?php foreach ($products as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"<?= $selectedId === (int)$p['id'] ? ' selected' : '' ?>>
                            <?= e($p['name']) ?> (<?= e($p['sku']) ?>) — stock <?= (int)$p['stock_qty'] ?><?= (int)$p['is_active'] === 1 ? '' : ' [inactive]' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-grid">
                <div class="form-group">
                    <label class="form-label" for="mode">Movement type <span class="req">*</span></label>
                    <select class="form-control" id="mode" name="mode" required>
                        <option value="in"<?= $selectedMode === 'in' ? ' selected' : '' ?>>Stock in — restock shipment</option>
                        <option value="out"<?= $selectedMode === 'out' ? ' selected' : '' ?>>Stock out — adjustment / wastage</option>
                    </select>
                    <span class="form-hint">In = logged as <code>restock</code>; out = logged as <code>manual_adjustment</code>.</span>
                </div>
                <div class="form-group">
                    <label class="form-label" for="quantity">Quantity <span class="req">*</span></label>
                    <input class="form-control" type="number" id="quantity" name="quantity" min="1" step="1"
                           value="<?= e($selectedQty !== '' ? $selectedQty : '1') ?>" required>
                    <span class="form-hint">Whole units. Stock can never go below zero.</span>
                </div>
            </div>

            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Apply stock movement</button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-header">
            <div>
                <h2>Recent stock movements</h2>
                <p>Latest rows from <code>pos_analytics_logs_db.stock_audit_logs</code>.</p>
            </div>
            <a class="card-link" href="<?= e(base_url('logs/stock_audit.php')) ?>">View all →</a>
        </div>

        <?php if (!$recentMovements): ?>
            <div class="empty-state">
                <div class="empty-icon">LOG</div>
                <h3>No stock movements yet</h3>
                <p>Restocks, sales, voids and manual adjustments will appear here.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table-compact">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Type</th>
                            <th class="num">Change</th>
                            <th class="num">Before → After</th>
                            <th>When</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentMovements as $m): ?>
                        <tr>
                            <td>
                                <span class="cell-main"><?= e($m['product_name_snapshot']) ?></span>
                                <span class="cell-sub">Product #<?= (int)$m['product_id'] ?><?= $m['reference_id'] !== null ? ' · ref ' . e((string)$m['reference_type']) . ' #' . (int)$m['reference_id'] : '' ?></span>
                            </td>
                            <td><span class="badge badge-muted"><?= e(change_type_label($m['change_type'])) ?></span></td>
                            <td class="num <?= (int)$m['quantity_change'] >= 0 ? 'qty-plus' : 'qty-minus' ?>">
                                <?= (int)$m['quantity_change'] > 0 ? '+' : '' ?><?= (int)$m['quantity_change'] ?>
                            </td>
                            <td class="num"><?= (int)$m['stock_before'] ?> → <?= (int)$m['stock_after'] ?></td>
                            <td class="nowrap"><?= e(format_dt($m['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card mt-16">
    <div class="card-header">
        <div>
            <h2>Select a product to adjust</h2>
            <p>Click "Adjust" to preselect a product on the left.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table table-compact">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Category</th>
                    <th class="num">In stock</th>
                    <th class="num">Min alert</th>
                    <th>Status</th>
                    <th class="text-right">Action</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($products as $p):
                $stock = (int)$p['stock_qty'];
                $min = (int)$p['min_stock_alert'];
                ?>
                <tr>
                    <td>
                        <span class="cell-main"><?= e($p['name']) ?></span>
                        <span class="cell-sub"><?= e($p['sku']) ?></span>
                    </td>
                    <td><?= e($p['category_name']) ?></td>
                    <td class="num"><?= $stock ?></td>
                    <td class="num"><?= $min ?></td>
                    <td>
                        <?php if ((int)$p['is_active'] !== 1): ?>
                            <span class="badge badge-muted">Inactive</span>
                        <?php elseif ($stock === 0): ?>
                            <span class="badge badge-danger">Out of stock</span>
                        <?php elseif ($stock <= $min): ?>
                            <span class="badge badge-warning">Low stock</span>
                        <?php else: ?>
                            <span class="badge badge-success">Healthy</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-right">
                        <a class="btn btn-secondary btn-sm" href="<?= e(base_url('inventory/restock.php?product_id=' . (int)$p['id'] . '&mode=in')) ?>">Adjust</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
