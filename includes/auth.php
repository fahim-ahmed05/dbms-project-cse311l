<?php
/**
 * Session, authentication, brute-force protection, CSRF and role helpers.
 *
 * Owner: Fahim Ahmed (AGENTS.md §7 items 1–2).
 *
 * Public helper names are deliberately stable so the inventory, report and
 * audit pages do not have to change when this file evolves:
 *
 *   current_user(): ?array          is_logged_in(): bool
 *   has_role(string|array): bool    require_login(): void
 *   require_role(string|array)      deny_access(): void
 *   csrf_token(): string            csrf_field(): string
 *   verify_csrf(): bool             require_csrf(): void
 *   auth_login(array): void         auth_logout(): void
 *   client_ip(): string             client_user_agent(): string
 *
 * New in the final version:
 *   auth_attempt(string $username, string $password): array
 *   auth_record_event(string $eventType, string $username, ?int $userId): void
 *   auth_check_timeout(): void
 *   auth_password_problem(string $password): ?string
 *
 * Every login / failed login / logout is written to
 * pos_analytics_logs_db.user_login_logs (the audit database).
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/** Roles that may administer the store. */
const AUTH_MANAGER_ROLES = ['manager', 'admin'];

/** Roles that may work the counter. */
const AUTH_CASHIER_ROLES = ['cashier'];

/** Allowed values for users.role (mirrors the schema ENUM). */
const AUTH_ROLES = ['cashier', 'manager', 'admin'];

/** Session key holding the authenticated employee. */
const AUTH_SESSION_KEY = 'user';

/**
 * Per-request settings for the auth layer, read from config.php when present.
 *
 * @return array{idle_timeout:int,absolute_timeout:int,max_attempts:int,lockout_seconds:int}
 */
function auth_settings(): array
{
    static $settings = null;

    if ($settings !== null) {
        return $settings;
    }

    $config = function_exists('app_config') ? app_config() : [];

    $int = static function ($value, int $default, int $min): int {
        $parsed = is_numeric($value) ? (int)$value : 0;
        return $parsed >= $min ? $parsed : $default;
    };

    $settings = [
        // Signed-in users are signed out after this many idle seconds.
        'idle_timeout'     => $int($config['session_idle_timeout'] ?? null, 1800, 60),
        // Hard cap on one session, regardless of activity.
        'absolute_timeout' => $int($config['session_absolute_timeout'] ?? null, 28800, 300),
        // Failed sign-ins allowed per username+IP inside the window.
        'max_attempts'     => $int($config['login_max_attempts'] ?? null, 5, 1),
        'lockout_seconds'  => $int($config['login_lockout_seconds'] ?? null, 900, 30),
    ];

    return $settings;
}

/**
 * Start (or resume) the application session with hardened cookie settings.
 */
