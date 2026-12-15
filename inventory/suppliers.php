<?php
/**
 * Inventory — suppliers directory.
 * Managers/admins only. Suppliers with linked products cannot be deleted
 * (products.supplier_id FK); reassign the products first.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$store = db_store();

if (is_post() && input_string($_POST, 'action') === 'delete') {
    require_csrf();
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        flash('error', 'Invalid supplier.');
        redirect('inventory/suppliers.php');
    }

    $stmt = $store->prepare('SELECT COUNT(*) FROM products WHERE supplier_id = ?');
    $stmt->execute([$id]);
    $linked = (int)$stmt->fetchColumn();

    if ($linked > 0) {
        flash('error', 'Cannot delete this supplier: ' . $linked . ' product(s) still reference it. Reassign those products first.');
    } else {
        try {
            $del = $store->prepare('DELETE FROM suppliers WHERE id = ?');
            $del->execute([$id]);
            flash($del->rowCount() > 0 ? 'success' : 'error', $del->rowCount() > 0 ? 'Supplier deleted.' : 'Supplier not found.');
        } catch (PDOException $e) {
            flash('error', 'Could not delete the supplier because it is still referenced.');
        }
    }
    redirect('inventory/suppliers.php' . (current_query() !== '' ? '?' . current_query() : ''));
}

$q = input_string($_GET, 'q');

$sql = 'SELECT s.id, s.company_name, s.contact_person, s.phone, s.email, s.address, s.created_at,
               COUNT(p.id) AS product_count,
               COALESCE(SUM(CASE WHEN p.is_active = 1 AND p.stock_qty <= p.min_stock_alert THEN 1 ELSE 0 END), 0) AS low_stock_count
          FROM suppliers s
          LEFT JOIN products p ON p.supplier_id = s.id';

$params = [];
if ($q !== '') {
    $sql .= ' WHERE (s.company_name LIKE ? OR s.contact_person LIKE ? OR s.phone LIKE ? OR s.email LIKE ?)';
    $like = '%' . $q . '%';
    $params = [$like, $like, $like, $like];
}

$sql .= ' GROUP BY s.id, s.company_name, s.contact_person, s.phone, s.email, s.address, s.created_at
          ORDER BY s.company_name ASC';

$stmt = $store->prepare($sql);
$stmt->execute($params);
$suppliers = $stmt->fetchAll();

$page_title = 'Suppliers';
$page_subtitle = 'Vendor contacts used on reorder alerts and product records.';
$active_nav = 'inventory.suppliers';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/low_stock.php')) . '">Low-stock alerts</a>'
              . '<a class="btn btn-primary" href="' . e(base_url('inventory/supplier_form.php')) . '">+ Add supplier</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<form class="filters" method="get" action="<?= e(base_url('inventory/suppliers.php')) ?>">
    <div class="form-group mb-0">
        <label class="form-label" for="q">Search suppliers</label>
        <input class="form-control" type="text" id="q" name="q" value="<?= e($q) ?>" placeholder="Company, contact, phone or email">
    </div>
    <div class="filter-actions">
        <button class="btn btn-primary" type="submit">Search</button>
        <?php if ($q !== ''): ?>
            <a class="btn btn-ghost" href="<?= e(base_url('inventory/suppliers.php')) ?>">Reset</a>
        <?php endif; ?>
    </div>
</form>

<div class="card">
    <div class="card-header">
        <div>
            <h2><?= count($suppliers) ?> supplier<?= count($suppliers) === 1 ? '' : 's' ?></h2>
            <p>Supplier details are private to managers and never exposed to the kiosk.</p>
        </div>
    </div>

    <?php if (!$suppliers): ?>
        <div class="empty-state">
            <div class="empty-icon">SP</div>
            <h3>No suppliers found</h3>
            <p><?= $q !== '' ? 'No supplier matches your search.' : 'Add your first supplier to link products for reordering.' ?></p>
            <a class="btn btn-primary" href="<?= e(base_url('inventory/supplier_form.php')) ?>">+ Add supplier</a>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Company</th>
                        <th>Contact person</th>
                        <th>Phone</th>
                        <th>Email</th>
                        <th class="num">Products</th>
                        <th class="num">Low stock</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($suppliers as $s): ?>
                    <tr>
                        <td>
                            <span class="cell-main"><?= e($s['company_name']) ?></span>
                            <?php if ($s['address']): ?><span class="cell-sub"><?= e($s['address']) ?></span><?php endif; ?>
                        </td>
                        <td><?= $s['contact_person'] ? e($s['contact_person']) : '<span class="muted">—</span>' ?></td>
                        <td class="nowrap"><?= e($s['phone']) ?></td>
                        <td><?= $s['email'] ? '<a href="mailto:' . e($s['email']) . '">' . e($s['email']) . '</a>' : '<span class="muted">—</span>' ?></td>
                        <td class="num"><?= (int)$s['product_count'] ?></td>
                        <td class="num">
                            <?php if ((int)$s['low_stock_count'] > 0): ?>
                                <span class="badge badge-danger"><?= (int)$s['low_stock_count'] ?></span>
                            <?php else: ?>
                                <span class="muted">0</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="table-actions" style="justify-content:flex-end">
                                <a class="btn btn-secondary btn-sm" href="<?= e(base_url('inventory/supplier_form.php?id=' . (int)$s['id'])) ?>">Edit</a>
                                <form class="inline-form" method="post" action="<?= e(base_url('inventory/suppliers.php' . ($q !== '' ? '?' . current_query() : ''))) ?>"
                                      data-confirm="Delete supplier &quot;<?= e($s['company_name']) ?>&quot;? This cannot be undone.">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                    <button class="btn btn-ghost btn-sm" type="submit">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
