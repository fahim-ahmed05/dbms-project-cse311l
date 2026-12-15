<?php
/**
 * Inventory — add / edit product.
 * Stock is only editable as "opening stock" on creation; subsequent stock
 * changes must go through restock.php so the database audit trigger runs.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$store = db_store();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$isEdit = $id > 0;
$errors = [];

$categories = $store->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
$suppliers = $store->query('SELECT id, company_name FROM suppliers ORDER BY company_name')->fetchAll();

$values = [
    'id'              => $id,
    'name'            => '',
    'sku'             => '',
    'barcode'         => '',
    'description'     => '',
    'category_id'     => '',
    'supplier_id'     => '',
    'price'           => '',
    'cost_price'      => '',
    'min_stock_alert' => '5',
    'stock_qty'       => '0',
    'is_active'       => 1,
    'current_stock'   => 0,
];

if ($isEdit) {
    $stmt = $store->prepare('SELECT * FROM products WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        flash('error', 'Product not found.');
        redirect('inventory/products.php');
    }
    if (!is_post()) {
        $values = array_merge($values, [
            'name'            => $existing['name'],
            'sku'             => $existing['sku'],
            'barcode'         => (string)$existing['barcode'],
            'description'     => (string)$existing['description'],
            'category_id'     => (int)$existing['category_id'],
            'supplier_id'     => (int)($existing['supplier_id'] ?? 0),
            'price'           => $existing['price'],
            'cost_price'      => $existing['cost_price'],
            'min_stock_alert' => (string)(int)$existing['min_stock_alert'],
            'is_active'       => (int)$existing['is_active'],
            'current_stock'   => (int)$existing['stock_qty'],
        ]);
    } else {
        $values['current_stock'] = (int)$existing['stock_qty'];
    }
}

if (is_post()) {
    require_csrf();

    $values['name']            = input_string($_POST, 'name');
    $values['sku']             = input_string($_POST, 'sku');
    $values['barcode']         = input_string($_POST, 'barcode');
    $values['description']     = input_string($_POST, 'description');
    $values['category_id']     = (int)($_POST['category_id'] ?? 0);
    $values['supplier_id']     = (int)($_POST['supplier_id'] ?? 0);
    $values['price']           = input_string($_POST, 'price');
    $values['cost_price']      = input_string($_POST, 'cost_price');
    $values['min_stock_alert'] = input_string($_POST, 'min_stock_alert');
    $values['stock_qty']       = input_string($_POST, 'stock_qty');
    $values['is_active']       = isset($_POST['is_active']) ? 1 : 0;

    if ($values['name'] === '' || strlen($values['name']) > 150) {
        $errors['name'] = 'Product name is required (max 150 characters).';
    }
    if ($values['sku'] === '' || strlen($values['sku']) > 50) {
        $errors['sku'] = 'SKU is required (max 50 characters).';
    }
    if (strlen($values['barcode']) > 50) {
        $errors['barcode'] = 'Barcode must be 50 characters or fewer.';
    }
    if (strlen($values['description']) > 255) {
        $errors['description'] = 'Description must be 255 characters or fewer.';
    }

    $categoryIds = array_map('intval', array_column($categories, 'id'));
    if (!in_array($values['category_id'], $categoryIds, true)) {
        $errors['category_id'] = 'Choose a valid category.';
    }
    $supplierIds = array_map('intval', array_column($suppliers, 'id'));
    if ($values['supplier_id'] !== 0 && !in_array($values['supplier_id'], $supplierIds, true)) {
        $errors['supplier_id'] = 'Choose a valid supplier.';
    }

    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $values['price'])) {
        $errors['price'] = 'Enter a selling price like 120 or 120.50.';
    }
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $values['cost_price'])) {
        $errors['cost_price'] = 'Enter a cost price like 80 or 80.50.';
    }
    if (!preg_match('/^\d{1,6}$/', $values['min_stock_alert'])) {
        $errors['min_stock_alert'] = 'Minimum alert level must be a whole number, 0 or more.';
    }
    if (!$isEdit && !preg_match('/^\d{1,7}$/', $values['stock_qty'])) {
        $errors['stock_qty'] = 'Opening stock must be a whole number, 0 or more.';
    }
    if (!isset($errors['price']) && !isset($errors['cost_price'])
        && (float)$values['price'] < (float)$values['cost_price']) {
        $errors['price'] = 'Selling price should not be lower than cost price.';
    }

    if (!$errors) {
        try {
            if ($isEdit) {
                $stmt = $store->prepare(
                    'UPDATE products
                        SET name = ?, sku = ?, barcode = ?, description = ?, category_id = ?,
                            supplier_id = ?, price = ?, cost_price = ?, min_stock_alert = ?, is_active = ?
                      WHERE id = ?'
                );
                $stmt->execute([
                    $values['name'],
                    $values['sku'],
                    $values['barcode'] !== '' ? $values['barcode'] : null,
                    $values['description'] !== '' ? $values['description'] : null,
                    $values['category_id'],
                    $values['supplier_id'] > 0 ? $values['supplier_id'] : null,
                    $values['price'],
                    $values['cost_price'],
                    (int)$values['min_stock_alert'],
                    (int)$values['is_active'],
                    $id,
                ]);
                flash('success', 'Product "' . $values['name'] . '" updated. Stock changes are made from Restock & adjust.');
                redirect('inventory/products.php');
            } else {
                $store->beginTransaction();
                $stmt = $store->prepare(
                    'INSERT INTO products
                        (sku, barcode, name, description, category_id, supplier_id,
                         price, cost_price, stock_qty, min_stock_alert, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
                );
                $stmt->execute([
                    $values['sku'],
                    $values['barcode'] !== '' ? $values['barcode'] : null,
                    $values['name'],
                    $values['description'] !== '' ? $values['description'] : null,
                    $values['category_id'],
                    $values['supplier_id'] > 0 ? $values['supplier_id'] : null,
                    $values['price'],
                    $values['cost_price'],
                    (int)$values['min_stock_alert'],
                    (int)$values['is_active'],
                ]);
                $newId = (int)$store->lastInsertId();

                $opening = (int)$values['stock_qty'];
                if ($opening > 0) {
                    // Fires trg_products_au so opening stock is audit-logged as restock.
                    $store->prepare('UPDATE products SET stock_qty = ? WHERE id = ?')
                          ->execute([$opening, $newId]);
                }
                $store->commit();

                flash('success', 'Product "' . $values['name'] . '" created'
                    . ($opening > 0 ? ' with opening stock of ' . $opening . '.' : '.'));
                redirect('inventory/products.php');
            }
        } catch (PDOException $e) {
            if ($store->inTransaction()) {
                $store->rollBack();
            }
            if ((string)$e->getCode() === '23000') {
                $errors['general'] = 'That SKU or barcode is already used by another product.';
            } else {
                $errors['general'] = 'Could not save the product. Please check the values and try again.';
            }
        }
    }
}

$page_title = $isEdit ? 'Edit product' : 'Add product';
$page_subtitle = $isEdit
    ? 'Update pricing, cost, category, supplier and catalogue availability.'
    : 'Create a new item in the product master.';
$active_nav = 'inventory.products';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/products.php')) . '">← Back to products</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<div class="card form-card">
    <?php if (isset($errors['general'])): ?>
        <div class="alert alert-error" role="alert"><span><?= e($errors['general']) ?></span></div>
    <?php endif; ?>

    <form method="post" action="<?= e(base_url('inventory/product_form.php' . ($isEdit ? '?id=' . $id : ''))) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($isEdit): ?>
            <input type="hidden" name="id" value="<?= (int)$id ?>">
        <?php endif; ?>

        <div class="form-section-title">Identity</div>
        <div class="form-grid">
            <div class="form-group span-2">
                <label class="form-label" for="name">Product name <span class="req">*</span></label>
                <input class="form-control" type="text" id="name" name="name" maxlength="150"
                       value="<?= e($values['name']) ?>" required>
                <?php if (isset($errors['name'])): ?><span class="form-error"><?= e($errors['name']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="sku">SKU <span class="req">*</span></label>
                <input class="form-control" type="text" id="sku" name="sku" maxlength="50"
                       value="<?= e($values['sku']) ?>" required>
                <span class="form-hint">Unique serial code, e.g. SKU-1001.</span>
                <?php if (isset($errors['sku'])): ?><span class="form-error"><?= e($errors['sku']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="barcode">Barcode</label>
                <input class="form-control" type="text" id="barcode" name="barcode" maxlength="50"
                       value="<?= e($values['barcode']) ?>">
                <span class="form-hint">Optional, must be unique when present.</span>
                <?php if (isset($errors['barcode'])): ?><span class="form-error"><?= e($errors['barcode']) ?></span><?php endif; ?>
            </div>
            <div class="form-group span-2">
                <label class="form-label" for="description">Description</label>
                <textarea class="form-control" id="description" name="description" maxlength="255"
                          placeholder="Short shelf description shown to staff"><?= e($values['description']) ?></textarea>
                <?php if (isset($errors['description'])): ?><span class="form-error"><?= e($errors['description']) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-section-title">Classification &amp; supplier</div>
        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="category_id">Category <span class="req">*</span></label>
                <select class="form-control" id="category_id" name="category_id" required>
                    <option value="">Select category…</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"<?= (int)$values['category_id'] === (int)$c['id'] ? ' selected' : '' ?>>
                            <?= e($c['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['category_id'])): ?><span class="form-error"><?= e($errors['category_id']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="supplier_id">Supplier</label>
                <select class="form-control" id="supplier_id" name="supplier_id">
                    <option value="0">No supplier linked</option>
                    <?php foreach ($suppliers as $s): ?>
                        <option value="<?= (int)$s['id'] ?>"<?= (int)$values['supplier_id'] === (int)$s['id'] ? ' selected' : '' ?>>
                            <?= e($s['company_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['supplier_id'])): ?><span class="form-error"><?= e($errors['supplier_id']) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-section-title">Pricing &amp; stock rules</div>
        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="price">Selling price <span class="req">*</span></label>
                <div class="input-group">
                    <span class="input-prefix">৳</span>
                    <input class="form-control" type="number" id="price" name="price" min="0" step="0.01"
                           value="<?= e($values['price']) ?>" required>
                </div>
                <?php if (isset($errors['price'])): ?><span class="form-error"><?= e($errors['price']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="cost_price">Cost price <span class="req">*</span></label>
                <div class="input-group">
                    <span class="input-prefix">৳</span>
                    <input class="form-control" type="number" id="cost_price" name="cost_price" min="0" step="0.01"
                           value="<?= e($values['cost_price']) ?>" required>
                </div>
                <span class="form-hint">Used for net profit calculations. Never shown to the kiosk.</span>
                <?php if (isset($errors['cost_price'])): ?><span class="form-error"><?= e($errors['cost_price']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="min_stock_alert">Low-stock alert threshold <span class="req">*</span></label>
                <input class="form-control" type="number" id="min_stock_alert" name="min_stock_alert" min="0" step="1"
                       value="<?= e($values['min_stock_alert']) ?>" required>
                <span class="form-hint">Product appears in reorder alerts when stock ≤ this number.</span>
                <?php if (isset($errors['min_stock_alert'])): ?><span class="form-error"><?= e($errors['min_stock_alert']) ?></span><?php endif; ?>
            </div>

            <?php if (!$isEdit): ?>
                <div class="form-group">
                    <label class="form-label" for="stock_qty">Opening stock</label>
                    <input class="form-control" type="number" id="stock_qty" name="stock_qty" min="0" step="1"
                           value="<?= e($values['stock_qty']) ?>">
                    <span class="form-hint">Recorded as a "restock" audit entry when greater than zero.</span>
                    <?php if (isset($errors['stock_qty'])): ?><span class="form-error"><?= e($errors['stock_qty']) ?></span><?php endif; ?>
                </div>
            <?php else: ?>
                <div class="form-group">
                    <span class="form-label">Current stock</span>
                    <div class="note-box">
                        <strong><?= (int)$values['current_stock'] ?> units</strong> in stock.
                        Use <a href="<?= e(base_url('inventory/restock.php?product_id=' . $id)) ?>">Restock &amp; adjust</a>
                        to change stock so the movement is written to the audit log.
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <div class="checkbox-row">
            <input type="checkbox" id="is_active" name="is_active" value="1"<?= (int)$values['is_active'] === 1 ? ' checked' : '' ?>>
            <label for="is_active">Active — visible in the kiosk catalogue and available for sale</label>
        </div>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save changes' : 'Create product' ?></button>
            <a class="btn btn-ghost" href="<?= e(base_url('inventory/products.php')) ?>">Cancel</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
