<?php
/**
 * Administrator — edit an employee account.
 *
 * Owner: Fahim Ahmed (authentication and role-based access).
 *
 * Administrators can update an account's name, username, role, contact
 * details, active status and optionally set a new password. Password hashes
 * are never displayed. The signed-in account cannot remove its own admin role,
 * and the last active administrator is always protected.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['admin']);

$currentAdmin = current_user();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$account = db_row(
    'SELECT id, full_name, username, role, email, phone, is_active
       FROM users WHERE id = ' . $id . ' LIMIT 1'
);

if ($account === null) {
    flash('error', 'Account not found.');
    redirect('admin/users.php');
}

$isSelf = (int)$account['id'] === (int)$currentAdmin['id'];
$errors = [];

$values = [
    'full_name' => (string)$account['full_name'],
    'username'  => (string)$account['username'],
    'role'      => (string)$account['role'],
    'email'     => (string)($account['email'] ?? ''),
    'phone'     => (string)($account['phone'] ?? ''),
    'is_active' => (int)$account['is_active'],
];

if (is_post()) {
    $values['full_name'] = input_string($_POST, 'full_name');
    $values['username']  = input_string($_POST, 'username');
    $values['role']      = input_string($_POST, 'role');
    $values['email']     = input_string($_POST, 'email');
    $values['phone']     = input_string($_POST, 'phone');
    $values['is_active'] = $isSelf ? 1 : (isset($_POST['is_active']) ? 1 : 0);

    $password        = (string)($_POST['password'] ?? '');
    $passwordConfirm = (string)($_POST['password_confirm'] ?? '');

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

    if ($isSelf && $values['role'] !== 'admin') {
        $errors['role'] = 'You cannot remove your own administrator role.';
    }
    if ($isSelf && $values['is_active'] !== 1) {
        $errors['is_active'] = 'You cannot deactivate the account you are currently signed in with.';
    }

    if ($password !== '' || $passwordConfirm !== '') {
        if ($password === '') {
            $errors['password'] = 'Enter a new password or leave both password fields blank.';
        } elseif (($problem = auth_password_problem($password)) !== null) {
            $errors['password'] = $problem;
        }
        if ($passwordConfirm !== $password) {
            $errors['password_confirm'] = 'Passwords do not match.';
        }
    }

    if (!isset($errors['username'])) {
        $taken = (int)db_value(
            'SELECT COUNT(*) FROM users WHERE username = ' . db_escape($values['username'])
            . ' AND id <> ' . (int)$account['id']
        );
        if ($taken > 0) {
            $errors['username'] = 'That username is already in use.';
        }
    }

    $wasActiveAdmin = $account['role'] === 'admin' && (int)$account['is_active'] === 1;
    $willBeActiveAdmin = $values['role'] === 'admin' && $values['is_active'] === 1;
    if (!$errors && $wasActiveAdmin && !$willBeActiveAdmin) {
        $others = (int)db_value(
            "SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> " . (int)$account['id']
        );
        if ($others < 1) {
            $errors['general'] = 'You cannot deactivate or demote the last active administrator.';
        }
    }

    if (!$errors) {
        $sql = 'UPDATE users SET
                    full_name = ' . db_escape($values['full_name']) . ',
                    username = ' . db_escape($values['username']) . ',
                    role = ' . db_escape($values['role']) . ',
                    email = ' . ($values['email'] !== '' ? db_escape($values['email']) : 'NULL') . ',
                    phone = ' . ($values['phone'] !== '' ? db_escape($values['phone']) : 'NULL') . ',
                    is_active = ' . (int)$values['is_active'];

        if ($password !== '') {
            $sql .= ', password_hash = ' . db_escape(password_hash($password, PASSWORD_DEFAULT));
        }

        $sql .= ' WHERE id = ' . (int)$account['id'];

        db_query($sql);

        if ($isSelf) {
            $_SESSION['user']['full_name'] = $values['full_name'];
            $_SESSION['user']['username']  = $values['username'];
            $_SESSION['user']['role']      = $values['role'];
        }

        flash('success', 'Account "' . $values['username'] . '" updated.');
        redirect('admin/users.php');
    }
}

$page_title = 'Edit user account';
$page_subtitle = 'Update account details, role, status or reset the password.';
$active_nav = 'admin.users';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('admin/users.php')) . '">← Back to user accounts</a>';
require __DIR__ . '/../includes/layout/header.php';
?>
<div class="card form-card">
    <?php if (isset($errors['general'])): ?>
        <div class="alert alert-error" role="alert"><span><?= e($errors['general']) ?></span></div>
    <?php endif; ?>

    <form method="post" action="<?= e(base_url('admin/user_edit.php?id=' . (int)$account['id'])) ?>" novalidate>
        <input type="hidden" name="id" value="<?= (int)$account['id'] ?>">

        <div class="form-section-title">Account details</div>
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
                <span class="form-hint">Administrators can manage employee accounts.</span>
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
            <div class="form-group span-2">
                <label class="checkbox-row">
                    <input type="checkbox" name="is_active" value="1"<?= (int)$values['is_active'] === 1 ? ' checked' : '' ?><?= $isSelf ? ' disabled' : '' ?>>
                    <span>Account is active (can sign in)</span>
                </label>
                <?php if ($isSelf): ?>
                    <span class="form-hint">You cannot deactivate the account you are currently signed in with.</span>
                <?php endif; ?>
                <?php if (isset($errors['is_active'])): ?><span class="form-error"><?= e($errors['is_active']) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-section-title">Reset password (optional)</div>
        <div class="form-grid">
            <div class="form-group">
                <label class="form-label" for="password">New password</label>
                <input class="form-control" type="password" id="password" name="password"
                       minlength="8" autocomplete="new-password">
                <span class="form-hint">Leave blank to keep the current password. At least 8 characters, mixing letters and numbers.</span>
                <?php if (isset($errors['password'])): ?><span class="form-error"><?= e($errors['password']) ?></span><?php endif; ?>
            </div>
            <div class="form-group">
                <label class="form-label" for="password_confirm">Confirm new password</label>
                <input class="form-control" type="password" id="password_confirm" name="password_confirm"
                       minlength="8" autocomplete="new-password">
                <?php if (isset($errors['password_confirm'])): ?><span class="form-error"><?= e($errors['password_confirm']) ?></span><?php endif; ?>
            </div>
        </div>

        <div class="form-actions">
            <button class="btn btn-primary" type="submit">Save changes</button>
            <a class="btn btn-secondary" href="<?= e(base_url('admin/users.php')) ?>">Cancel</a>
        </div>
    </form>
</div>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
