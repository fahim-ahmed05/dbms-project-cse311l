<?php
/**
 * End-to-end checks for the kiosk → counter → POS flow.
 * Owner: Ariful Anam Afridi.
 *
 * Usage (after importing the SQL files from sql/README.md):
 *   1) Serve the project root, e.g.  php -S 127.0.0.1:8080 -t .
 *   2) php tests\pos_flow_tests.php [http://127.0.0.1:8080/]
 *
 * The base URL defaults to `base_url` in config/config.php. The script signs
 * in as the demo cashier (`cashier1` / `admin123`) and completes real kiosk
 * and POS sales, so run it against a freshly imported demo database: product
 * stock and transactions are changed on purpose.
 */

$configFile = __DIR__ . '/../config/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config/config.php is missing. Copy config/config.example.php and fill in the database credentials.\n");
    exit(2);
}
$config = require $configFile;

$base = rtrim((string)($argv[1] ?? ($config['base_url'] ?? 'http://127.0.0.1:8080/')), '/') . '/';
$tmp = sys_get_temp_dir();
$pass = 0;
$fail = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS  $label" . ($detail !== '' ? "  ($detail)" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "FAIL  $label" . ($detail !== '' ? "  ($detail)" : '') . PHP_EOL;
    }
}

function http(string $cookieFile, string $method, string $url, $post = null, array $headers = [], bool $follow = false): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR      => $cookieFile,
        CURLOPT_COOKIEFILE     => $cookieFile,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_USERAGENT      => 'POS-E2E-Test/1.0',
    ];
    curl_setopt_array($ch, $opts);

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($post) ? http_build_query($post) : (string)$post);
    }
    if ($headers !== []) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }

    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("HTTP error for $url: $err");
    }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);

    return [
        'code'   => $code,
        'head'   => substr($raw, 0, $headerSize),
        'body'   => substr($raw, $headerSize),
    ];
}

