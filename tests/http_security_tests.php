<?php
/**
 * Simple HTTP tests: real requests against the PHP built-in server.
 * Owner: Fahim Ahmed.
 *
 * Checks:
 *   - a signed-out visitor is sent to login.php
 *   - a wrong password does not create a session
 *   - a cashier gets a 403 page on inventory, reports and admin pages
 *   - a manager gets a 403 page on the admin pages
 *   - signing out clears the session
 *
 * Run from the repository root:
 *
 *     php tests/http_security_tests.php
 *
 * The script starts `php -S` on a free port and stops it again.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit("This script only runs on the command line.\n");
}

$root = dirname(__DIR__);

if (!is_file($root . '/config/config.php')) {
    fwrite(STDERR, "config/config.php is missing. Copy config/config.example.php first.\n");
    exit(2);
}

// Pick a free port for the test server.
$probe = stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
if ($probe === false) {
    fwrite(STDERR, "Cannot open a local socket: $errStr\n");
    exit(2);
}
$name = stream_socket_get_name($probe, false);
$port = (int)substr((string)$name, (int)strrpos((string)$name, ':') + 1);
fclose($probe);

$base = 'http://127.0.0.1:' . $port . '/';

// Start the server.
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
    @exec('for /f "tokens=5" %a in (\'netstat -ano ^| findstr :' . $port . ' ^| findstr LISTENING\') do taskkill /PID %a /F >NUL 2>&1');
});

// ---------------------------------------------------------------------
// Small HTTP client that keeps cookies
// ---------------------------------------------------------------------
final class Browser
{
    private array $cookies = [];

    public function __construct(private string $base)
    {
    }

    public function request(string $path, array $data = [], bool $post = false): array
    {
        $url = $this->base . ltrim($path, '/');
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
                    $this->cookies[trim($key)] = trim($value);
                }
            } elseif (stripos($line, 'Location:') === 0) {
                $location = trim(substr($line, strlen('Location:')));
            }
        }

        return ['status' => $status, 'location' => $location, 'body' => $body];
    }

    public function get(string $path): array
    {
        return $this->request($path);
    }

    public function post(string $path, array $data): array
    {
        return $this->request($path, $data, true);
    }

    public function signIn(string $username, string $password): array
    {
        return $this->post('login.php', ['username' => $username, 'password' => $password]);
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
        $failures[] = $name . ' - ' . $e->getMessage();
        echo "  FAIL  {$name}\n        " . $e->getMessage() . "\n";
    }
}

function want(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

echo "HTTP tests - live server on port {$port}\n";
echo str_repeat('=', 55) . "\n\n";

// ---------------------------------------------------------------------
// Tests
// ---------------------------------------------------------------------
check('a signed-out visitor is sent to the login page', function () use ($base): void {
    $browser = new Browser($base);

    $response = $browser->get('index.php');
    want($response['status'] === 302, 'expected 302, got ' . $response['status']);
    want(str_contains((string)$response['location'], 'login.php'), 'expected a redirect to login.php');

    $login = $browser->get('login.php');
    want($login['status'] === 200, 'the login page must render');
    want(str_contains($login['body'], 'Employee sign in'), 'login form missing');
    want(str_contains($login['body'], 'name="username"'), 'username field missing');
});

check('protected pages are not shown to a signed-out visitor', function () use ($base): void {
    $browser = new Browser($base);

    foreach (['inventory/products.php', 'reports/sales.php', 'logs/stock_audit.php'] as $page) {
        $response = $browser->get($page);
        want($response['status'] === 302, $page . ': expected 302, got ' . $response['status']);
        want(str_contains((string)$response['location'], 'login.php'), $page . ': must redirect to login');
        want(!str_contains($response['body'], 'Manage products'), $page . ': body must not show page content');
    }
});

check('a wrong password does not create a session', function () use ($base): void {
    $browser = new Browser($base);
    $response = $browser->signIn('manager1', 'wrong-password-here');

    want($response['status'] === 200, 'the login form must be shown again');
    want(str_contains($response['body'], 'Invalid username or password'), 'error message missing');
    want($browser->get('index.php')['status'] === 302, 'a failed sign-in must not create a session');
});

check('a manager signs in and sees the dashboard', function () use ($base): void {
    $browser = new Browser($base);
    $response = $browser->signIn('manager1', 'admin123');

    want($response['status'] === 302, 'expected a redirect after sign-in');
    want(str_contains((string)$response['location'], 'index.php'), 'must redirect to the dashboard');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 200, 'the dashboard must render');
    want(str_contains($dashboard['body'], 'Welcome back'), 'welcome message missing');
    want(str_contains($dashboard['body'], 'Manage products'), 'the manager must see the inventory links');
});

check('a cashier is blocked from inventory, reports and logs', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('cashier1', 'admin123');

    $dashboard = $browser->get('index.php');
    want($dashboard['status'] === 200, 'the cashier dashboard must render');
    want(!str_contains($dashboard['body'], 'Manage products'), 'the cashier must not see inventory links');

    foreach ([
        'inventory/products.php',
        'inventory/suppliers.php',
        'inventory/restock.php',
        'reports/sales.php',
        'logs/stock_audit.php',
        'logs/login_logs.php',
    ] as $page) {
        $response = $browser->get($page);
        want($response['status'] === 403, $page . ': expected 403, got ' . $response['status']);
        want(str_contains($response['body'], 'do not have permission'), $page . ': the 403 page is missing');
    }
});

check('only an administrator can open the user pages', function () use ($base): void {
    $manager = new Browser($base);
    $manager->signIn('manager1', 'admin123');
    want($manager->get('admin/users.php')['status'] === 403, 'a manager must not manage users');

    $admin = new Browser($base);
    $admin->signIn('admin', 'admin123');
    $view = $admin->get('admin/users.php');
    want($view['status'] === 200, 'an admin must load the user page');
    want(str_contains($view['body'], 'User accounts'), 'page heading missing');
});

check('signing out clears the session', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('manager1', 'admin123');
    want($browser->get('index.php')['status'] === 200, 'must be signed in first');

    $response = $browser->get('logout.php');
    want($response['status'] === 302, 'logout must redirect');
    want(str_contains((string)$response['location'], 'login.php'), 'logout must return to login');

    want($browser->get('index.php')['status'] === 302, 'the dashboard must be unreachable after logout');

    $login = $browser->get('login.php');
    want(str_contains($login['body'], 'signed out'), 'logout confirmation missing');
});

check('pages do not show PHP errors or database passwords', function () use ($base): void {
    $browser = new Browser($base);
    $browser->signIn('admin', 'admin123');

    foreach (['index.php', 'admin/users.php', 'inventory/products.php'] as $page) {
        $body = $browser->get($page)['body'];
        foreach (['root@', 'Fatal error', 'Warning:', 'Stack trace', 'db_pass'] as $needle) {
            want(!str_contains($body, $needle), $page . ' must not contain "' . $needle . '"');
        }
    }
});

// ---------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------
echo "\n" . str_repeat('=', 55) . "\n";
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
