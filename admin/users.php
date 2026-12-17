<?php
/**
 * Administrator — manage employee accounts.
 *
 * Owner: Fahim Ahmed (authentication and role-based access).
 *
 * Only administrators may open this page. They can create cashier, manager or
 * administrator accounts, edit accounts (admin/user_edit.php), deactivate or
 * reactivate accounts, and delete accounts with no sales history. The currently
 * signed-in account cannot be deleted or deactivated from here.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['admin']);

$store = db_store();
$currentAdmin = current_user();

$values = [
    'full_name' => '',
    'username'  => '',
    'role'      => 'cashier',
    'email'     => '',
    'phone'     => '',
];
$errors = [];

if (is_post()) {
    require_csrf();
    $action = input_string($_POST, 'action');

    if ($action === 'create') {
        $values['full_name'] = input_string($_POST, 'full_name');
        $values['username']  = input_string($_POST, 'username');
        $values['role']      = input_string($_POST, 'role');
        $values['email']     = input_string($_POST, 'email');
        $values['phone']     = input_string($_POST, 'phone');
        $password            = (string)($_POST['password'] ?? '');
        $passwordConfirm     = (string)($_POST['password_confirm'] ?? '');

        if ($values['full_name'] === '' || mb_strlen($values['full_name']) > 100) {
            $errors['full_name'] = 'Full name is required (max 100 characters).';
        }
        if (preg_match('/^[A-Za-z0-9._-]{3,50}$/', $values['username']) !== 1) {
            $errors['username'] = 'Username must be 3-50 characters using letters, numbers, dot, dash or underscore.';
        }
        if (!in_array($values['role'], AUTH_ROLES, true)) {
            $errors['role'] = 'Choose a valid role.';
        }
        if ($values['email'] !== '' && (
            filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false
            || mb_strlen($values['email']) > 120
        )) {
            $errors['email'] = 'Enter a valid email address (max 120 characters) or leave it blank.';
        }
        if ($values['phone'] !== '' && mb_strlen($values['phone']) > 20) {
            $errors['phone'] = 'Phone number must be 20 characters or fewer.';
        }
        if ($password === '') {
            $errors['password'] = 'Password is required.';
        } elseif (($problem = auth_password_problem($password)) !== null) {
            $errors['password'] = $problem;
        }
        if ($passwordConfirm !== $password) {
            $errors['password_confirm'] = 'Passwords do not match.';
        }

        if (!isset($errors['username'])) {
            $check = $store->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
            $check->execute([$values['username']]);
            if ((int)$check->fetchColumn() > 0) {
                $errors['username'] = 'That username is already in use.';
            }
        }

        if (!$errors) {
            try {
                $store->prepare(
                    'INSERT INTO users (full_name, username, password_hash, role, email, phone, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, 1)'
                )->execute([
                    $values['full_name'],
                    $values['username'],
                    password_hash($password, PASSWORD_DEFAULT),
                    $values['role'],
                    $values['email'] !== '' ? $values['email'] : null,
                    $values['phone'] !== '' ? $values['phone'] : null,
                ]);

                flash('success', 'Account "' . $values['username'] . '" created as ' . role_label($values['role']) . '.');
                redirect('admin/users.php');
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    $errors['username'] = 'That username is already in use.';
                } else {
                    $errors['general'] = 'Could not create the account. Please try again.';
                }
            }
        }
    } elseif ($action === 'delete' || $action === 'toggle_active') {
        $id = (int)($_POST['id'] ?? 0);

        $stmt = $store->prepare(
            'SELECT id, full_name, username, role, is_active
               FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $target = $stmt->fetch();

        if (!$target) {
            flash('error', 'Account not found.');
            redirect('admin/users.php');
        }

        if ((int)$target['id'] === (int)$currentAdmin['id']) {
            flash('error', $action === 'delete'
                ? 'You cannot delete the account you are currently signed in with.'
                : 'You cannot deactivate the account you are currently signed in with.');
            redirect('admin/users.php');
        }

        if ($action === 'toggle_active') {
            $newActive = (int)$target['is_active'] === 1 ? 0 : 1;

            if ($newActive === 0 && $target['role'] === 'admin') {
                $count = $store->prepare(
                    "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?"
                );
                $count->execute([(int)$target['id']]);
                if ((int)$count->fetchColumn() < 1) {
                    flash('error', 'You cannot deactivate the last active administrator.');
                    redirect('admin/users.php');
                }
            }

            $store->prepare('UPDATE users SET is_active = ? WHERE id = ?')
                  ->execute([$newActive, (int)$target['id']]);

            flash($newActive === 1 ? 'success' : 'warning', $newActive === 1
                ? 'Account "' . $target['username'] . '" activated. They can sign in again.'
                : 'Account "' . $target['username'] . '" deactivated. They can no longer sign in.');
            redirect('admin/users.php');
        }

        // Delete keeps sales history intact: accounts referenced by a sale or a
        // confirmed kiosk order must be deactivated instead of hard-deleted.
        $refs = $store->prepare(
            'SELECT (SELECT COUNT(*) FROM transactions WHERE cashier_id = ?) AS sales,
                    (SELECT COUNT(*) FROM kiosk_orders WHERE confirmed_by = ?) AS kiosk_confirmations'
        );
        $refs->execute([(int)$target['id'], (int)$target['id']]);
        $usage = $refs->fetch();
        $salesCount = (int)($usage['sales'] ?? 0);
        $kioskCount = (int)($usage['kiosk_confirmations'] ?? 0);

        if ($salesCount > 0 || $kioskCount > 0) {
            flash('error', 'Cannot delete "' . $target['username'] . '": the account is referenced by '
                . $salesCount . ' sale(s) and ' . $kioskCount . ' confirmed kiosk order(s). '
                . 'Use Deactivate instead to block sign-in while keeping sales history.');
            redirect('admin/users.php');
        }

        if ($target['role'] === 'admin' && (int)$target['is_active'] === 1) {
            $count = $store->prepare(
                "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?"
            );
            $count->execute([(int)$target['id']]);
            if ((int)$count->fetchColumn() < 1) {
                flash('error', 'You cannot delete the last active administrator.');
                redirect('admin/users.php');
            }
        }

        try {
            $store->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$target['id']]);
            flash('success', 'Account "' . $target['username'] . '" deleted.');
        } catch (PDOException $e) {
            flash('error', 'Could not delete "' . $target['username'] . '". It may still be linked to store records; deactivate it instead.');
        }
        redirect('admin/users.php');
    } else {
        flash('error', 'Unknown action.');
        redirect('admin/users.php');
    }
}

$users = $store->query(
    'SELECT u.id, u.full_name, u.username, u.role, u.email, u.phone, u.is_active,
            u.created_at, u.last_login_at,
            (SELECT COUNT(*) FROM transactions t WHERE t.cashier_id = u.id) AS sale_count,
            (SELECT COUNT(*) FROM kiosk_orders ko WHERE ko.confirmed_by = u.id) AS kiosk_count
       FROM users u
      ORDER BY u.id ASC'
)->fetchAll();

$totalUsers = count($users);
$activeUsers = 0;
$adminUsers = 0;
foreach ($users as $u) {
    if ((int)$u['is_active'] === 1) {
        $activeUsers++;
        if ($u['role'] === 'admin') {
            $adminUsers++;
        }
    }
}

$roleBadges = [
    'admin'   => ['primary', 'Administrator'],
    'manager' => ['info', 'Manager'],
    'cashier' => ['muted', 'Cashier'],
];

$page_title = 'User accounts';
$page_subtitle = 'Create, edit, deactivate or remove employee sign-in accounts.';
$active_nav = 'admin.users';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('admin/db_status.php')) . '">Database status</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Employee accounts</div>
        <div class="stat-value"><?= (int)$totalUsers ?></div>
        <div class="stat-hint">All cashier, manager and admin logins</div>
    </div>
    <div class="stat-card accent-green">
        <div class="stat-label">Active accounts</div>
        <div class="stat-value"><?= (int)$activeUsers ?></div>
        <div class="stat-hint">Currently allowed to sign in</div>
    </div>
    <div class="stat-card accent-blue">
        <div class="stat-label">Active administrators</div>
        <div class="stat-value"><?= (int)$adminUsers ?></div>
        <div class="stat-hint">Accounts that can manage users and database status</div>
    </div>
</div>

<div class="card form-card mt-16">
    <div class="card-header">
        <div>
            <h2>Create account</h2>
            <p>New employees can sign in immediately with the password you set here.</p>
        </div>
    </div>

    <?php if (isset($errors['general'])): ?>
        <div class="alert alert-error" role="alert"><span><?= e($errors['general']) ?></span></div>
    <?php endif; ?>

    <form method="post" action="<?= e(base_url('admin/users.php')) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">

        <div class="form-grid">
            <div class="form-group span-2">
                <label class="form-label" for="full_name">Full name <span class="req">*</span></label>
                <input class="form-control" type="text" id="full_name" name="full_name" maxlength="100"
                       value="<?= e($values['full_name']) ?>" required>
                <?php if (isset($errors['full_name'])): ?><span class="form-error"><?= e($errors['full_name']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="username">Username <span class="req">*</span></label>
                <input class="form-control" type="text" id="username" name="username" maxlength="50"
                       value="<?= e($values['username']) ?>" autocomplete="off" spellcheck="false" required>
                <span class="form-hint">3-50 characters: letters, numbers, dot, dash or underscore.</span>
                <?php if (isset($errors['username'])): ?><span class="form-error"><?= e($errors['username']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="role">Role <span class="req">*</span></label>
                <select class="form-control" id="role" name="role" required>
                    <?php foreach (AUTH_ROLES as $roleOption): ?>
                        <option value="<?= e($roleOption) ?>"<?= $values['role'] === $roleOption ? ' selected' : '' ?>>
                            <?= e(role_label($roleOption)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span class="form-hint">Administrators can manage accounts and view database status.</span>
                <?php if (isset($errors['role'])): ?><span class="form-error"><?= e($errors['role']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="email">Email</label>
                <input class="form-control" type="email" id="email" name="email" maxlength="120"
                       value="<?= e($values['email']) ?>" autocomplete="off">
                <?php if (isset($errors['email'])): ?><span class="form-error"><?= e($errors['email']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="phone">Phone</label>
                <input class="form-control" type="text" id="phone" name="phone" maxlength="20"
                       value="<?= e($values['phone']) ?>" autocomplete="off">
                <?php if (isset($errors['phone'])): ?><span class="form-error"><?= e($errors['phone']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="password">Password <span class="req">*</span></label>
                <input class="form-control" type="password" id="password" name="password"
                       minlength="8" autocomplete="new-password" required>
                <span class="form-hint">At least 8 characters, mixing letters and numbers.</span>
                <?php if (isset($errors['password'])): ?><span class="form-error"><?= e($errors['password']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="password_confirm">Confirm password <span class="req">*</span></label>
                <input class="form-control" type="password" id="password_confirm" name="password_confirm"
                       minlength="8" autocomplete="new-password" required>
                <?php if (isset($errors['password_confirm'])): ?><span class="form-error"><?= e($errors['password_confirm']) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Create account</button>
        </div>
    </form>
</div>

<div class="card mt-16">
    <div class="card-header">
        <div>
            <h2>All accounts</h2>
            <p>Use Edit to update details, role or password. Accounts linked to sales or confirmed kiosk orders cannot be deleted; deactivate them instead to keep the audit trail intact.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th>Employee</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Last sign-in</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $account): ?>
                <?php
                $isSelf = (int)$account['id'] === (int)$currentAdmin['id'];
                $isActive = (int)$account['is_active'] === 1;
                $roleBadge = $roleBadges[$account['role']] ?? ['muted', ucfirst((string)$account['role'])];
                $usageCount = (int)$account['sale_count'] + (int)$account['kiosk_count'];
                ?>
                <tr>
                    <td>
                        <span class="cell-main">
                            <?= e($account['full_name']) ?>
                            <?php if ($isSelf): ?><span class="badge badge-primary">You</span><?php endif; ?>
                        </span>
                        <span class="cell-sub">
                            <?= e($account['email'] ?: ($account['phone'] ?: 'No contact details')) ?>
                            <?php if ($usageCount > 0): ?>
                                · <?= (int)$usageCount ?> sale record<?= $usageCount === 1 ? '' : 's' ?>
                            <?php endif; ?>
                        </span>
                    </td>
                    <td><code><?= e($account['username']) ?></code></td>
                    <td><span class="badge badge-<?= e($roleBadge[0]) ?>"><?= e($roleBadge[1]) ?></span></td>
                    <td>
                        <?php if ($isActive): ?>
                            <span class="badge badge-success">Active</span>
                        <?php else: ?>
                            <span class="badge badge-danger">Deactivated</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?= $account['last_login_at'] ? e(format_dt($account['last_login_at'])) : '<span class="muted">Never</span>' ?>
                    </td>
                    <td>
                        <div class="table-actions">
                            <a class="btn btn-sm btn-secondary" href="<?= e(base_url('admin/user_edit.php?id=' . (int)$account['id'])) ?>">Edit</a>
                            <?php if ($isSelf): ?>
                                <span class="muted">Current account</span>
                            <?php else: ?>
                                <form class="inline-form" method="post" action="<?= e(base_url('admin/users.php')) ?>"
                                      <?= $isActive ? 'data-confirm="' . e('Deactivate account "' . $account['username'] . '"? They will no longer be able to sign in.') . '"' : '' ?>>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                                    <button class="btn btn-sm <?= $isActive ? 'btn-warning' : 'btn-secondary' ?>" type="submit">
                                        <?= $isActive ? 'Deactivate' : 'Activate' ?>
                                    </button>
                                </form>
                                <form class="inline-form" method="post" action="<?= e(base_url('admin/users.php')) ?>"
                                      data-confirm="<?= e('Delete account "' . $account['username'] . '"? This cannot be undone.') ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
