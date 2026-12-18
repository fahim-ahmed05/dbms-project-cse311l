<?php
/**
 * CLI test harness for Fahim Ahmed's modules (two-database layer + auth).
 *
 * Run from the repository root:
 *
 *     php tests/auth_db_tests.php
 *
 * It needs MariaDB running with both schemas imported (sql/README.md) and
 * config/config.php present. Every test cleans up after itself: login audit
 * rows it creates are deleted, so the demo data stays usable.
 *
 * Exit code 0 = every assertion passed.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script only runs on the command line.\n");
}

// The auth helpers read $_SERVER for the client IP / user agent.
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'pos-cli-test/1.0';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_NAME'] = '/dbms-project-cse311l/tests/auth_db_tests.php';
$_SERVER['HTTP_HOST'] = 'localhost';

putenv('POS_TEST_RUNNER=1');
$_SESSION = [];

require_once dirname(__DIR__) . '/includes/helpers.php';

if (!is_file(BASE_PATH . '/config/config.php')) {
    fwrite(STDERR, "config/config.php is missing. Copy config/config.example.php first.\n");
    exit(2);
}

require_once BASE_PATH . '/includes/db.php';
require_once BASE_PATH . '/includes/auth.php';

// ---------------------------------------------------------------------
// Keep the run repeatable: clear anything an earlier (possibly aborted) run
// left behind before the first assertion.
// ---------------------------------------------------------------------
db_logs()->exec("DELETE FROM user_login_logs WHERE username LIKE 'test\\_%' OR username LIKE 'no-such-user-%'");
db_store()->exec("DELETE FROM users WHERE username LIKE 'test\\_%'");

// ---------------------------------------------------------------------
// Tiny assertion helpers
// ---------------------------------------------------------------------
$passed = 0;
$failed = 0;
$failures = [];
$cleanupMarkers = [];

function test(string $name, callable $body): void
{
    global $passed, $failed, $failures;

    try {
        $body();
        $passed++;
        echo "  PASS  {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        $failures[] = $name . ' — ' . $e->getMessage();
        echo "  FAIL  {$name}\n        " . $e->getMessage() . "\n";
    }
}

function assert_true($condition, string $message = 'expected a true value'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assert_same($expected, $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($message !== '' ? $message . ': ' : '')
            . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assert_contains(string $haystack, string $needle, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException(
            ($message !== '' ? $message . ': ' : '') . 'expected to contain "' . $needle . '"'
        );
    }
}

echo "Two-database layer and authentication — CLI tests\n";
echo str_repeat('=', 58) . "\n\n";

// ---------------------------------------------------------------------
// 1. Connection layer
// ---------------------------------------------------------------------
echo "Connection layer\n";

test('db_config() returns validated, non-secret settings', function (): void {
    $config = db_config();
    foreach (['host', 'port', 'user', 'charset', 'store', 'logs'] as $key) {
        assert_true(array_key_exists($key, $config), 'missing key ' . $key);
    }
    assert_same('pos_store_db', $config['store']);
    assert_same('pos_analytics_logs_db', $config['logs']);
    assert_true($config['port'] > 0, 'port must be positive');
});

test('db_store() and db_logs() return distinct live PDO handles', function (): void {
    $store = db_store();
    $logs = db_logs();

    assert_true($store instanceof PDO, 'db_store() must return PDO');
    assert_true($logs instanceof PDO, 'db_logs() must return PDO');
    assert_true($store !== $logs, 'the two schemas must use separate handles');

    // Cached: a second call must not open a new connection.
    assert_true(db_store() === $store, 'db_store() should be cached per request');
    assert_true(db_logs() === $logs, 'db_logs() should be cached per request');
});

test('both handles point at the same MariaDB instance (atomicity prerequisite)', function (): void {
    $storeId = (string)db_value('SELECT @@server_id');
    $logsId  = (string)db_value('SELECT @@server_id', [], 'logs');
    assert_same($storeId, $logsId, 'both schemas must live on one server');

    $storeName = (string)db_value('SELECT DATABASE()');
    $logsName  = (string)db_value('SELECT DATABASE()', [], 'logs');
    assert_same('pos_store_db', $storeName);
    assert_same('pos_analytics_logs_db', $logsName);
});

test('every table in both schemas is InnoDB', function (): void {
    foreach (['store', 'logs'] as $role) {
        $stmt = db_connection($role)->prepare(
            "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'"
        );
        $stmt->execute([db_config()[$role]]);
        $bad = $stmt->fetchAll();
        assert_true($bad === [], 'non-InnoDB tables: ' . json_encode($bad));
    }
});

test('prepared statements are native, not emulated', function (): void {
    // PDO returns 0/1 (int) for this attribute on some drivers, so compare truthiness.
    assert_same(false, (bool)db_store()->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'store handle');
    assert_same(false, (bool)db_logs()->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'logs handle');
});

test('a bound string cannot break out of a prepared statement', function (): void {
    $statementCount = (int)db_value('SELECT COUNT(*) FROM products');
    $evil = "' OR 1=1 -- ";

    $stmt = db_store()->prepare('SELECT COUNT(*) FROM products WHERE sku = ?');
    $stmt->execute([$evil]);
    assert_same(0, (int)$stmt->fetchColumn(), 'injection attempt must match nothing');

    assert_same($statementCount, (int)db_value('SELECT COUNT(*) FROM products'), 'table must be untouched');
});

test('both schemas expose the expected views, triggers and routines', function (): void {
    $report = db_diagnostics();
    assert_same(null, $report['error'], 'diagnostics reported an error');
    assert_same(true, $report['same_server'], 'schemas must share one server');

    foreach (['store', 'logs'] as $role) {
        $db = $report['databases'][$role] ?? null;
        assert_true($db !== null, 'missing diagnostics for ' . $role);
        assert_same([], $db['missing'], $role . ' is missing database objects');
        assert_same(true, $db['all_innodb'], $role . ' has non-InnoDB tables');
    }
});

test('db_transaction() commits a complete unit of work', function (): void {
    $marker = 'TEST-TX-' . bin2hex(random_bytes(4));

    db_transaction(function (PDO $pdo) use ($marker): void {
        $pdo->prepare('INSERT INTO categories (name, description) VALUES (?, ?)')
            ->execute([$marker, 'temporary test category']);

        // Visible inside the open transaction…
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE name = ?');
        $stmt->execute([$marker]);
        assert_same(1, (int)$stmt->fetchColumn(), 'row must exist inside the transaction');
    });

    // …and still there after COMMIT.
    assert_same(1, (int)db_value('SELECT COUNT(*) FROM categories WHERE name = ?', [$marker]),
        'commit must persist the row');

    db_store()->prepare('DELETE FROM categories WHERE name = ?')->execute([$marker]);
    assert_same(0, (int)db_value('SELECT COUNT(*) FROM categories WHERE name = ?', [$marker]),
        'cleanup must remove the row');
});

test('db_transaction() rolls back and re-throws on failure', function (): void {
    $marker = 'TEST-RB-' . bin2hex(random_bytes(4));
    $threw = false;

    try {
        db_transaction(function (PDO $pdo) use ($marker): void {
            $pdo->prepare('INSERT INTO categories (name, description) VALUES (?, ?)')
                ->execute([$marker, 'should disappear']);
            throw new RuntimeException('deliberate failure');
        });
    } catch (RuntimeException $e) {
        $threw = $e->getMessage() === 'deliberate failure';
    }

    assert_true($threw, 'the original exception must reach the caller');
    assert_same(0, (int)db_value('SELECT COUNT(*) FROM categories WHERE name = ?', [$marker]),
        'rolled-back row must not exist');
    assert_same(false, db_store()->inTransaction(), 'connection must leave the transaction');
});

test('db_transaction() refuses to nest', function (): void {
    $threw = false;

    try {
        db_transaction(function (): void {
            db_transaction(static fn () => null);
        });
    } catch (LogicException $e) {
        $threw = true;
    }

    assert_true($threw, 'a nested transaction must raise LogicException');
    assert_same(false, db_store()->inTransaction(), 'connection must stay clean');
});

test('db_is_duplicate_key() recognises a unique-constraint violation', function (): void {
    $existingSku = (string)db_value('SELECT sku FROM products ORDER BY id LIMIT 1');
    $threw = false;

    try {
        db_store()->prepare(
            'INSERT INTO products (sku, name, category_id, price, cost_price) VALUES (?, ?, 1, 1, 1)'
        )->execute([$existingSku, 'duplicate sku probe']);
    } catch (Throwable $e) {
        $threw = db_is_duplicate_key($e);
    }

    assert_true($threw, 'duplicate SKU must be detected as a duplicate-key error');
});

// ---------------------------------------------------------------------
// 2. Authentication
// ---------------------------------------------------------------------
echo "\nAuthentication and roles\n";

test('auth_settings() applies sane defaults', function (): void {
    $settings = auth_settings();
    assert_true($settings['idle_timeout'] >= 60, 'idle timeout too small');
    assert_true($settings['absolute_timeout'] > $settings['idle_timeout'], 'absolute timeout must exceed idle');
    assert_true($settings['max_attempts'] >= 1, 'at least one attempt must be allowed');
    assert_true($settings['lockout_seconds'] >= 30, 'lockout window too short');
});

test('auth_password_problem() enforces a minimum strength', function (): void {
    assert_true(auth_password_problem('short') !== null, 'short password must be rejected');
    assert_true(auth_password_problem('lettersonly') !== null, 'letters-only password must be rejected');
    assert_true(auth_password_problem('12345678') !== null, 'digits-only password must be rejected');
    assert_same(null, auth_password_problem('admin123'), 'seed demo password must pass');
});

test('role predicates and labels', function (): void {
    global $_SESSION;

    $_SESSION = [];
    assert_same(false, is_logged_in(), 'no user yet');
    assert_same(false, has_role(['admin']), 'no user has no role');
    assert_same(false, is_manager(), 'not a manager');
    assert_same(false, is_cashier(), 'not a cashier');

    $_SESSION['user'] = ['id' => 3, 'full_name' => 'Bashar Islam', 'username' => 'manager1', 'role' => 'manager'];
    assert_same(true, is_logged_in(), 'session user is present');
    assert_same(true, has_role(['manager', 'admin']), 'manager must pass the manager/admin guard');
    assert_same(true, is_manager(), 'is_manager() must be true');
    assert_same(false, is_cashier(), 'a manager is not a cashier');
    assert_same('Manager', role_label(), 'role label');

    $_SESSION['user'] = ['id' => 2, 'full_name' => 'Rakib Hossain', 'username' => 'cashier1', 'role' => 'cashier'];
    assert_same(false, has_role(['manager', 'admin']), 'cashier must fail the manager/admin guard');
    assert_same(true, is_cashier(), 'is_cashier() must be true');

    $_SESSION = [];
});

test('auth_login() stores only the safe user fields', function (): void {
    global $_SESSION;
    $_SESSION = [];

    auth_login([
        'id' => '1', 'full_name' => 'System Admin', 'username' => 'admin',
        'role' => 'admin', 'password_hash' => 'MUST-NOT-BE-STORED', 'is_active' => 1,
    ]);

    assert_same(
        ['id' => 1, 'full_name' => 'System Admin', 'username' => 'admin', 'role' => 'admin'],
        $_SESSION['user'],
        'session payload'
    );
    assert_true(!isset($_SESSION['user']['password_hash']), 'the password hash must never reach the session');
    assert_true(isset($_SESSION['login_time'], $_SESSION['last_activity']), 'timestamps must be recorded');

    auth_logout();
    assert_same(null, current_user(), 'logout must clear the user');
});

test('auth_session_problem() reports an idle session', function (): void {
    global $_SESSION;
    $_SESSION = [];

    auth_login(['id' => 3, 'full_name' => 'Bashar Islam', 'username' => 'manager1', 'role' => 'manager']);
    assert_same(null, auth_session_problem(), 'a fresh session is valid');

    $_SESSION['last_activity'] = time() - (auth_settings()['idle_timeout'] + 60);
    assert_same('idle', auth_session_problem(), 'a stale session must be flagged idle');

    // Activity again, but past the absolute cap.
    $_SESSION['last_activity'] = time();
    $_SESSION['login_time'] = time() - (auth_settings()['absolute_timeout'] + 60);
    assert_same('expired', auth_session_problem(), 'a session past the hard cap must expire');

    // A different browser (user agent hash mismatch) is rejected.
    $_SESSION['login_time'] = time();
    $_SESSION['user_agent_hash'] = hash('sha256', 'a different browser');
    assert_same('agent_changed', auth_session_problem(), 'a replayed cookie must be rejected');

    $_SESSION = [];
});

test('CSRF tokens are per-session and verified with a constant-time compare', function (): void {
    global $_SESSION;
    $_SESSION = [];

    $token = csrf_token();
    assert_same(32 * 2, strlen($token), 'token must be 64 hex characters');
    assert_same($token, csrf_token(), 'token must be stable inside one session');
    assert_contains(csrf_field(), $token, 'csrf_field() must embed the token');

    $_POST['csrf_token'] = $token;
    assert_same(true, verify_csrf(), 'matching token must verify');

    $_POST['csrf_token'] = str_repeat('a', 64);
    assert_same(false, verify_csrf(), 'wrong token must be rejected');

    $_POST['csrf_token'] = ['array' => 'not-a-string'];
    assert_same(false, verify_csrf(), 'non-string token must be rejected');

    unset($_POST['csrf_token']);
    $_SESSION = [];
});

test('auth_attempt() rejects wrong credentials and writes a failed_login row', function (): void {
    global $_SESSION;
    $_SESSION = [];

    // Use a throwaway account so the shared IP never accumulates failures that
    // would lock the demo users out of later tests.
    $name = 'test_wrong_' . bin2hex(random_bytes(3));
    db_store()->prepare(
        'INSERT INTO users (full_name, username, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)'
    )->execute(['Test Wrong', $name, password_hash('correct-horse-1', PASSWORD_DEFAULT), 'cashier']);

    $before = (int)db_value("SELECT COUNT(*) FROM user_login_logs WHERE event_type = 'failed_login'", [], 'logs');

    $result = auth_attempt($name, 'definitely-the-wrong-password');
    assert_same(false, $result['ok'], 'wrong password must fail');
    assert_same('Invalid username or password.', $result['error'], 'error text must stay generic');
    assert_same(null, current_user(), 'no session may be created');

    $after = (int)db_value("SELECT COUNT(*) FROM user_login_logs WHERE event_type = 'failed_login'", [], 'logs');
    assert_same($before + 1, $after, 'exactly one failed_login row must be written');

    $row = db_logs()->prepare(
        "SELECT username, user_id, ip_address FROM user_login_logs
          WHERE event_type = 'failed_login' ORDER BY id DESC LIMIT 1"
    );
    $row->execute();
    $logged = $row->fetch();
    assert_same($name, $logged['username']);
    assert_same('127.0.0.1', $logged['ip_address']);

    db_store()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);

    $_SESSION = [];
});

test('auth_attempt() gives the same answer for an unknown username', function (): void {
    $name = 'no-such-user-' . bin2hex(random_bytes(3));
    $result = auth_attempt($name, 'whatever123');
    assert_same(false, $result['ok']);
    assert_same('Invalid username or password.', $result['error']);

    $row = db_logs()->query(
        "SELECT user_id, username FROM user_login_logs
          WHERE event_type = 'failed_login' ORDER BY id DESC LIMIT 1"
    )->fetch();
    assert_same(null, $row['user_id'], 'unknown usernames must be logged with a NULL user_id');
    assert_same($name, $row['username']);

    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);
});

test('auth_attempt() accepts the seeded demo account and audits it', function (): void {
    global $_SESSION, $cleanupMarkers;
    $_SESSION = [];

    $before = (int)db_value("SELECT COUNT(*) FROM user_login_logs WHERE event_type = 'login'", [], 'logs');

    $result = auth_attempt('manager1', 'admin123');
    assert_same(true, $result['ok'], 'seed password must authenticate');
    assert_same('manager', $result['user']['role']);

    $user = current_user();
    assert_true($user !== null, 'a session must exist after login');
    assert_same('manager1', $user['username']);
    assert_same('manager', $user['role']);
    assert_true(!isset($user['password_hash']), 'no hash in the session');

    $after = (int)db_value("SELECT COUNT(*) FROM user_login_logs WHERE event_type = 'login'", [], 'logs');
    assert_same($before + 1, $after, 'exactly one login row must be written');

    $lastLogin = (string)db_value('SELECT last_login_at FROM users WHERE username = ?', ['manager1']);
    assert_true($lastLogin !== '', 'users.last_login_at must be stamped');

    $_SESSION = [];
});

test('a deactivated account cannot sign in', function (): void {
    global $_SESSION;
    $_SESSION = [];

    $name = 'test_deactivated_' . bin2hex(random_bytes(3));
    db_store()->prepare(
        'INSERT INTO users (full_name, username, password_hash, role, is_active) VALUES (?, ?, ?, ?, 0)'
    )->execute(['Test Deactivated', $name, password_hash('admin123', PASSWORD_DEFAULT), 'cashier']);

    $result = auth_attempt($name, 'admin123');
    assert_same(false, $result['ok'], 'inactive user must not sign in');
    assert_contains((string)$result['error'], 'deactivated');

    db_store()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);
    $_SESSION = [];
});

test('repeated failures trigger a temporary lockout', function (): void {
    global $_SESSION;
    $_SESSION = [];

    $name = 'test_lockout_' . bin2hex(random_bytes(3));
    db_store()->prepare(
        'INSERT INTO users (full_name, username, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)'
    )->execute(['Test Lockout', $name, password_hash('correct-horse-1', PASSWORD_DEFAULT), 'cashier']);

    $max = auth_settings()['max_attempts'];
    for ($i = 0; $i < $max; $i++) {
        auth_attempt($name, 'wrong-password-' . $i);
    }

    $state = auth_lockout_state($name);
    assert_same(true, $state['locked'], 'the account/IP must be locked after ' . $max . ' failures');
    assert_true($state['retry_after'] > 0, 'a retry delay must be reported');

    // Even the correct password is refused while locked.
    $result = auth_attempt($name, 'correct-horse-1');
    assert_same(false, $result['ok'], 'a locked account must stay locked');
    assert_contains((string)$result['error'], 'Too many failed sign-in attempts');

    // Clean up the probe account and its audit rows.
    db_store()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);

    assert_same(false, auth_lockout_state($name)['locked'], 'cleanup must release the lock');

    $_SESSION = [];
});

test('auth_lockout_state() only counts the recent window', function (): void {
    $name = 'test_window_' . bin2hex(random_bytes(3));
    $oldDate = date('Y-m-d H:i:s', time() - (auth_settings()['lockout_seconds'] + 3600));

    $stmt = db_logs()->prepare(
        'INSERT INTO user_login_logs (user_id, username, event_type, ip_address, user_agent, event_at)
         VALUES (NULL, ?, ?, ?, ?, ?)'
    );
    for ($i = 0; $i < auth_settings()['max_attempts'] + 2; $i++) {
        $stmt->execute([$name, 'failed_login', '10.9.9.' . $i, 'pos-cli-test', $oldDate]);
    }

    assert_same(false, auth_lockout_state($name)['locked'], 'old failures must not lock the account');

    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);
});

// ---------------------------------------------------------------------
// 3. Guards used by every page
// ---------------------------------------------------------------------
echo "\nRole guards\n";

test('require_role() returns the user for an allowed role', function (): void {
    global $_SESSION;
    $_SESSION = [];

    auth_login(['id' => 1, 'full_name' => 'System Admin', 'username' => 'admin', 'role' => 'admin']);
    $user = require_role(['admin']);
    assert_same('admin', $user['role'], 'the signed-in user must be returned');

    $_SESSION = [];
});

test('require_login() redirects (exits) when signed out', function (): void {
    global $_SESSION;
    $_SESSION = [];

    // require_login() calls exit; run it in a separate process to observe it.
    $script = BASE_PATH . '/tests/_probe_guard.php';
    $code = "<?php\n"
        . "define('POS_PROBE', 1);\n"
        . "require " . var_export(BASE_PATH . '/includes/helpers.php', true) . ";\n"
        . "require " . var_export(BASE_PATH . '/includes/db.php', true) . ";\n"
        . "require " . var_export(BASE_PATH . '/includes/auth.php', true) . ";\n"
        . "require_login();\n"
        . "echo 'REACHED_DASHBOARD';\n";

    file_put_contents($script, $code);
    $output = shell_exec('php ' . escapeshellarg($script) . ' 2>&1');
    @unlink($script);

    assert_true(!str_contains((string)$output, 'REACHED_DASHBOARD'), 'require_login() must stop the page');
});

// ---------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------
// Final sweep: drop any throwaway account or audit row this run created so
// the seeded demo data stays reproducible.
db_logs()->exec("DELETE FROM user_login_logs WHERE username LIKE 'test\\_%' OR username LIKE 'no-such-user-%'");
db_store()->exec("DELETE FROM users WHERE username LIKE 'test\\_%'");

echo "\n" . str_repeat('=', 58) . "\n";
printf("Passed: %d   Failed: %d\n", $passed, $failed);

if ($failed > 0) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo '  - ' . $failure . "\n";
    }
    exit(1);
}

echo "All tests passed.\n";
exit(0);
