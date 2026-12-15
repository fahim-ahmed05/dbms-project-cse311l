<?php
/**
 * Inventory — product catalogue.
 * Managers/admins only. Lists products with search/filters, and allows
 * activating/deactivating a product. Price/cost/stock edits live in the form
 * and restock pages so stock always moves through the audit trigger.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$store = db_store();

if (is_post() && input_string($_POST, 'action') === 'toggle_active') {
    require_csrf();
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
        $stmt = $store->prepare('UPDATE products SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() > 0) {
            flash('success', 'Product availability updated.');
        } else {
            flash('error', 'Product not found.');
        }
    }
    redirect('inventory/products.php' . (current_query() !== '' ? '?' . current_query() : ''));
}

$q = input_string($_GET, 'q');
$categoryId = (int)($_GET['category'] ?? 0);
$supplierId = (int)($_GET['supplier'] ?? 0);
$status = input_string($_GET, 'status');
$stockFilter = input_string($_GET, 'stock');

if (!in_array($status, ['', 'active', 'inactive'], true)) {
    $status = '';
}
if (!in_array($stockFilter, ['', 'low', 'out'], true)) {
    $stockFilter = '';
}

$categories = $store->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
$suppliers = $store->query('SELECT id, company_name FROM suppliers ORDER BY company_name')->fetchAll();

$where = [];
$params = [];

if ($q !== '') {
    $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}
if ($categoryId > 0) {
    $where[] = 'p.category_id = ?';
    $params[] = $categoryId;
}
if ($supplierId > 0) {
    $where[] = 'p.supplier_id = ?';
    $params[] = $supplierId;
}
if ($status === 'active') {
    $where[] = 'p.is_active = 1';
} elseif ($status === 'inactive') {
    $where[] = 'p.is_active = 0';
}
if ($stockFilter === 'low') {
    $where[] = 'p.stock_qty <= p.min_stock_alert';
} elseif ($stockFilter === 'out') {
    $where[] = 'p.stock_qty = 0';
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

$countStmt = $store->prepare("SELECT COUNT(*) FROM products p{$whereSql}");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();

$perPage = 15;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$sql = "SELECT p.id, p.sku, p.barcode, p.name, p.price, p.cost_price, p.stock_qty,
               p.min_stock_alert, p.is_active,
               c.name AS category_name, s.company_name AS supplier_name
          FROM products p
          JOIN categories c ON c.id = p.category_id
          LEFT JOIN suppliers s ON s.id = p.supplier_id
          {$whereSql}
         ORDER BY p.is_active DESC, p.name ASC
         LIMIT ? OFFSET ?";

$stmt = $store->prepare($sql);
$bindIndex = 1;
foreach ($params as $param) {
    $stmt->bindValue($bindIndex++, $param);
}
$stmt->bindValue($bindIndex++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($bindIndex, $offset, PDO::PARAM_INT);
$stmt->execute();
$products = $stmt->fetchAll();

$hasFilters = $q !== '' || $categoryId > 0 || $supplierId > 0 || $status !== '' || $stockFilter !== '';

$page_title = 'Products';
$page_subtitle = 'Manage the item master: pricing, cost, supplier links and catalogue availability.';
$active_nav = 'inventory.products';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/restock.php')) . '">Restock / adjust</a>'
              . '<a class="btn btn-primary" href="' . e(base_url('inventory/product_form.php')) . '">+ Add product</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<form class="filters" method="get" action="<?= e(base_url('inventory/products.php')) ?>">
    <div class="form-group mb-0">
        <label class="form-label" for="q">Search</label>
        <input class="form-control" type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, SKU or barcode">
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="category">Category</label>
        <select class="form-control" id="category" name="category">
            <option value="">All categories</option>
            <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['id'] ?>"<?= $categoryId === (int)$c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="supplier">Supplier</label>
        <select class="form-control" id="supplier" name="supplier">
            <option value="">All suppliers</option>
            <?php foreach ($suppliers as $s): ?>
                <option value="<?= (int)$s['id'] ?>"<?= $supplierId === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['company_name']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="status">Status</label>
        <select class="form-control" id="status" name="status">
            <option value="">Any status</option>
            <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Active</option>
            <option value="inactive"<?= $status === 'inactive' ? ' selected' : '' ?>>Inactive</option>
        </select>
    </div>
    <div class="form-group mb-0">
        <label class="form-label" for="stock">Stock level</label>
        <select class="form-control" id="stock" name="stock">
            <option value="">Any level</option>
            <option value="low"<?= $stockFilter === 'low' ? ' selected' : '' ?>>Low / at threshold</option>
            <option value="out"<?= $stockFilter === 'out' ? ' selected' : '' ?>>Out of stock</option>
        </select>
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Filter</button>
        <?php if ($hasFilters): ?>
            <a class="btn btn-ghost" href="<?= e(base_url('inventory/products.php')) ?>">Reset</a>
        <?php endif; ?>
    </div>
</form>

<div class="card">
    <div class="card-header">
        <div>
            <h2><?= (int)$totalRows ?> product<?= $totalRows === 1 ? '' : 's' ?> found</h2>
            <p>Page <?= (int)$page ?> of <?= (int)$totalPages ?><?= $hasFilters ? ' · filtered result' : '' ?></p>
        </div>
    </div>

    <?php if (!$products): ?>
        <div class="empty-state">
            <div class="empty-icon">PR</div>
            <h3>No products match these filters</h3>
            <p>Try a different search term, or add a new product to the catalogue.</p>
            <a class="btn btn-primary" href="<?= e(base_url('inventory/product_form.php')) ?>">+ Add product</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Category</th>
                        <th>Supplier</th>
                        <th class="num">Price</th>
                        <th class="num">Cost</th>
                        <th>Stock</th>
                        <th>Status</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($products as $p):
                    $stock = (int)$p['stock_qty'];
                    $min = (int)$p['min_stock_alert'];
                    $meterMax = max($min * 2, 1);
                    $meterPct = min(100, (int)round(($stock / $meterMax) * 100));
                    $meterClass = $stock === 0 ? 'low' : ($stock <= $min ? 'low' : ($stock <= $min * 1.5 ? 'warn' : ''));
                    ?>
                    <tr>
                        <td>
                            <span class="cell-main"><?= e($p['name']) ?></span>
                            <span class="cell-sub"><?= e($p['sku']) ?><?= $p['barcode'] ? ' · ' . e($p['barcode']) : '' ?></span>
                        </td>
                        <td><?= e($p['category_name']) ?></td>
                        <td><?= $p['supplier_name'] ? e($p['supplier_name']) : '<span class="muted">—</span>' ?></td>
                        <td class="num"><?= e(money($p['price'])) ?></td>
                        <td class="num"><?= e(money($p['cost_price'])) ?></td>
                        <td>
                            <div class="stock-cell">
                                <span><strong><?= $stock ?></strong> <span class="muted">/ min <?= $min ?></span></span>
                                <div class="stock-meter <?= e($meterClass) ?>"><span style="width: <?= $meterPct ?>%"></span></div>
                            </div>
                        </td>
                        <td>
                            <?php if ((int)$p['is_active'] === 1): ?>
                                <span class="badge badge-success">Active</span>
                            <?php else: ?>
                                <span class="badge badge-muted">Inactive</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="table-actions" style="justify-content:flex-end">
                                <a class="btn btn-secondary btn-sm" href="<?= e(base_url('inventory/product_form.php?id=' . (int)$p['id'])) ?>">Edit</a>
                                <a class="btn btn-ghost btn-sm" href="<?= e(base_url('inventory/restock.php?product_id=' . (int)$p['id'])) ?>">Stock</a>
                                <form class="inline-form" method="post" action="<?= e(base_url('inventory/products.php' . ($hasFilters ? '?' . current_query(['page' => $page]) : ''))) ?>"
                                      data-confirm="<?= (int)$p['is_active'] === 1 ? 'Hide this product from the kiosk and POS catalogue?' : 'Make this product available again?' ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit"><?= (int)$p['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            </div>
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