function csrf_from(string $html): string
{
    if (preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}

function kiosk_cfg(string $html): array
{
    if (preg_match('/window\.POS_KIOSK = (\{.*?\});/s', $html, $m)) {
        $data = json_decode($m[1], true);
        return is_array($data) ? $data : [];
    }
    return [];
}

function api(string $cookieFile, array $cfg, string $action, array $data = [], string $method = 'POST'): array
{
    global $base;
    $headers = ['Accept: application/json', 'X-Kiosk-Token: ' . ($cfg['kioskToken'] ?? '')];

    if ($method === 'GET') {
        $url = $base . 'kiosk_api.php?action=' . urlencode($action);
        foreach ($data as $k => $v) {
            $url .= '&' . urlencode($k) . '=' . urlencode((string)$v);
        }
        $res = http($cookieFile, 'GET', $url, null, $headers);
    } else {
        $data['action'] = $action;
        $data['csrf_token'] = $cfg['csrf'] ?? '';
        $res = http($cookieFile, 'POST', $base . 'kiosk_api.php', $data, $headers);
    }

    $json = json_decode($res['body'], true);
    return ['code' => $res['code'], 'json' => is_array($json) ? $json : null, 'body' => $res['body']];
}

function db(): PDO
{
    global $config;
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config['db_host'] ?? '127.0.0.1',
            (int)($config['db_port'] ?? 3306),
            $config['db_store'] ?? 'pos_store_db',
            $config['db_charset'] ?? 'utf8mb4'
        );
        $pdo = new PDO($dsn, $config['db_user'] ?? 'root', $config['db_pass'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
    return $pdo;
}

function scalar(string $sql, array $params = [])
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

function login(string $cookieFile, string $user, string $password): array
{
    global $base;
    $res = http($cookieFile, 'GET', $base . 'login.php');
    $csrf = csrf_from($res['body']);
    return http($cookieFile, 'POST', $base . 'login.php', [
        'csrf_token' => $csrf,
        'username'   => $user,
        'password'   => $password,
    ], [], true);
}

$kioskCookie = $tmp . '/e2e_kiosk.cookies';
$cashierCookie = $tmp . '/e2e_cashier.cookies';
@unlink($kioskCookie);
@unlink($cashierCookie);

// ---------------------------------------------------------------------
// 1. Kiosk page + catalog restrictions
// ---------------------------------------------------------------------
echo "== Kiosk ==\n";
$res = http($kioskCookie, 'GET', $base . 'kiosk.php');
check('kiosk.php loads', $res['code'] === 200, 'HTTP ' . $res['code']);
check('catalog shows Mineral Water', strpos($res['body'], 'Mineral Water 500ml') !== false);
check('no supplier data in kiosk HTML', strpos($res['body'], 'Fresh Supply') === false && strpos($res['body'], 'Metro Distributors') === false);
check('no cost price in kiosk HTML', strpos($res['body'], 'cost_price') === false && strpos($res['body'], '12.00') === false);

$cfg = kiosk_cfg($res['body']);
check('kiosk config JSON present', isset($cfg['api'], $cfg['csrf'], $cfg['kioskToken'], $cfg['initial']));
check('kiosk session persisted', (int)scalar('SELECT COUNT(*) FROM kiosk_sessions WHERE session_token = ?', [$cfg['kioskToken'] ?? '']) === 1);

$stockBefore = [
    1 => (int)scalar('SELECT stock_qty FROM products WHERE id = 1'),
    5 => (int)scalar('SELECT stock_qty FROM products WHERE id = 5'),
];
$auditBefore = (int)scalar('SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs');

// 2. Add to cart (browser sends only product_id + quantity, plus a spoofed price)
echo "\n== Kiosk cart ==\n";
$a = api($kioskCookie, $cfg, 'add', ['product_id' => 1, 'quantity' => 2, 'price' => '0.01']);
check('add water x2', $a['code'] === 200 && ($a['json']['ok'] ?? false) === true, $a['body']);
$cfg['csrf'] = $a['json']['csrf'] ?? $cfg['csrf'];
check('price comes from DB not client', abs((($a['json']['totals']['total'] ?? 0) - 40.0)) < 0.001, 'total=' . ($a['json']['totals']['total'] ?? '?'));

$b = api($kioskCookie, $cfg, 'add', ['product_id' => 5, 'quantity' => 1]);
check('add notebook x1', $b['code'] === 200 && abs(($b['json']['totals']['total'] ?? 0) - 160.0) < 0.001, $b['body']);
$orderId = (int)($b['json']['order']['id'] ?? 0);
check('building order created', $orderId > 0 && ($b['json']['order']['status'] ?? '') === 'building');
check('order number K-xxxxxx format', preg_match('/^K-\d{6}$/', (string)($b['json']['order']['order_no'] ?? '')) === 1, (string)($b['json']['order']['order_no'] ?? ''));

$over = api($kioskCookie, $cfg, 'add', ['product_id' => 3, 'quantity' => 99]);
check('over-stock add rejected', $over['code'] === 422 && isset($over['json']['error']), $over['body']);

$items = $b['json']['items'] ?? [];
$waterItemId = 0;
foreach ($items as $item) {
    if ((int)$item['product_id'] === 1) {
        $waterItemId = (int)$item['id'];
    }
}
$upd = api($kioskCookie, $cfg, 'update', ['item_id' => $waterItemId, 'quantity' => 3]);
check('update water qty to 3', $upd['code'] === 200 && abs(($upd['json']['totals']['total'] ?? 0) - 180.0) < 0.001, $upd['body']);

check('stock untouched while building', (int)scalar('SELECT stock_qty FROM products WHERE id = 1') === $stockBefore[1] && (int)scalar('SELECT stock_qty FROM products WHERE id = 5') === $stockBefore[5]);
check('no audit rows written while building', (int)scalar('SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs') === $auditBefore);

// 3. Submit to counter
echo "\n== Kiosk submit ==\n";
$noName = api($kioskCookie, $cfg, 'submit');
check('submit requires customer name', $noName['code'] === 422 && ($noName['json']['ok'] ?? true) === false, $noName['body']);

$sub = api($kioskCookie, $cfg, 'submit', ['customer_name' => 'Test Customer']);
check('submit succeeds', $sub['code'] === 200 && ($sub['json']['order']['status'] ?? '') === 'submitted', $sub['body']);
check('customer name saved on order', ($sub['json']['order']['customer_name'] ?? '') === 'Test Customer' && scalar('SELECT customer_name FROM kiosk_orders WHERE id = ?', [$orderId]) === 'Test Customer');
check('stock still untouched after submit', (int)scalar('SELECT stock_qty FROM products WHERE id = 1') === $stockBefore[1] && (int)scalar('SELECT stock_qty FROM products WHERE id = 5') === $stockBefore[5]);
check('submitted_at set in DB', scalar('SELECT submitted_at FROM kiosk_orders WHERE id = ?', [$orderId]) !== null);
check('no transaction created on submit', (int)scalar('SELECT COUNT(*) FROM transactions WHERE kiosk_order_id = ?', [$orderId]) === 0);

$addAfterSubmit = api($kioskCookie, $cfg, 'add', ['product_id' => 2, 'quantity' => 1]);
check('cannot add to submitted order', $addAfterSubmit['code'] === 409, $addAfterSubmit['body']);

$status = api($kioskCookie, $cfg, 'status', ['order_id' => $orderId], 'GET');
check('status poll shows submitted', $status['code'] === 200 && ($status['json']['order']['status'] ?? '') === 'submitted');

// ---------------------------------------------------------------------
// 4. Cashier queue
// ---------------------------------------------------------------------
echo "\n== Counter queue ==\n";
$login = login($cashierCookie, 'cashier1', 'admin123');
check('cashier login works', strpos($login['body'], 'Dashboard') !== false || strpos($login['body'], 'Counter') !== false, 'HTTP ' . $login['code']);

$queue = http($cashierCookie, 'GET', $base . 'counter/queue.php');
check('queue page loads', $queue['code'] === 200);
$orderNo = (string)scalar('SELECT order_no FROM kiosk_orders WHERE id = ?', [$orderId]);
check('queue lists the submitted order', strpos($queue['body'], $orderNo) !== false, $orderNo);
check('queue shows customer name', strpos($queue['body'], 'Test Customer') !== false);

$queueJson = http($cashierCookie, 'GET', $base . 'counter/queue.php?format=json');
$qj = json_decode($queueJson['body'], true);
$ids = array_map(static fn ($o) => (int)$o['id'], $qj['orders'] ?? []);
check('queue JSON contains order', $queueJson['code'] === 200 && in_array($orderId, $ids, true), $queueJson['body']);
check('queue JSON includes customer name', strpos($queueJson['body'], 'Test Customer') !== false);
check('queue JSON hides cost/supplier', strpos($queueJson['body'], 'cost_price') === false);

$proc = http($cashierCookie, 'GET', $base . 'counter/process.php?order=' . $orderId);
$procCsrf = csrf_from($proc['body']);
$itemIds = db()->query('SELECT id FROM kiosk_order_items WHERE order_id = ' . $orderId . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check('process page loads with live stock', $proc['code'] === 200 && strpos($proc['body'], 'Confirm payment') !== false && strpos($proc['body'], 'Live stock') !== false);
check('process page shows customer name', strpos($proc['body'], 'Test Customer') !== false);

// Confirm payment (cashier keeps the posted quantities as-is)
$qtyPost = [];
foreach ($itemIds as $iid) {
    $qtyPost[$iid] = (int)scalar('SELECT quantity FROM kiosk_order_items WHERE id = ?', [$iid]);
}
$confirm = http($cashierCookie, 'POST', $base . 'counter/process.php?order=' . $orderId, [
    'csrf_token'     => $procCsrf,
    'order_id'       => $orderId,
    'action'         => 'confirm',
    'payment_method' => 'card',
    'qty'            => $qtyPost,
], [], true);
check('confirm redirects to receipt', strpos($confirm['body'], 'Receipt') !== false && strpos($confirm['body'], 'Payment confirmed') !== false);
check('order status confirmed in DB', scalar('SELECT status FROM kiosk_orders WHERE id = ?', [$orderId]) === 'confirmed');
$transId = (int)scalar('SELECT id FROM transactions WHERE kiosk_order_id = ?', [$orderId]);
check('one transaction created', $transId > 0);
check('transaction total = 180.00', abs((float)scalar('SELECT total_amount FROM transactions WHERE id = ?', [$transId]) - 180.0) < 0.001);
check('transaction has 2 lines', (int)scalar('SELECT COUNT(*) FROM transaction_items WHERE transaction_id = ?', [$transId]) === 2);
check('stock deducted by trigger (water -3)', (int)scalar('SELECT stock_qty FROM products WHERE id = 1') === $stockBefore[1] - 3);
check('stock deducted by trigger (notebook -1)', (int)scalar('SELECT stock_qty FROM products WHERE id = 5') === $stockBefore[5] - 1);
$auditAfter = (int)scalar('SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs');
check('audit log written for both sale lines', $auditAfter === $auditBefore + 2, "before=$auditBefore after=$auditAfter");
check('audit rows reference the sale', (int)scalar("SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs WHERE change_type='sale' AND reference_type='sale' AND reference_id = ?", [$transId]) === 2);

$kioskStatus = api($kioskCookie, $cfg, 'status', ['order_id' => $orderId], 'GET');
check('kiosk poll sees confirmed', $kioskStatus['code'] === 200 && ($kioskStatus['json']['order']['status'] ?? '') === 'confirmed');
check('kiosk confirmed HTML has receipt status', strpos($kioskStatus['body'], 'confirmed') !== false);

// Double confirmation must fail (procedure locks / checks status)
$proc2 = http($cashierCookie, 'GET', $base . 'counter/process.php?order=' . $orderId);
$proc2Csrf = csrf_from($proc2['body']);
$again = http($cashierCookie, 'POST', $base . 'counter/process.php?order=' . $orderId, [
    'csrf_token'     => $proc2Csrf,
    'order_id'       => $orderId,
    'action'         => 'confirm',
    'payment_method' => 'cash',
], [], true);
check('double confirm creates no second transaction', (int)scalar('SELECT COUNT(*) FROM transactions WHERE kiosk_order_id = ?', [$orderId]) === 1);

// New order after confirmation
$new = api($kioskCookie, $cfg, 'new_cart');
check('new order starts after confirmation', $new['code'] === 200 && ($new['json']['order']['status'] ?? '') === 'building' && count($new['json']['items'] ?? []) === 0, $new['body']);

// ---------------------------------------------------------------------
// 5. Short-stock adjustment at the counter
// ---------------------------------------------------------------------
echo "\n== Short-stock handling ==\n";
$s1 = api($kioskCookie, $cfg, 'add', ['product_id' => 4, 'quantity' => 5]);
$shortOrderId = (int)($s1['json']['order']['id'] ?? 0);
$s2 = api($kioskCookie, $cfg, 'submit', ['customer_name' => 'Second Customer']);
check('second order submitted', $s2['code'] === 200 && ($s2['json']['order']['status'] ?? '') === 'submitted', $s2['body']);

// Simulate stock falling below the cart quantity (another sale consumed it).
db()->exec('UPDATE products SET stock_qty = 3 WHERE id = 4');

$proc3 = http($cashierCookie, 'GET', $base . 'counter/process.php?order=' . $shortOrderId);
$proc3Csrf = csrf_from($proc3['body']);
check('process page flags short stock', strpos($proc3['body'], 'Short') !== false);

$shortItemId = (int)scalar('SELECT id FROM kiosk_order_items WHERE order_id = ? AND product_id = 4', [$shortOrderId]);
$failConfirm = http($cashierCookie, 'POST', $base . 'counter/process.php?order=' . $shortOrderId, [
    'csrf_token'     => $proc3Csrf,
    'order_id'       => $shortOrderId,
    'action'         => 'confirm',
    'payment_method' => 'cash',
    'qty'            => [$shortItemId => 5],
], [], true);
check('confirm rejected when stock short', scalar('SELECT status FROM kiosk_orders WHERE id = ?', [$shortOrderId]) === 'submitted' && strpos($failConfirm['body'], 'in stock') !== false);

$proc4 = http($cashierCookie, 'GET', $base . 'counter/process.php?order=' . $shortOrderId);
$proc4Csrf = csrf_from($proc4['body']);
$okConfirm = http($cashierCookie, 'POST', $base . 'counter/process.php?order=' . $shortOrderId, [
    'csrf_token'     => $proc4Csrf,
    'order_id'       => $shortOrderId,
    'action'         => 'confirm',
    'payment_method' => 'mobile',
    'qty'            => [$shortItemId => 2],
], [], true);
check('reduced quantity confirms successfully', scalar('SELECT status FROM kiosk_orders WHERE id = ?', [$shortOrderId]) === 'confirmed' && strpos($okConfirm['body'], 'Payment confirmed') !== false);
check('stock deducted for reduced quantity', (int)scalar('SELECT stock_qty FROM products WHERE id = 4') === 1);
check('sale total matches adjusted qty (80.00)', abs((float)scalar('SELECT total_amount FROM transactions WHERE kiosk_order_id = ?', [$shortOrderId]) - 80.0) < 0.001);

// ---------------------------------------------------------------------
// 6. POS direct sale
// ---------------------------------------------------------------------
echo "\n== POS terminal ==\n";
$pos = http($cashierCookie, 'GET', $base . 'pos.php');
$posCsrf = csrf_from($pos['body']);
check('pos.php loads for cashier', $pos['code'] === 200 && strpos($pos['body'], 'Current sale') !== false && strpos($pos['body'], 'Mineral Water 500ml') !== false);
check('pos search by barcode works', strpos(http($cashierCookie, 'GET', $base . 'pos.php?q=1001002')['body'], 'Orange Juice 250ml') !== false);

$waterBefore = (int)scalar('SELECT stock_qty FROM products WHERE id = 1');
$juiceBefore = (int)scalar('SELECT stock_qty FROM products WHERE id = 2');
$txBefore = (int)scalar('SELECT COUNT(*) FROM transactions');

$checkout = http($cashierCookie, 'POST', $base . 'pos.php', [
    'csrf_token'     => $posCsrf,
    'action'         => 'checkout',
    'payment_method' => 'cash',
    'items'          => json_encode([
        ['product_id' => 1, 'quantity' => 2, 'price' => 0.01],
        ['product_id' => 2, 'quantity' => 1],
    ]),
], [], true);
check('POS sale completes with receipt', strpos($checkout['body'], 'Sale complete') !== false && strpos($checkout['body'], 'T-') !== false);
check('POS price from DB (2*20 + 35 = 75.00)', abs((float)scalar('SELECT total_amount FROM transactions ORDER BY id DESC LIMIT 1') - 75.0) < 0.001);
check('POS stock deducted by triggers', (int)scalar('SELECT stock_qty FROM products WHERE id = 1') === $waterBefore - 2 && (int)scalar('SELECT stock_qty FROM products WHERE id = 2') === $juiceBefore - 1);
check('POS writes audit rows', (int)scalar("SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs WHERE reference_type='sale' AND reference_id = (SELECT id FROM transactions ORDER BY id DESC LIMIT 1)") === 2);
check('POS transaction count +1', (int)scalar('SELECT COUNT(*) FROM transactions') === $txBefore + 1);

// POS oversell rejected
$pos2 = http($cashierCookie, 'GET', $base . 'pos.php');
$pos2Csrf = csrf_from($pos2['body']);
$txBefore2 = (int)scalar('SELECT COUNT(*) FROM transactions');
$oversell = http($cashierCookie, 'POST', $base . 'pos.php', [
    'csrf_token'     => $pos2Csrf,
    'action'         => 'checkout',
    'payment_method' => 'cash',
    'items'          => json_encode([['product_id' => 3, 'quantity' => 999]]),
], [], true);
check('POS oversell rejected without sale', (int)scalar('SELECT COUNT(*) FROM transactions') === $txBefore2 && strpos($oversell['body'], 'in stock') !== false);

// POS CSRF rejection
$txBefore3 = (int)scalar('SELECT COUNT(*) FROM transactions');
$badCsrf = http($cashierCookie, 'POST', $base . 'pos.php', [
    'csrf_token'     => 'deadbeef',
    'action'         => 'checkout',
    'payment_method' => 'cash',
    'items'          => json_encode([['product_id' => 1, 'quantity' => 1]]),
], [], true);
check('POS checkout without CSRF rejected', (int)scalar('SELECT COUNT(*) FROM transactions') === $txBefore3);

// Role checks
$cashierInventory = http($cashierCookie, 'GET', $base . 'inventory/products.php');
check('cashier blocked from inventory (403)', $cashierInventory['code'] === 403);

// Kiosk API ownership check: another kiosk session cannot read this order
$otherCookie = $tmp . '/e2e_kiosk2.cookies';
@unlink($otherCookie);
$otherPage = http($otherCookie, 'GET', $base . 'kiosk.php');
$otherCfg = kiosk_cfg($otherPage['body']);
$steal = api($otherCookie, $otherCfg, 'status', ['order_id' => $orderId], 'GET');
check('kiosk cannot read another session order', $steal['code'] === 404, $steal['body']);

echo "\nRESULT: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
