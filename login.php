<?php
/**
 * Employee login page.
 *
 * Successful and failed attempts are recorded in
 * pos_analytics_logs_db.user_login_logs (audit logging).
 */

require_once __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    redirect('index.php');
}

$username = '';
$error = '';

if (is_post()) {
    if (!verify_csrf()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $username = input_string($_POST, 'username');
        $password = (string)($_POST['password'] ?? '');

        if ($username === '' || $password === '') {
            $error = 'Enter both your username and password.';
        } else {
            try {
                $store = db_store();
                $logs = db_logs();

                $stmt = $store->prepare(
                    'SELECT id, full_name, username, password_hash, role, is_active
                       FROM users
                      WHERE username = ?
                      LIMIT 1'
                );
                $stmt->execute([$username]);
                $user = $stmt->fetch();

                $passwordOk = $user !== false && password_verify($password, $user['password_hash']);

                if ($passwordOk && (int)$user['is_active'] === 1) {
                    // Keep the hash fresh if PHP's default algorithm changes.
                    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                        $rehash = $store->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
                        $rehash->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
                    }

                    $store->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')
                          ->execute([$user['id']]);

                    $logs->prepare(
                        'INSERT INTO user_login_logs (user_id, username, event_type, ip_address, user_agent)
                         VALUES (?, ?, ?, ?, ?)'
                    )->execute([
                        $user['id'],
                        $user['username'],
                        'login',
                        client_ip(),
                        client_user_agent(),
                    ]);

                    auth_login($user);
                    flash('success', 'Welcome back, ' . $user['full_name'] . '.');
                    redirect('index.php');
                }

                // Failed attempt: log it, but never reveal whether the username exists.
                try {
                    $logs->prepare(
                        'INSERT INTO user_login_logs (user_id, username, event_type, ip_address, user_agent)
                         VALUES (?, ?, ?, ?, ?)'
                    )->execute([
                        $user !== false ? $user['id'] : null,
                        substr($username, 0, 50),
                        'failed_login',
                        client_ip(),
                        client_user_agent(),
                    ]);
                } catch (Throwable $ignored) {
                    // Logging must never block the login response.
                }

                $error = $user !== false && !(int)$user['is_active']
                    ? 'This account has been deactivated. Contact an administrator.'
                    : 'Invalid username or password.';
            } catch (Throwable $e) {
                $error = 'Database connection failed. Check config/config.php and make sure the SQL files are imported.';
            }
        }
    }
}

$page_title = 'Sign in';
require __DIR__ . '/includes/layout/header.php';
?>
<div class="auth-card">
    <section class="auth-hero">
        <div>
            <span class="brand-mark">POS</span>
            <h1>Inventory &amp; Point of Sale</h1>
            <p>Counter sales, self-service kiosk orders, stock control and audit-ready reporting — in one place.</p>
        </div>
        <ul class="auth-features">
            <li>Cashier POS terminal &amp; kiosk order queue</li>
            <li>Inventory, suppliers &amp; low-stock reorder alerts</li>
            <li>Stock audit trail, login activity &amp; sales reports</li>
        </ul>
        <div class="auth-hero-foot">CSE311.6L — Database Systems Lab · Group 06</div>
    </section>

    <section class="auth-form-panel">
        <h2>Employee sign in</h2>
        <p>Use your store account to access the workspace for your role.</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-error" role="alert"><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="post" action="<?= e(base_url('login.php')) ?>" autocomplete="on">
            <?= csrf_field() ?>

            <div class="form-group">
                <label class="form-label" for="username">Username</label>
                <input class="form-control" type="text" id="username" name="username"
                       value="<?= e($username) ?>" maxlength="50" required autofocus autocomplete="username">
            </div>

            <div class="form-group">
                <label class="form-label" for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password"
                       required autocomplete="current-password">
            </div>

            <button class="btn btn-primary btn-block" type="submit">Sign in</button>
        </form>

        <div class="auth-demo">
            <strong>Demo accounts</strong> (password <code>admin123</code>):<br>
            <code>admin</code> · <code>manager1</code> · <code>cashier1</code>
        </div>
    </section>
</div>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
