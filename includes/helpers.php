<?php
/**
 * Shared helper functions (configuration, URLs, escaping, flash messages).
 *
 * Owned by Jubaer Alam (shared layout / styling / documentation).
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Load and cache config/config.php.
 */
function app_config(): array
{
    static $config = null;

    if ($config === null) {
        $path = BASE_PATH . '/config/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            echo '<!doctype html><meta charset="utf-8"><title>Setup required</title>'
               . '<div style="font-family:system-ui,sans-serif;max-width:640px;margin:60px auto;padding:24px;border:1px solid #ddd;border-radius:12px">'
               . '<h1>Configuration missing</h1>'
               . '<p>Copy <code>config/config.example.php</code> to <code>config/config.php</code> '
               . 'and fill in your local database credentials.</p>'
               . '<p><code>config.php</code> is gitignored and must never be committed.</p></div>';
            exit;
        }
        $loaded = require $path;
        if (!is_array($loaded)) {
            http_response_code(500);
            exit('config/config.php must return an array.');
        }
        $config = $loaded;
    }

    return $config;
}

/**
 * Build an application URL from a path relative to the project root.
 */
function base_url(string $path = ''): string
{
    $config = app_config();
    $base = rtrim((string)($config['base_url'] ?? ''), '/');
    if ($base === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
        $base = $scheme . '://' . $host . $dir;
    }
    return $base . '/' . ltrim($path, '/');
}

/**
 * URL for a static asset, with a cache-busting file modification time.
 */
function asset(string $path): string
{
    $url = base_url($path);
    $file = BASE_PATH . '/' . ltrim($path, '/');
    if (is_file($file)) {
        $url .= '?v=' . filemtime($file);
    }
    return $url;
}

/**
 * Redirect to an application path (or absolute URL) and stop.
 */
function redirect(string $path): void
{
    if (preg_match('~^https?://~i', $path)) {
        header('Location: ' . $path);
    } else {
        header('Location: ' . base_url($path));
    }
    exit;
}

/**
 * HTML-escape a value for safe output.
 */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Format a money amount for display.
 */
function money($amount): string
{
    return '৳' . number_format((float)$amount, 2);
}

/**
 * Format a datetime string for display.
 */
function format_dt(?string $value, bool $withSeconds = false): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return (string)$value;
    }
    return date($withSeconds ? 'Y-m-d H:i:s' : 'Y-m-d H:i', $ts);
}

/**
 * Queue a one-time flash message (type: success|error|warning|info).
 */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * Fetch and clear queued flash messages.
 */
function get_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/**
 * Merge current GET parameters with overrides, dropping empty values.
 */
function current_query(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        }
    }
    return http_build_query($params);
}

/**
 * Trim a POST/GET string value safely.
 */
function input_string(array $source, string $key): string
{
    $value = $source[$key] ?? '';
    return is_scalar($value) ? trim((string)$value) : '';
}

/**
 * Validate a YYYY-MM-DD date string.
 */
function valid_date(?string $value): bool
{
    if ($value === null || $value === '') {
        return false;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    return $dt !== false && $dt->format('Y-m-d') === $value;
}

/**
 * Render a short human label for an audit change type.
 */
function change_type_label(string $type): string
{
    $labels = [
        'sale'              => 'Sale',
        'void'              => 'Void',
        'restock'           => 'Restock',
        'manual_adjustment' => 'Manual adjustment',
        'wastage'           => 'Wastage',
    ];
    return $labels[$type] ?? ucfirst(str_replace('_', ' ', $type));
}
