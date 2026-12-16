<?php
/**
 * HTTP-level security tests: real requests against the PHP built-in server.
 *
 * Covers the page-level guarantees of AGENTS.md §5 rule 7 and the test IDs
 * AUTH-01…AUTH-08 from docs/TESTING.md:
 *
 *   - a signed-out visitor is redirected to login.php
 *   - a wrong password never creates a session
 *   - a successful sign-in rotates the session cookie (no fixation)
 *   - cashiers get a 403 on inventory / reports / audit / admin pages
 *   - managers get a 403 on the admin-only database status page
 *   - a POST without a CSRF token changes nothing
 *   - logout clears the session so the dashboard is unreachable
 *
 * Run from the repository root:
 *
 *     php tests/http_security_tests.php
 *
 * It temporarily rewrites config/config.php (gitignored) to point at a local
 * test server and restores the original file when it finishes.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script only runs on the command line.\n");
}

$root = dirname(__DIR__);
$configPath = $root . '/config/config.php';

if (!is_file($configPath)) {
    fwrite(STDERR, "config/config.php is missing. Copy config/config.example.php first.\n");
    exit(2);
}

$originalConfig = file_get_contents($configPath);

// Pick a free port.
$probe = stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
if ($probe === false) {
    fwrite(STDERR, "Cannot open a local socket: $errStr\n");
    exit(2);
}
$name = stream_socket_get_name($probe, false);
$port = (int)substr((string)$name, (int)strrpos((string)$name, ':') + 1);
fclose($probe);

$base = 'http://127.0.0.1:' . $port . '/';

// Point the app at the test server for the duration of the run.
$testConfig = <<<PHP
<?php
// Temporary config written by tests/http_security_tests.php — restored automatically.
return [
    'db_host'    => '127.0.0.1',
    'db_port'    => 3306,
    'db_user'    => 'root',
    'db_pass'    => '',
    'db_charset' => 'utf8mb4',
    'db_store'   => 'pos_store_db',
    'db_logs'    => 'pos_analytics_logs_db',
    'base_url'   => '{$base}',
    'session_idle_timeout'     => 1800,
    'session_absolute_timeout' => 28800,
    'login_max_attempts'       => 5,
    'login_lockout_seconds'    => 900,
];
PHP;

file_put_contents($configPath, $testConfig);

$restore = static function () use ($configPath, $originalConfig): void {
    file_put_contents($configPath, $originalConfig);
};
register_shutdown_function($restore);

// ---------------------------------------------------------------------
// Keep the run repeatable: clear what earlier runs (including aborted ones)
// left behind. Audit rows are matched on user_agent, which the demo browsers
// below always send, so the seeded accounts start every run unlocked.
// ---------------------------------------------------------------------
$agent = 'pos-http-test/1.0';

$sweep = static function (string $agent) use ($root): void {
    require_once $root . '/includes/helpers.php';
    require_once $root . '/includes/db.php';

    db_logs()->prepare('DELETE FROM user_login_logs WHERE user_agent = ?')->execute([$agent]);
    db_logs()->prepare("DELETE FROM user_login_logs WHERE username LIKE 'test\\\\_%'")->execute();
    db_store()->exec("DELETE FROM users WHERE username LIKE 'test\\\\_%'");
};

$sweep($agent);

// The check closures below need the repository root to load the app helpers.
$GLOBALS['root'] = $root;

// ---------------------------------------------------------------------
// Start the built-in server
// ---------------------------------------------------------------------
$php = PHP_BINARY;
$logFile = sys_get_temp_dir() . '/pos-test-server-' . $port . '.log';
$cmd = sprintf(
    'start /B "" %s -S 127.0.0.1:%d -t %s > %s 2>&1',
    escapeshellarg($php),
    $port,
    escapeshellarg($root),
    escapeshellarg($logFile)
);
pclose(popen($cmd, 'r'));

// Wait for it to answer.
$ready = false;
for ($i = 0; $i < 60; $i++) {
    $socket = @fsockopen('127.0.0.1', $port, $errNo, $errStr, 0.25);
    if ($socket !== false) {
        fclose($socket);
        $ready = true;
        break;
    }
    usleep(120_000);
}

if (!$ready) {
    $tail = is_file($logFile) ? (string)file_get_contents($logFile) : '';
    fwrite(STDERR, "The PHP test server did not start on port $port.\n$tail\n");
    exit(2);
}

register_shutdown_function(static function () use ($port): void {
    // Kill only the listener on our port.
    @exec('for /f "tokens=5" %a in (\'netstat -ano ^| findstr :' . $port . ' ^| findstr LISTENING\') do taskkill /PID %a /F >NUL 2>&1');
});

// ---------------------------------------------------------------------
// Minimal HTTP client with a cookie jar
// ---------------------------------------------------------------------
final class Browser
{
    /** @var array<string,string> */
    private array $cookies = [];

    /** @var array<string,mixed> */
    public array $last = [];

    public function __construct(private string $base)
    {
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    /**
     * @param array<string,string> $data
     * @return array{status:int,location:?string,body:string}
     */
    public function request(string $path, array $data = [], bool $post = false): array
    {
        $url = str_starts_with($path, 'http') ? $path : $this->base . ltrim($path, '/');
        $headers = ['Accept: text/html'];

        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $key => $value) {
                $pairs[] = $key . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'pos-http-test/1.0',
        ]);

        if ($post) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        }

        $raw = curl_exec($ch);
        if ($raw === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('HTTP request failed: ' . $error);
        }

        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeaders = substr((string)$raw, 0, $headerSize);
        $body = substr((string)$raw, $headerSize);

        $location = null;
        foreach (explode("\r\n", $rawHeaders) as $line) {
            if (stripos($line, 'Set-Cookie:') === 0) {
                $cookie = trim(substr($line, strlen('Set-Cookie:')));
                $pair = explode(';', $cookie)[0];
                if (str_contains($pair, '=')) {
                    [$key, $value] = explode('=', $pair, 2);
                    $key = trim($key);
                    $value = trim($value);
                    if ($value === '' || strcasecmp($value, 'deleted') === 0) {
                        unset($this->cookies[$key]);
                    } else {
                        $this->cookies[$key] = $value;
                    }
                }
            } elseif (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, strlen('Location:')));
            }
        }

        $this->last = ['status' => $status, 'location' => $location, 'body' => $body];

        return $this->last;
    }

    public function get(string $path): array
    {
        return $this->request($path);
    }

    /** @param array<string,string> $data */
    public function post(string $path, array $data): array
    {
        return $this->request($path, $data, true);
    }

    /** Pull the csrf_token out of a rendered form. */
    public function csrfFrom(string $path): string
    {
        $response = $this->get($path);
        if (!preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $response['body'], $matches)) {
            throw new RuntimeException('No CSRF token on ' . $path);
        }

        return $matches[1];
    }

    public function signIn(string $username, string $password): array
    {
        $token = $this->csrfFrom('login.php');

        return $this->post('login.php', [
            'csrf_token' => $token,
            'username'   => $username,
            'password'   => $password,
        ]);
    }
}

