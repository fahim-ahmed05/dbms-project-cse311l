<?php
/**
 * Session and login helpers.
 *
 * Kept simple on purpose:
 *   - the signed-in user is stored in $_SESSION['user']
 *   - roles are checked with has_role() / require_role()
 *   - each login, failed login and logout is written to user_login_logs
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/** All roles that can be assigned to an account. */
const AUTH_ROLES = ['cashier', 'manager', 'admin'];

/** Roles that can manage the store. */
const AUTH_MANAGER_ROLES = ['manager', 'admin'];

/** Roles that work at the counter. */
const AUTH_CASHIER_ROLES = ['cashier'];

/** Returns a message when a new password is too weak, otherwise null. */
function auth_password_problem(string $password): ?string
{
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }
    if (preg_match('/^[A-Za-z]+$/', $password) || preg_match('/^\d+$/', $password)) {
        return 'Password must mix letters and numbers.';
    }

    return null;
}

/** Starting a session. */
function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name('pos_session');
    session_start();
}

/** The signed-in user, or null. */
function current_user(): ?array
{
    $user = $_SESSION['user'] ?? null;

    if (!is_array($user) || empty($user['id'])) {
        return null;
    }

    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Check the role of the signed-in user.
 *
 * @param string|array $roles
 */
function has_role($roles): bool
{
    $user = current_user();
    if ($user === null) {
        return false;
    }

    $roles = is_array($roles) ? $roles : [$roles];

    return in_array((string)$user['role'], $roles, true);
}

function is_manager(): bool
{
    return has_role(AUTH_MANAGER_ROLES);
}

function is_cashier(): bool
{
    return has_role(AUTH_CASHIER_ROLES);
}

/** Label shown in the header, e.g. "Manager". */
function role_label(?string $role = null): string
{
    $role = $role ?? (string)(current_user()['role'] ?? '');
    $labels = ['admin' => 'Administrator', 'manager' => 'Manager', 'cashier' => 'Cashier'];

    return $labels[$role] ?? ucfirst($role);
}

/** Save the user in the session after a successful login. */
function auth_login(array $user): void
{
    $_SESSION['user'] = [
        'id'        => (int)$user['id'],
        'full_name' => (string)$user['full_name'],
        'username'  => (string)$user['username'],
        'role'      => (string)$user['role'],
    ];
}

/** Remove the user from the session. */
function auth_logout(): void
{
    $_SESSION = [];
}

/**
 * Write one login event to the log database.
 */
function auth_record_event(string $eventType, string $username, ?int $userId = null): void
{
    $sql = "INSERT INTO user_login_logs (user_id, username, event_type, ip_address, user_agent)
            VALUES ("
            . ($userId === null ? 'NULL' : (int)$userId) . ", "
            . db_escape_logs($username === '' ? 'unknown' : $username) . ", "
            . db_escape_logs($eventType) . ", "
            . db_escape_logs((string)($_SERVER['REMOTE_ADDR'] ?? '')) . ", "
            . db_escape_logs((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) . ")";

    mysqli_query(db_logs(), $sql);
}

/**
 * Check a username and password against the users table.
 *
 * @return array{ok:bool,user:?array,error:?string}
 */
function auth_attempt(string $username, string $password): array
{
    $username = trim($username);

    if ($username === '' || $password === '') {
        return ['ok' => false, 'user' => null, 'error' => 'Enter both your username and password.'];
    }

    $row = db_row(
        'SELECT id, full_name, username, password_hash, role, is_active
           FROM users
          WHERE username = ' . db_escape($username) . ' LIMIT 1'
    );

    if ($row !== null && password_verify($password, (string)$row['password_hash'])) {
        if ((int)$row['is_active'] !== 1) {
            auth_record_event('failed_login', $username, (int)$row['id']);

            return ['ok' => false, 'user' => null, 'error' => 'This account has been deactivated. Contact an administrator.'];
        }

        db_query('UPDATE users SET last_login_at = NOW() WHERE id = ' . (int)$row['id']);

        $user = [
            'id'        => (int)$row['id'],
            'full_name' => (string)$row['full_name'],
            'username'  => (string)$row['username'],
            'role'      => (string)$row['role'],
        ];

        auth_record_event('login', $user['username'], $user['id']);
        auth_login($user);

        return ['ok' => true, 'user' => $user, 'error' => null];
    }

    auth_record_event('failed_login', $username, null);

    return ['ok' => false, 'user' => null, 'error' => 'Invalid username or password.'];
}

/** Send signed-out visitors to the login page. */
function require_login(): void
{
    if (!is_logged_in()) {
        flash('warning', 'Please sign in to continue.');
        redirect('login.php');
    }
}

/** Show a 403 page and stop. */
function deny_access(): void
{
    http_response_code(403);

    $page_title = 'Access denied';
    $active_nav = '';
    $page_subtitle = '';

    require BASE_PATH . '/includes/layout/header.php';
    echo '<div class="card empty-state">'
       . '<div class="empty-icon">403</div>'
       . '<h2>You do not have permission to view this page</h2>'
       . '<p>Your account role does not allow access to this area.</p>'
       . '<a class="btn btn-primary" href="' . e(base_url('index.php')) . '">Back to dashboard</a>'
       . '</div>';
    require BASE_PATH . '/includes/layout/footer.php';
    exit;
}

/**
 * Require a signed-in user with one of the given roles.
 *
 * @param string|array $roles
 */
function require_role($roles): array
{
    require_login();

    if (!has_role($roles)) {
        deny_access();
    }

    return current_user() ?? [];
}
