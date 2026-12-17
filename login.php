<?php
/**
 * Employee login page.
 *
 * Uses auth_attempt() from includes/auth.php, which:
 *   - rate-limits failed attempts per username + IP (user_login_logs)
 *   - rehashes the password when PHP's default algorithm changes
 *   - stamps users.last_login_at
 *   - writes a `login` / `failed_login` row to pos_analytics_logs_db
 *   - never reveals whether a username exists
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

        try {
            $result = auth_attempt($username, $password);

            if ($result['ok']) {
                $name = (string)($result['user']['full_name'] ?? $username);
                flash('success', 'Welcome back, ' . $name . '.');
                redirect('index.php');
            }

            $error = (string)$result['error'];

            if (($result['retry_after'] ?? 0) > 0) {
                header('Retry-After: ' . (int)$result['retry_after']);
            }
        } catch (Throwable $e) {
            $error = 'Sign-in is temporarily unavailable. Check config/config.php and make sure '
                   . 'both SQL schemas are imported.';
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
                       value="<?= e($username) ?>" maxlength="50" required autofocus
                       autocomplete="username" spellcheck="false">
            </div>

            <div class="form-group">
                <label class="form-label" for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password"
                       required autocomplete="current-password">
            </div>

            <button class="btn btn-primary btn-block" type="submit">Sign in</button>
        </form>

        <div class="auth-kiosk">
            <span class="auth-kiosk-label">Customer self-service</span>
            <a class="btn btn-secondary btn-block" href="<?= e(base_url('kiosk.php')) ?>" target="_blank" rel="noopener">
                Launch customer kiosk
            </a>
            <p class="auth-kiosk-hint">No employee sign-in required — opens in a new tab.</p>
        </div>

        <div class="auth-demo">
            <strong>Demo accounts</strong> (password <code>admin123</code>):<br>
            <code>admin</code> · <code>manager1</code> · <code>cashier1</code>
        </div>
    </section>
</div>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