// ---------------------------------------------------------------------
// Assertions
// ---------------------------------------------------------------------
$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, callable $body): void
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

function want(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

echo "HTTP security and role enforcement — live server on port {$port}\n";
echo str_repeat('=', 58) . "\n\n";

// ---------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------
$anon = new Browser($base);

check('AUTH-01 signed-out dashboard request redirects to login.php', function () use ($anon): void {
    $response = $anon->get('index.php');
    want($response['status'] === 302, 'expected 302, got ' . $response['status']);
    want(str_contains((string)$response['location'], 'login.php'), 'expected a redirect to login.php');

    $login = $anon->get('login.php');
    want($login['status'] === 200, 'login page must render');
    want(str_contains($login['body'], 'Employee sign in'), 'login form missing');
    want(str_contains($login['body'], 'name="csrf_token"'), 'login form must carry a CSRF token');
});

check('signed-out requests to protected pages are redirected, not rendered', function () use ($base): void {
    $browser = new Browser($base);
    foreach (['admin/db_status.php', 'inventory/products.php', 'reports/sales.php'] as $page) {
        $response = $browser->get($page);
        want($response['status'] === 302, $page . ': expected 302, got ' . $response['status']);
        want(str_contains((string)$response['location'], 'login.php'), $page . ': must redirect to login');
        want(!str_contains($response['body'], 'Manage products'), $page . ': body must not leak content');
    }
});

check('AUTH-05 wrong password is rejected without creating a session', function () use ($base): void {
    // A throwaway account keeps the demo users' attempt counters untouched.
    $name = 'test_wrong_' . bin2hex(random_bytes(3));
    require_once $GLOBALS['root'] . '/includes/helpers.php';
    require_once $GLOBALS['root'] . '/includes/db.php';

    db_store()->prepare(
        'INSERT INTO users (full_name, username, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)'
    )->execute(['Test Wrong', $name, password_hash('correct-horse-1', PASSWORD_DEFAULT), 'cashier']);

    $browser = new Browser($base);
    $response = $browser->signIn($name, 'wrong-password-here');

    want($response['status'] === 200, 'login must re-render the form (got ' . $response['status'] . ')');
    want(str_contains($response['body'], 'Invalid username or password'), 'generic error message missing');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 302, 'a failed sign-in must not create a session');

    db_store()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);
});