function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // Refuse attacker-chosen session ids and drop abandoned ones quickly.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)max(
        auth_settings()['absolute_timeout'],
        (int)ini_get('session.gc_maxlifetime')
    ));

    session_name('pos_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * The signed-in employee stored in the session, or null.
 *
 * Structure: id, full_name, username, role.
 */
function current_user(): ?array
{
    $user = $_SESSION[AUTH_SESSION_KEY] ?? null;

    if (!is_array($user) || empty($user['id']) || empty($user['role'])) {
        return null;
    }

    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Check whether the signed-in user has one of the given roles.
 *
 * @param string|array<int,string> $roles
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

/**
 * Convenience predicates used by the navigation and dashboard.
 */
function is_manager(): bool
{
    return has_role(AUTH_MANAGER_ROLES);
}

function is_cashier(): bool
{
    return has_role(AUTH_CASHIER_ROLES);
}

/** Human-readable role label. */
function role_label(?string $role = null): string
{
    $role = $role ?? (string)(current_user()['role'] ?? '');
    $labels = ['admin' => 'Administrator', 'manager' => 'Manager', 'cashier' => 'Cashier'];

    return $labels[$role] ?? ucfirst(str_replace('_', ' ', $role));
}

/**
 * Store the authenticated user in a fresh session id (prevents fixation) and
 * rotate the CSRF token so a pre-login token cannot be reused.
 */
function auth_login(array $user): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    $_SESSION[AUTH_SESSION_KEY] = [
        'id'        => (int)$user['id'],
        'full_name' => (string)$user['full_name'],
        'username'  => (string)$user['username'],
        'role'      => (string)$user['role'],
    ];
    $_SESSION['login_time']      = time();
    $_SESSION['last_activity']   = time();
    $_SESSION['user_agent_hash'] = hash('sha256', client_user_agent());
    unset($_SESSION['csrf_token']);
}

/**
 * Clear authenticated state and rotate the session id. The (empty) session is
 * kept alive so logout can queue a one-time flash message.
 */
function auth_logout(): void
{
    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/**
 * Why is this session no longer valid? null when it is still good.
 */
function auth_session_problem(): ?string
{
    if (!is_logged_in()) {
        return 'signed_out';
    }

    $settings = auth_settings();
    $now = time();

    $idleSince = (int)($_SESSION['last_activity'] ?? 0);
    if ($idleSince > 0 && ($now - $idleSince) > $settings['idle_timeout']) {
        return 'idle';
    }

    $startedAt = (int)($_SESSION['login_time'] ?? 0);
    if ($startedAt > 0 && ($now - $startedAt) > $settings['absolute_timeout']) {
        return 'expired';
    }

    // A stolen cookie replayed from another browser is invalidated.
    $agentHash = (string)($_SESSION['user_agent_hash'] ?? '');
    if ($agentHash !== '' && !hash_equals($agentHash, hash('sha256', client_user_agent()))) {
        return 'agent_changed';
    }

    return null;
}

/**
 * Enforce the timeout rules. Called once per request from bootstrap.php, so a
 * page that forgets to call require_login() still cannot use a dead session.
 */
function auth_check_timeout(): void
{
    if (!is_logged_in()) {
        return;
    }

    $problem = auth_session_problem();
    if ($problem === null) {
        $_SESSION['last_activity'] = time();
        return;
    }

    $user = current_user();
    if ($user !== null && $problem !== 'signed_out') {
        // Best-effort audit trail for expired sessions.
        auth_record_event('logout', (string)$user['username'], (int)$user['id']);
    }

    auth_logout();

    $messages = [
        'idle'          => 'You were signed out after a period of inactivity. Please sign in again.',
        'expired'       => 'Your session reached its maximum length. Please sign in again.',
        'agent_changed' => 'Your session could not be verified. Please sign in again.',
    ];
    flash('warning', $messages[$problem] ?? 'Please sign in to continue.');
}

/**
 * Append a login/security event to the audit database. Never throws: logging
 * must not block authentication.
 */
function auth_record_event(string $eventType, string $username, ?int $userId = null): void
{
    if (!in_array($eventType, ['login', 'failed_login', 'logout'], true)) {
        return;
    }

    try {
        db_logs()->prepare(
            'INSERT INTO user_login_logs (user_id, username, event_type, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            mb_substr($username !== '' ? $username : 'unknown', 0, 50),
            $eventType,
            client_ip(),
            client_user_agent(),
        ]);
    } catch (Throwable $ignored) {
        // Audit logging must never block the login response.
    }
}

/**
 * How many failed sign-ins this username / IP pair already has inside the
 * lockout window, and when the window ends.
 *
 * @return array{locked:bool,attempts:int,retry_after:int}
 */
function auth_lockout_state(string $username): array
{
    $settings = auth_settings();
    $windowStart = date('Y-m-d H:i:s', time() - $settings['lockout_seconds']);

    try {
        $stmt = db_logs()->prepare(
            "SELECT COUNT(*) AS attempts,
                    COALESCE(UNIX_TIMESTAMP(MAX(event_at)), 0) AS last_at
               FROM user_login_logs
              WHERE event_type = 'failed_login'
                AND event_at >= ?
                AND username = ?
                AND ip_address = ?"
        );
        $stmt->execute([$windowStart, $username, client_ip()]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        // If the audit database is unreachable, fail open for usability and
        // let the connection error surface on the actual sign-in attempt.
        return ['locked' => false, 'attempts' => 0, 'retry_after' => 0];
    }

    $attempts = (int)($row['attempts'] ?? 0);
    $lastAt = (int)($row['last_at'] ?? 0);
    $retryAfter = $lastAt > 0
        ? max(0, ($lastAt + $settings['lockout_seconds']) - time())
        : 0;

    return [
        'locked'      => $attempts >= $settings['max_attempts'],
        'attempts'    => $attempts,
        'retry_after' => $retryAfter,
    ];
}

/**
 * Validate password strength for account creation / reset flows.
 */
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

/**
 * Authenticate one sign-in attempt and write the audit row.
 *
 * @return array{ok:bool,user:?array,error:?string,retry_after:int}
 */
function auth_attempt(string $username, string $password): array
{
    $username = mb_substr(trim($username), 0, 50);

    if ($username === '' || $password === '') {
        return [
            'ok' => false, 'user' => null,
            'error' => 'Enter both your username and password.', 'retry_after' => 0,
        ];
    }

    $lockout = auth_lockout_state($username);
    if ($lockout['locked']) {
        $minutes = max(1, (int)ceil($lockout['retry_after'] / 60));
        return [
            'ok' => false, 'user' => null,
            'error' => 'Too many failed sign-in attempts. Try again in about ' . $minutes . ' minute(s).',
            'retry_after' => $lockout['retry_after'],
        ];
    }

    $store = db_store();

    $stmt = $store->prepare(
        'SELECT id, full_name, username, password_hash, role, is_active
           FROM users
          WHERE username = ?
          LIMIT 1'
    );
    $stmt->execute([$username]);
    $found = $stmt->fetch();

    // Always run the hash check so a missing username and a wrong password
    // take the same amount of time.
    $storedHash = $found !== false
        ? (string)$found['password_hash']
        : '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    $passwordOk = password_verify($password, $storedHash);

    if ($found !== false && $passwordOk && (int)$found['is_active'] === 1) {
        if (password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
            $store->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                  ->execute([password_hash($password, PASSWORD_DEFAULT), (int)$found['id']]);
        }

        $store->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')
              ->execute([(int)$found['id']]);

        auth_record_event('login', (string)$found['username'], (int)$found['id']);

        $user = [
            'id'        => (int)$found['id'],
            'full_name' => (string)$found['full_name'],
            'username'  => (string)$found['username'],
            'role'      => (string)$found['role'],
        ];

        auth_login($user);

        return ['ok' => true, 'user' => $user, 'error' => null, 'retry_after' => 0];
    }

    // Failed: log it without revealing whether the username exists.
    auth_record_event(
        'failed_login',
        $username,
        ($found !== false && $passwordOk) ? (int)$found['id'] : null
    );

    $error = ($found !== false && $passwordOk && (int)$found['is_active'] !== 1)
        ? 'This account has been deactivated. Contact an administrator.'
        : 'Invalid username or password.';

    // Tell the user how many letters are left before the lockout bites.
    $remaining = max(0, auth_settings()['max_attempts'] - ($lockout['attempts'] + 1));
    if ($remaining > 0 && $remaining <= 2) {
        $error .= ' ' . $remaining . ' attempt' . ($remaining === 1 ? '' : 's') . ' left before a temporary lock.';
    }

    return ['ok' => false, 'user' => null, 'error' => $error, 'retry_after' => 0];
}

/**
 * Require any signed-in employee.
 */
function require_login(): void
{
    if (!is_logged_in()) {
        flash('warning', 'Please sign in to continue.');
        redirect('login.php');
    }

    // Idle/absolute timeouts are enforced by bootstrap.php; re-check here so a
    // page included in isolation still behaves.
    if (auth_session_problem() !== null) {
        auth_check_timeout();
        redirect('login.php');
    }
}

/**
 * Render a styled 403 page and stop.
 */
function deny_access(): void
{
    http_response_code(403);

    $page_title = 'Access denied';
    $active_nav = '';
    $page_subtitle = '';
    $page_actions = '';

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
 * Require a signed-in user with one of the listed roles. Enforced server-side
 * on every protected page (AGENTS.md §5 rule 7). Returns the user array.
 *
 * @param string|array<int,string> $roles
 */
function require_role($roles): array
{
    require_login();

    if (!has_role($roles)) {
        deny_access();
    }

    return current_user() ?? [];
}

/**
 * Per-session CSRF token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): bool
{
    $sent  = $_POST['csrf_token'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';

    return is_string($sent)
        && is_string($known)
        && $known !== ''
        && hash_equals($known, $sent);
}

/**
 * Abort the request if a POST did not carry a valid CSRF token.
 */
function require_csrf(): void
{
    if (!verify_csrf()) {
        http_response_code(400);
        flash('error', 'Security token expired. Please try again.');
        redirect($_SERVER['HTTP_REFERER'] ?? 'index.php');
    }
}

/**
 * Best-effort client IP for audit logs.
 */
function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Best-effort browser user agent for audit logs.
 */
function client_user_agent(): string
{
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');

    return function_exists('mb_substr') ? mb_substr($ua, 0, 255) : substr($ua, 0, 255);
}
