<?php
/**
 * Inventory - low-stock reorder dashboard.
 *
 * Lists active products whose stock is at or below the minimum alert level,
 * together with the supplier contact for reordering.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$items = db_rows(
    'SELECT p.id, p.sku, p.name, p.stock_qty, p.min_stock_alert,
            s.company_name AS supplier_name, s.phone AS supplier_phone,
            s.email AS supplier_email
       FROM products p
       LEFT JOIN suppliers s ON s.id = p.supplier_id
      WHERE p.is_active = 1 AND p.stock_qty <= p.min_stock_alert
      ORDER BY p.stock_qty ASC, p.name ASC'
);

$outOfStock = 0;
$totalShortfall = 0;
foreach ($items as $item) {
    $stock = (int)$item['stock_qty'];
    $min = (int)$item['min_stock_alert'];
    if ($stock === 0) {
        $outOfStock++;
    }
    $totalShortfall += max(0, $min - $stock);
}

$page_title = 'Low-stock alerts';
$page_subtitle = 'Products at or below their reorder threshold, with supplier contacts for quick purchasing.';
$active_nav = 'inventory.low_stock';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/products.php')) . '">All products</a>'
              . '<a class="btn btn-secondary" href="' . e(base_url('inventory/suppliers.php')) . '">Suppliers</a>'
              . '<a class="btn btn-primary" href="' . e(base_url('inventory/restock.php')) . '">Restock now</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<div class="stat-grid">
    <div class="stat-card accent-red">
        <div class="stat-label">Items needing reorder</div>
        <div class="stat-value"><?= count($items) ?></div>
        <div class="stat-hint">Products below minimum level</div>
    </div>
    <div class="stat-card accent-amber">
        <div class="stat-label">Out of stock</div>
        <div class="stat-value"><?= (int)$outOfStock ?></div>
        <div class="stat-hint">Zero units on hand</div>
    </div>
    <div class="stat-card accent-blue">
        <div class="stat-label">Units to reach threshold</div>
        <div class="stat-value"><?= (int)$totalShortfall ?></div>
        <div class="stat-hint">Sum of minimum-level shortfalls</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Refresh</div>
        <div class="stat-value" style="font-size:17px">Live list</div>
        <div class="stat-hint">Recalculated on every page load</div>
    </div>
</div>

<?php if (!$items): ?>
    <div class="card">
        <div class="empty-state">
            <div class="empty-icon">OK</div>
            <h2>No low-stock alerts</h2>
            <p>Every active product is currently above its minimum stock threshold.</p>
            <a class="btn btn-primary" href="<?= e(base_url('inventory/products.php')) ?>">Back to products</a>
        </div>
    </div>
<?php else: ?>
    <div class="reorder-grid">
        <?php foreach ($items as $item):
            $stock = (int)$item['stock_qty'];
            $min = (int)$item['min_stock_alert'];
            $isOut = $stock === 0;
            // Suggested purchase: enough to bring stock to twice the reorder level.
            $suggested = max($min * 2 - $stock, 1);
            $restockUrl = base_url('inventory/restock.php?' . http_build_query([
                'product_id' => (int)$item['id'],
                'mode'       => 'in',
                'qty'        => $suggested,
            ]));
            ?>
            <article class="reorder-card<?= $isOut ? '' : ' is-warn' ?>">
                <div>
                    <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
                        <h3><?= e($item['name']) ?></h3>
                        <?php if ($isOut): ?>
                            <span class="badge badge-danger">Out of stock</span>
                        <?php else: ?>
                            <span class="badge badge-warning">Low stock</span>
                        <?php endif; ?>
                    </div>
                    <span class="sku"><?= e($item['sku']) ?></span>
                </div>

                <div class="reorder-stats">
                    <div>On hand<strong class="<?= $isOut ? 'text-danger' : '' ?>"><?= $stock ?></strong></div>
                    <div>Min alert<strong><?= $min ?></strong></div>
                    <div>Suggested order<strong><?= $suggested ?></strong></div>
                </div>

                <div class="supplier-box">
                    <?php if ($item['supplier_name']): ?>
                        <strong><?= e($item['supplier_name']) ?></strong>
                        <?php if ($item['supplier_phone']): ?>
                            <div>Phone: <a href="tel:<?= e($item['supplier_phone']) ?>"><?= e($item['supplier_phone']) ?></a></div>
                        <?php endif; ?>
                        <?php if ($item['supplier_email']): ?>
                            <div>Email: <a href="mailto:<?= e($item['supplier_email']) ?>?subject=<?= e(rawurlencode('Reorder: ' . $item['name'] . ' (' . $item['sku'] . ')')) ?>"><?= e($item['supplier_email']) ?></a></div>
                        <?php endif; ?>
                    <?php else: ?>
                        <strong class="muted">No supplier linked</strong>
                        <div>Assign a supplier from the product edit page.</div>
                    <?php endif; ?>
                </div>

                <div class="table-actions">
                    <a class="btn btn-primary btn-sm" href="<?= e($restockUrl) ?>">Restock <?= $suggested ?> units</a>
                    <a class="btn btn-secondary btn-sm" href="<?= e(base_url('inventory/product_form.php?id=' . (int)$item['id'])) ?>">Edit product</a>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