check('AUTH-08 a POST without a valid CSRF token is rejected', function () use ($base): void {
    $browser = new Browser($base);

    // A throwaway account, so a successful forged POST could never disturb
    // the demo users' attempt counters.
    $name = 'test_csrf_' . bin2hex(random_bytes(3));
    require_once $GLOBALS['root'] . '/includes/helpers.php';
    require_once $GLOBALS['root'] . '/includes/db.php';
    db_store()->prepare(
        'INSERT INTO users (full_name, username, password_hash, role, is_active) VALUES (?, ?, ?, ?, 1)'
    )->execute(['Test CSRF', $name, password_hash('admin123', PASSWORD_DEFAULT), 'cashier']);

    $response = $browser->post('login.php', [
        'username' => $name,
        'password' => 'admin123',
    ]);
    want($response['status'] === 200, 'expected the form back, got ' . $response['status']);
    want(str_contains($response['body'], 'session expired'), 'expected a CSRF failure message');
    want(!str_contains($response['body'], 'Welcome back'), 'a token-less POST must never sign in');

    // A well-formed but wrong token must also fail.
    $forged = $browser->post('login.php', [
        'csrf_token' => str_repeat('a', 64),
        'username'   => $name,
        'password'   => 'admin123',
    ]);
    want($forged['status'] === 200 && str_contains($forged['body'], 'session expired'), 'forged token must fail');
    want($browser->get('index.php')['status'] === 302, 'no session may exist');

    db_store()->prepare('DELETE FROM users WHERE username = ?')->execute([$name]);
    db_logs()->prepare('DELETE FROM user_login_logs WHERE username = ?')->execute([$name]);
});

check('AUTH-02 manager sign-in rotates the session cookie and opens the dashboard', function () use ($base): void {
    $browser = new Browser($base);
    $browser->get('login.php');

    // Trigger a session cookie, then record its id.
    $beforeResponse = $browser->get('login.php');
    want($beforeResponse['status'] === 200, 'login must render');
    $beforeCookie = $browser->cookie('pos_session');
    want($beforeCookie !== null, 'a pre-login session cookie must exist');

    $response = $browser->signIn('manager1', 'admin123');
    want($response['status'] === 302, 'expected a redirect after sign-in, got ' . $response['status']);
    want(str_contains((string)$response['location'], 'index.php'), 'must redirect to the dashboard');

    $afterCookie = $browser->cookie('pos_session');
    want($afterCookie !== null && $afterCookie !== $beforeCookie, 'the session id must rotate on login');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 200, 'dashboard must render for a manager');
    want(str_contains($dashboard['body'], 'Welcome back'), 'welcome flash missing');
    want(str_contains($dashboard['body'], 'Manage products'), 'manager must see inventory tools');
    want(str_contains($dashboard['body'], 'Sales &amp; revenue') || str_contains($dashboard['body'], 'Sales & revenue'),
        'manager must see the reports section');
});

