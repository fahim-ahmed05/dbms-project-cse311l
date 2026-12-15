<?php
/**
 * Inventory — add / edit supplier.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);

$store = db_store();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$isEdit = $id > 0;
$errors = [];

$values = [
    'id'             => $id,
    'company_name'   => '',
    'contact_person' => '',
    'phone'          => '',
    'email'          => '',
    'address'        => '',
];

if ($isEdit) {
    $stmt = $store->prepare('SELECT id, company_name, contact_person, phone, email, address FROM suppliers WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) {
        flash('error', 'Supplier not found.');
        redirect('inventory/suppliers.php');
    }
    if (!is_post()) {
        $values = array_merge($values, $existing);
    }
}

if (is_post()) {
    require_csrf();

    $values['company_name']   = input_string($_POST, 'company_name');
    $values['contact_person'] = input_string($_POST, 'contact_person');
    $values['phone']          = input_string($_POST, 'phone');
    $values['email']          = input_string($_POST, 'email');
    $values['address']        = input_string($_POST, 'address');

    if ($values['company_name'] === '' || strlen($values['company_name']) > 150) {
        $errors['company_name'] = 'Company name is required (max 150 characters).';
    }
    if ($values['phone'] === '' || strlen($values['phone']) > 30) {
        $errors['phone'] = 'Phone number is required (max 30 characters).';
    }
    if (strlen($values['contact_person']) > 100) {
        $errors['contact_person'] = 'Contact person must be 100 characters or fewer.';
    }
    if ($values['email'] !== '' && (strlen($values['email']) > 120 || !filter_var($values['email'], FILTER_VALIDATE_EMAIL))) {
        $errors['email'] = 'Enter a valid email address (max 120 characters) or leave blank.';
    }
    if (strlen($values['address']) > 255) {
        $errors['address'] = 'Address must be 255 characters or fewer.';
    }

    if (!$errors) {
        try {
            $params = [
                $values['company_name'],
                $values['contact_person'] !== '' ? $values['contact_person'] : null,
                $values['phone'],
                $values['email'] !== '' ? $values['email'] : null,
                $values['address'] !== '' ? $values['address'] : null,
            ];
            if ($isEdit) {
                $params[] = $id;
                $stmt = $store->prepare(
                    'UPDATE suppliers
                        SET company_name = ?, contact_person = ?, phone = ?, email = ?, address = ?
                      WHERE id = ?'
                );
                $stmt->execute($params);
                flash('success', 'Supplier "' . $values['company_name'] . '" updated.');
            } else {
                $stmt = $store->prepare(
                    'INSERT INTO suppliers (company_name, contact_person, phone, email, address)
                     VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute($params);
                flash('success', 'Supplier "' . $values['company_name'] . '" added.');
            }
            redirect('inventory/suppliers.php');
        } catch (PDOException $e) {
            $errors['general'] = 'Could not save the supplier. Please try again.';
        }
    }
}

$page_title = $isEdit ? 'Edit supplier' : 'Add supplier';
$page_subtitle = $isEdit
    ? 'Update vendor contact details used on reorder alerts.'
    : 'Add a vendor so products can be linked to a supplier.';
$active_nav = 'inventory.suppliers';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('inventory/suppliers.php')) . '">← Back to suppliers</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<div class="card form-card">
    <?php if (isset($errors['general'])): ?>
        <div class="alert alert-error" role="alert"><span><?= e($errors['general']) ?></span></div>
    <?php endif; ?>

    <form method="post" action="<?= e(base_url('inventory/supplier_form.php' . ($isEdit ? '?id=' . $id : ''))) ?>" novalidate>
        <?= csrf_field() ?>
        <?php if ($isEdit): ?>
            <input type="hidden" name="id" value="<?= (int)$id ?>">
        <?php endif; ?>

        <div class="form-section-title">Supplier details</div>
        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="company_name">Company name <span class="req">*</span></label>
                <input class="form-control" type="text" id="company_name" name="company_name" maxlength="150"
                       value="<?= e($values['company_name']) ?>" required>
                <?php if (isset($errors['company_name'])): ?><span class="form-error"><?= e($errors['company_name']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="contact_person">Contact person</label>
                <input class="form-control" type="text" id="contact_person" name="contact_person" maxlength="100"
                       value="<?= e($values['contact_person']) ?>">
                <?php if (isset($errors['contact_person'])): ?><span class="form-error"><?= e($errors['contact_person']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="phone">Phone <span class="req">*</span></label>
                <input class="form-control" type="text" id="phone" name="phone" maxlength="30"
                       value="<?= e($values['phone']) ?>" required>
                <?php if (isset($errors['phone'])): ?><span class="form-error"><?= e($errors['phone']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="email">Email</label>
                <input class="form-control" type="email" id="email" name="email" maxlength="120"
                       value="<?= e($values['email']) ?>">
                <?php if (isset($errors['email'])): ?><span class="form-error"><?= e($errors['email']) ?></span><?php endif; ?>
            </div>
            <div class="form-group span-2">
                <label class="form-label" for="address">Address</label>
                <textarea class="form-control" id="address" name="address" maxlength="255"
                          placeholder="Warehouse / office address"><?= e($values['address']) ?></textarea>
                <?php if (isset($errors['address'])): ?><span class="form-error"><?= e($errors['address']) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save changes' : 'Add supplier' ?></button>
            <a class="btn btn-ghost" href="<?= e(base_url('inventory/suppliers.php')) ?>">Cancel</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
