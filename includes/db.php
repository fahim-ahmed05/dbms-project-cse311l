<?php
/**
 * Database connection helpers (mysqli).
 *
 * Two databases live on the same MySQL/MariaDB server:
 *   pos_store_db           - products, users, kiosk orders, sales
 *   pos_analytics_logs_db  - stock audit log, login log, saved daily report
 *
 * The application keeps one connection per database. Values that come from
 * the browser are cleaned with mysqli_real_escape_string() before they are
 * put into a query string.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/**
 * Settings from config/config.php, read once per request.
 */
function db_config(): array
{
    static $settings = null;

    if ($settings === null) {
        $config = app_config();

        $settings = [
            'host'  => (string)($config['db_host'] ?? '127.0.0.1'),
            'port'  => (int)($config['db_port'] ?? 3306),
            'user'  => (string)($config['db_user'] ?? 'root'),
            'pass'  => (string)($config['db_pass'] ?? ''),
            'store' => (string)($config['db_store'] ?? 'pos_store_db'),
            'logs'  => (string)($config['db_logs'] ?? 'pos_analytics_logs_db'),
        ];
    }

    return $settings;
}

/**
 * Open (once) and return the connection for one database.
 *
 * @param string $role 'store' or 'logs'
 */
function db_connect(string $role = 'store')
{
    static $links = [];

    if (isset($links[$role])) {
        return $links[$role];
    }

    $settings = db_config();

    if (!isset($settings[$role])) {
        die('Unknown database: ' . $role);
    }

    $link = mysqli_connect(
        $settings['host'],
        $settings['user'],
        $settings['pass'],
        $settings[$role],
        (int)$settings['port']
    );

    if (!$link) {
        die('Could not connect to the database. Check config/config.php and make sure MySQL is running.');
    }

    mysqli_set_charset($link, 'utf8mb4');

    // On a shared hosting setup PHP and MySQL can be in different time zones.
    // We use PHP dates (expires_at) and SQL NOW() together, so match the
    // session time zone to PHP's clock.
    mysqli_query($link, "SET time_zone = '" . date('P') . "'");

    $links[$role] = $link;

    return $link;
}

function db_store()
{
    return db_connect('store');
}

function db_logs()
{
    return db_connect('logs');
}

/**
 * Run a query and stop with a readable error if it fails.
 *
 * @return mysqli_result|bool
 */
function db_query(string $sql, string $role = 'store')
{
    $result = mysqli_query(db_connect($role), $sql);

    if ($result === false) {
        die('Database query failed: ' . mysqli_error(db_connect($role)));
    }

    return $result;
}

/**
 * Run an INSERT and return the new id.
 */
function db_insert(string $sql, string $role = 'store'): int
{
    db_query($sql, $role);

    return (int)mysqli_insert_id(db_connect($role));
}

/**
 * All rows of a query as an array.
 */
function db_rows(string $sql, string $role = 'store'): array
{
    $result = db_query($sql, $role);
    $rows = [];

    while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
        $rows[] = $row;
    }

    mysqli_free_result($result);

    return $rows;
}

/**
 * First row of a query, or null when there is none.
 */
function db_row(string $sql, string $role = 'store'): ?array
{
    $result = db_query($sql, $role);
    $row = mysqli_fetch_array($result, MYSQLI_ASSOC);
    mysqli_free_result($result);

    if (!$row) {
        return null;
    }

    // mysqli returns strings; make integer columns usable as integers.
    foreach ($row as $key => $value) {
        if ($value !== null && is_numeric($value) && (string)(int)$value === (string)$value) {
            $row[$key] = (int)$value;
        }
    }

    return $row;
}

/**
 * One value from the first row of a query.
 */
function db_value(string $sql, string $role = 'store')
{
    $row = db_row($sql, $role);

    if ($row === null) {
        return null;
    }

    return array_values($row)[0];
}

/**
 * Escape a value for use inside a query string.
 */
function db_escape($value): string
{
    if ($value === null) {
        return 'NULL';
    }

    return "'" . mysqli_real_escape_string(db_store(), (string)$value) . "'";
}

/**
 * Escape a text value for the logs database.
 */
function db_escape_logs($value): string
{
    if ($value === null) {
        return 'NULL';
    }

    return "'" . mysqli_real_escape_string(db_logs(), (string)$value) . "'";
}

/**
 * True when an INSERT/UPDATE hit a duplicate UNIQUE key.
 */
function db_is_duplicate_key(): bool
{
    return mysqli_errno(db_store()) === 1062;
}