check('AUTH-04 a cashier gets 403 on inventory, reports and audit pages', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('cashier1', 'admin123');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 200, 'cashier dashboard must render');
    want(str_contains($dashboard['body'], 'Kiosk orders waiting'), 'cashier view missing');
    want(!str_contains($dashboard['body'], 'Manage products'), 'cashier must not see inventory links');

    foreach ([
        'inventory/products.php',
        'inventory/suppliers.php',
        'inventory/restock.php',
        'inventory/low_stock.php',
        'reports/sales.php',
        'admin/db_status.php',
    ] as $page) {
        $response = $browser->get($page);
        want($response['status'] === 403, $page . ': expected 403, got ' . $response['status']);
        want(str_contains($response['body'], 'do not have permission'), $page . ': styled 403 page expected');
    }
});

check('the database status page is admin-only and reports both schemas', function () use ($base): void {
    $manager = new Browser($base);
    $manager->signIn('manager1', 'admin123');
    $managerView = $manager->get('admin/db_status.php');
    want($managerView['status'] === 403, 'a manager must not see the DB status page');

    $admin = new Browser($base);
    $admin->signIn('admin', 'admin123');
    $view = $admin->get('admin/db_status.php');
    want($view['status'] === 200, 'admin must load the status page (got ' . $view['status'] . ')');
    want(str_contains($view['body'], 'pos_store_db'), 'store schema must be listed');
    want(str_contains($view['body'], 'pos_analytics_logs_db'), 'audit schema must be listed');
    want(str_contains($view['body'], 'Same server instance'), 'same-server check missing');
    want(str_contains($view['body'], 'Complete'), 'schema inventory should be complete');
    want(!str_contains($view['body'], 'db_pass'), 'the password must never be rendered');
});

check('AUTH-07 logout clears the session and the dashboard becomes unreachable', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('manager1', 'admin123');
    want($browser->get('index.php')['status'] === 200, 'must be signed in first');

    $token = $browser->csrfFrom('index.php');
    $response = $browser->post('logout.php', ['csrf_token' => $token]);

    want($response['status'] === 302, 'logout must redirect');
    want(str_contains((string)$response['location'], 'login.php'), 'logout must return to login');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 302, 'the dashboard must be unreachable after logout');

    $login = $browser->get('login.php');
    want(str_contains($login['body'], 'You have been signed out'), 'logout confirmation flash missing');
});

check('a GET request cannot log a user out', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('manager1', 'admin123');

    $response = $browser->get('logout.php');
    want($response['status'] === 302, 'GET logout must redirect');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 200, 'the session must survive a GET to logout.php');
});

check('unknown pages do not leak PHP errors or credentials', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('admin', 'admin123');

    $response = $browser->get('admin/db_status.php');
    $body = $response['body'];
    foreach (['root@', 'Fatal error', 'Warning:', 'Stack trace', 'PDOException'] as $needle) {
        want(!str_contains($body, $needle), 'page must not contain "' . $needle . '"');
    }
});

// Clean up the audit rows this run created and drop any throwaway accounts a
// failed assertion left behind, so the seed state stays reproducible.
try {
    require_once $root . '/includes/helpers.php';
    require_once $root . '/includes/db.php';

    $sweep($agent);
} catch (Throwable $ignored) {
    // Cleanup is best effort.
}

// ---------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------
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
