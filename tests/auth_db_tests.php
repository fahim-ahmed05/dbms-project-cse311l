<?php
/**
 * Simple database + login tests.
 * Owner: Fahim Ahmed.
 *
 * Run from the repository root:
 *
 *     php tests/auth_db_tests.php
 *
 * MariaDB must be running and both databases imported (see sql/README.md).
 * The script creates one throwaway account and deletes it again at the end.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script only runs on the command line.\n");
}

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'pos-cli-test/1.0';
$_SESSION = [];

require_once dirname(__DIR__) . '/includes/helpers.php';

if (!is_file(BASE_PATH . '/config/config.php')) {
    fwrite(STDERR, "config/config.php is missing. Copy config/config.example.php first.\n");
    exit(2);
}

require_once BASE_PATH . '/includes/db.php';
require_once BASE_PATH . '/includes/auth.php';

$passed = 0;
$failed = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $passed, $failed;

    if ($ok) {
        $passed++;
        echo '  PASS  ' . $label . "\n";
    } else {
        $failed++;
        echo '  FAIL  ' . $label . ($detail !== '' ? '  (' . $detail . ')' : '') . "\n";
    }
}

echo "Database and login tests\n";
echo str_repeat('=', 50) . "\n\n";

// ---------------------------------------------------------------------
// 1. The two connections
// ---------------------------------------------------------------------
echo "Connections\n";

$store = db_store();
$logs  = db_logs();

check('db_store() returns a mysqli connection', $store instanceof mysqli);
check('db_logs() returns a mysqli connection', $logs instanceof mysqli);
check('the two databases use separate connections', $store !== $logs);

check('store database is pos_store_db', (string)db_value('SELECT DATABASE()') === 'pos_store_db');
check('logs database is pos_analytics_logs_db', (string)db_value('SELECT DATABASE()', 'logs') === 'pos_analytics_logs_db');
check('both databases are on the same server', (string)db_value('SELECT @@server_id') === (string)db_value('SELECT @@server_id', 'logs'));

// ---------------------------------------------------------------------
// 2. The tables exist
// ---------------------------------------------------------------------
echo "\nTables\n";

$storeTables = ['users', 'categories', 'suppliers', 'products', 'kiosk_sessions',
    'kiosk_orders', 'kiosk_order_items', 'transactions', 'transaction_items'];
$logsTables = ['stock_audit_logs', 'user_login_logs', 'daily_sales_archival'];

foreach ($storeTables as $table) {
    $exists = (int)db_value(
        "SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = 'pos_store_db' AND TABLE_NAME = " . db_escape($table)
    );
    check('table pos_store_db.' . $table . ' exists', $exists === 1);
}

foreach ($logsTables as $table) {
    $exists = (int)db_value(
        "SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = 'pos_analytics_logs_db' AND TABLE_NAME = " . db_escape_logs($table),
        'logs'
    );
    check('table pos_analytics_logs_db.' . $table . ' exists', $exists === 1);
}

// The lab-notes version has no views, triggers or stored procedures.
$routines = (int)db_value(
    "SELECT COUNT(*) FROM information_schema.ROUTINES
      WHERE ROUTINE_SCHEMA IN ('pos_store_db', 'pos_analytics_logs_db')"
);
$triggers = (int)db_value(
    "SELECT COUNT(*) FROM information_schema.TRIGGERS
      WHERE TRIGGER_SCHEMA IN ('pos_store_db', 'pos_analytics_logs_db')"
);
$views = (int)db_value(
    "SELECT COUNT(*) FROM information_schema.VIEWS
      WHERE TABLE_SCHEMA IN ('pos_store_db', 'pos_analytics_logs_db')"
);

check('no stored procedures', $routines === 0, 'found ' . $routines);
check('no triggers', $triggers === 0, 'found ' . $triggers);
check('no views', $views === 0, 'found ' . $views);

// ---------------------------------------------------------------------
// 3. Escaping
// ---------------------------------------------------------------------
echo "\nEscaping\n";

$productsBefore = (int)db_value('SELECT COUNT(*) FROM products');
$evil = "' OR 1=1 -- ";
$found = (int)db_value('SELECT COUNT(*) FROM products WHERE sku = ' . db_escape($evil));

check('an escaped quote cannot break the query', $found === 0);
check('the products table is unchanged', (int)db_value('SELECT COUNT(*) FROM products') === $productsBefore);

// ---------------------------------------------------------------------
// 4. Passwords and login
// ---------------------------------------------------------------------
echo "\nLogin\n";

$hash = password_hash('admin123', PASSWORD_DEFAULT);
check('password_verify() accepts the demo password', password_verify('admin123', $hash) === true);
check('password_verify() rejects a wrong password', password_verify('wrong-pass', $hash) === false);

check('short passwords are rejected', auth_password_problem('short') !== null);
check('letters-only passwords are rejected', auth_password_problem('lettersonly') !== null);
check('the demo password passes', auth_password_problem('admin123') === null);

$username = 'test_login_' . bin2hex(random_bytes(3));
db_query(
    'INSERT INTO users (full_name, username, password_hash, role, is_active)
     VALUES (' . db_escape('Test Login') . ', ' . db_escape($username) . ', '
    . db_escape($hash) . ", 'cashier', 1)"
);

$logsBefore = (int)db_value("SELECT COUNT(*) FROM user_login_logs WHERE event_type = 'failed_login'", 'logs');
$result = auth_attempt($username, 'definitely-wrong');
$logsAfter = (int)db_value("SELECT COUNT(*) FROM user_login_logs WHERE event_type = 'failed_login'", 'logs');

check('a wrong password is rejected', $result['ok'] === false);
check('the error message does not say which field was wrong', $result['error'] === 'Invalid username or password.');
check('one failed_login row is written', $logsAfter === $logsBefore + 1);

$result = auth_attempt($username, 'admin123');
check('the correct password is accepted', $result['ok'] === true);
check('the session holds the user', current_user()['username'] === $username);
check('the session holds no password hash', !isset($_SESSION['user']['password_hash']));

$userId = (int)db_value('SELECT id FROM users WHERE username = ' . db_escape($username));
db_query('UPDATE users SET is_active = 0 WHERE id = ' . $userId);
$result = auth_attempt($username, 'admin123');
check('a deactivated account cannot sign in', $result['ok'] === false);

db_query('DELETE FROM users WHERE id = ' . $userId);
db_query("DELETE FROM user_login_logs WHERE username = " . db_escape_logs($username), 'logs');
$_SESSION = [];

// ---------------------------------------------------------------------
// 5. Roles
// ---------------------------------------------------------------------
echo "\nRoles\n";

$_SESSION['user'] = ['id' => 2, 'full_name' => 'Rakib Hossain', 'username' => 'cashier1', 'role' => 'cashier'];
check('a cashier passes the cashier guard', has_role('cashier') === true);
check('a cashier fails the manager guard', has_role(['manager', 'admin']) === false);
check('role_label() prints a readable name', role_label() === 'Cashier');

$_SESSION['user'] = ['id' => 3, 'full_name' => 'Bashar Islam', 'username' => 'manager1', 'role' => 'manager'];
check('a manager passes the manager guard', is_manager() === true);
check('a manager is not a cashier', is_cashier() === false);

$_SESSION = [];
check('no session means no role', has_role(['admin']) === false);

// ---------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------
echo "\n" . str_repeat('=', 50) . "\n";
echo 'Passed: ' . $passed . '   Failed: ' . $failed . "\n";

if ($failed > 0) {
    exit(1);
}

echo "All tests passed.\n";
exit(0);
