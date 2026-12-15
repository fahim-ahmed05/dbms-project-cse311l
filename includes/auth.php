<?php
/**
 * Session, authentication, CSRF and role helpers.
 *
 * NOTE: authentication/session ownership is Fahim Ahmed's per AGENTS.md.
 * This baseline keeps the helper names small and predictable so Fahim's final
 * version can replace it without touching Jubaer's pages:
 *
 *   current_user(): ?array
 *   has_role(string|array $roles): bool
 *   require_login(): void
 *   require_role(string|array $roles): void
 *   csrf_token(): string
 *   csrf_field(): string
 *   require_csrf(): void
 */

function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('pos_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

/**
 * The signed-in employee stored in the session, or null.
 */
function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Check whether the signed-in user has one of the given roles.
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
    return in_array($user['role'], $roles, true);
}

/**
 * Store the authenticated user in a fresh session id.
 */
function auth_login(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id'        => (int)$user['id'],
        'full_name' => (string)$user['full_name'],
        'username'  => (string)$user['username'],
        'role'      => (string)$user['role'],
    ];
    $_SESSION['login_time'] = time();
}

/**
 * Clear all authenticated state and rotate the session id. The session stays
 * alive (empty) so the logout page can queue a one-time flash message.
 */
function auth_logout(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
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
}

/**
 * Render a styled 403 page and stop.
 */
function deny_access(): void
{
    http_response_code(403);
    $page_title = 'Access denied';
    $active_nav = '';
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
 * on every protected page (AGENTS.md §5 rule 7).
 *
 * @param string|array $roles
 */
function require_role($roles): void
{
    require_login();
    if (!has_role($roles)) {
        deny_access();
    }
}

/**
 * Per-session CSRF token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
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
    $sent = $_POST['csrf_token'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';
    return is_string($sent) && $known !== '' && hash_equals($known, $sent);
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
 * Best-effort client IP for login audit logs.
 */
function client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/**
 * Best-effort browser user agent for login audit logs.
 */
function client_user_agent(): string
{
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    return function_exists('mb_substr') ? mb_substr($ua, 0, 255) : substr($ua, 0, 255);
}
