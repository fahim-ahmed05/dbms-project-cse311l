<?php
/**
 * Public kiosk session & cart helpers.
 *
 * Owner: Ariful Anam Afridi (kiosk UI, cart AJAX, counter queue, POS).
 *
 * Rules enforced here (AGENTS.md §5):
 *   - A kiosk is anonymous: identity is `kiosk_sessions.session_token`, kept in
 *     an HttpOnly cookie and mirrored to localStorage by the browser.
 *   - Cart rows live in `kiosk_order_items` and NEVER touch `products.stock_qty`.
 *   - The browser sends only product_id + quantity. Every price is read from
 *     `products.price` here, never from the request.
 *   - Submission is delegated to `sp_submit_kiosk_order`; confirmation to
 *     `sp_confirm_kiosk_order` (see counter/process.php). Neither is wrapped in
 *     a PHP transaction because both procedures own theirs.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

/** Cookie that carries the kiosk session token. */
const KIOSK_COOKIE_NAME = 'pos_kiosk_token';

/** Lifetime of one anonymous kiosk session (seconds). */
const KIOSK_SESSION_LIFETIME = 7200;

/** Largest quantity a customer may put on a single line. */
const KIOSK_MAX_LINE_QTY = 99;

/** Longest customer name / reference the cashier queue accepts. */
const KIOSK_MAX_NAME_LEN = 60;

/**
 * A user-facing kiosk problem. The message is safe to show on screen.
 */
class KioskError extends RuntimeException
{
}

/**
 * Accept only a 64-character lowercase hex token.
 *
 * @param mixed $value
 */
function kiosk_normalize_token($value): string
{
    if (!is_string($value)) {
        return '';
    }

    $value = strtolower(trim($value));

    return preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : '';
}

/**
 * Kiosk token sent by this browser: header first (localStorage mirror), then
 * the HttpOnly cookie.
 */
/**
 * Clean the customer name / reference typed on the kiosk. HTML is escaped when
 * shown; this only trims and collapses repeated whitespace.
 *
 * @param mixed $value
 */
function kiosk_clean_customer_name($value): string
{
    if (!is_string($value)) {
        return '';
    }

    $trimmed = trim($value);
    $collapsed = preg_replace('/\s+/u', ' ', $trimmed);

    return is_string($collapsed) ? $collapsed : $trimmed;
}

/**
 * Let the cashier find the right customer in the queue. Required before the
 * customer sends the cart to the counter.
 */
function kiosk_valid_customer_name(string $value): string
{
    $name = kiosk_clean_customer_name($value);
    if ($name === '') {
        throw new KioskError('Enter your name or a short reference (for example "Rahim" or "blue shirt") so the cashier can find your order.');
    }

    $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($length > KIOSK_MAX_NAME_LEN) {
        throw new KioskError('Keep your name or reference to ' . KIOSK_MAX_NAME_LEN . ' characters or fewer.');
    }

    return $name;
}

function kiosk_token_from_request(): string
{
    foreach ([$_SERVER['HTTP_X_KIOSK_TOKEN'] ?? '', $_COOKIE[KIOSK_COOKIE_NAME] ?? ''] as $candidate) {
        $token = kiosk_normalize_token($candidate);
        if ($token !== '') {
            return $token;
        }
    }

    return '';
}

/**
 * Persist the token in a hardened cookie. Called before any output is sent.
 */
function kiosk_set_token_cookie(string $token): void
{
    if (headers_sent()) {
        return;
    }

    setcookie(KIOSK_COOKIE_NAME, $token, [
        'expires'  => time() + KIOSK_SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    $_COOKIE[KIOSK_COOKIE_NAME] = $token;
}

/**
 * Which physical kiosk is this? `?kiosk=KIOSK-02` on first load, otherwise the
 * configured default.
 */
function kiosk_code_from_request(): string
{
    $requested = strtoupper(trim((string)($_GET['kiosk'] ?? $_POST['kiosk_code'] ?? '')));
    if (preg_match('/^[A-Z0-9-]{3,20}$/', $requested) === 1) {
        return $requested;
    }

    $config = function_exists('app_config') ? app_config() : [];
    $configured = strtoupper(trim((string)($config['kiosk_code'] ?? '')));

    return preg_match('/^[A-Z0-9-]{3,20}$/', $configured) === 1 ? $configured : 'KIOSK-01';
}

/**
 * Resume the browser's active kiosk session, or create a fresh anonymous one.
 *
 * @return array{id:int,kiosk_code:string,session_token:string,created_at:string,expires_at:?string,status:string}
 */
function kiosk_session(bool $create = true): ?array
{
    $store = db_store();
    $token = kiosk_token_from_request();

    if ($token !== '') {
        $stmt = $store->prepare(
            "SELECT id, kiosk_code, session_token, created_at, expires_at, status
               FROM kiosk_sessions
              WHERE session_token = ?
                AND status = 'active'
                AND (expires_at IS NULL OR expires_at > NOW())
              LIMIT 1"
        );
        $stmt->execute([$token]);
        $session = $stmt->fetch();

        if ($session !== false) {
            kiosk_set_token_cookie($token);

            return $session;
        }
    }

    if (!$create) {
        return null;
    }

    $token = bin2hex(random_bytes(32));
    $kioskCode = kiosk_code_from_request();
    $expiresAt = date('Y-m-d H:i:s', time() + KIOSK_SESSION_LIFETIME);

    $store->prepare(
        'INSERT INTO kiosk_sessions (kiosk_code, session_token, expires_at, status)
         VALUES (?, ?, ?, ?)'
    )->execute([$kioskCode, $token, $expiresAt, 'active']);

    kiosk_set_token_cookie($token);

    $stmt = $store->prepare(
        'SELECT id, kiosk_code, session_token, created_at, expires_at, status
           FROM kiosk_sessions WHERE id = ? LIMIT 1'
    );
    $stmt->execute([(int)$store->lastInsertId()]);

    return $stmt->fetch() ?: null;
}

/**
 * One kiosk order row by primary key.
 */
function kiosk_order_by_id(int $orderId): ?array
{
    $stmt = db_store()->prepare(
        'SELECT id, session_id, order_no, customer_name, status, created_at,
                submitted_at, confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$orderId]);

    return $stmt->fetch() ?: null;
}

/**
 * The cart the customer is still building for this kiosk session, if any.
 */
function kiosk_current_order(int $sessionId, bool $create = false): ?array
{
    $stmt = db_store()->prepare(
        "SELECT id, session_id, order_no, customer_name, status, created_at,
                submitted_at, confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders
          WHERE session_id = ? AND status = 'building'
          ORDER BY id DESC
          LIMIT 1"
    );
    $stmt->execute([$sessionId]);
    $order = $stmt->fetch();

    if ($order !== false) {
        return $order;
    }

    return $create ? kiosk_new_order($sessionId) : null;
}

/**
 * Most recent order of any status for this session (used to keep showing a
 * submitted/confirmed order on the kiosk screen).
 */
function kiosk_latest_order(int $sessionId): ?array
{
    $stmt = db_store()->prepare(
        'SELECT id, session_id, order_no, customer_name, status, created_at,
                submitted_at, confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders
          WHERE session_id = ?
          ORDER BY id DESC
          LIMIT 1'
    );
    $stmt->execute([$sessionId]);

    return $stmt->fetch() ?: null;
}

/**
 * A specific order, but only when it belongs to this kiosk session.
 */
function kiosk_order_for_session(int $orderId, int $sessionId): ?array
{
    $stmt = db_store()->prepare(
        'SELECT id, session_id, order_no, customer_name, status, created_at,
                submitted_at, confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders
          WHERE id = ? AND session_id = ?
          LIMIT 1'
    );
    $stmt->execute([$orderId, $sessionId]);

    return $stmt->fetch() ?: null;
}

/**
 * Start a fresh `building` order (or return the one already open).
 *
 * `kiosk_orders.order_no` is NOT NULL UNIQUE, so a temporary unique value is
 * written first and then replaced by the human-readable `K-000123` number. The
 * submit procedure keeps a non-empty order number as it is.
 */
function kiosk_new_order(int $sessionId): array
{
    return db_transaction(static function (PDO $pdo) use ($sessionId): array {
        $stmt = $pdo->prepare(
            "SELECT id FROM kiosk_orders
              WHERE session_id = ? AND status = 'building'
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$sessionId]);
        $existingId = $stmt->fetchColumn();

        if ($existingId !== false) {
            $order = kiosk_order_by_id((int)$existingId);
            if ($order !== null) {
                return $order;
            }
        }

        $temporary = 'P' . bin2hex(random_bytes(8));

        $pdo->prepare(
            "INSERT INTO kiosk_orders (session_id, order_no, status, total_amount)
             VALUES (?, ?, 'building', 0.00)"
        )->execute([$sessionId, $temporary]);

        $orderId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "UPDATE kiosk_orders
                SET order_no = CONCAT('K-', LPAD(id, 6, '0'))
              WHERE id = ?"
        )->execute([$orderId]);

        $order = kiosk_order_by_id($orderId);
        if ($order === null) {
            throw new KioskError('Could not start a new kiosk order. Please try again.');
        }

        return $order;
    });
}

/**
 * Cart lines with the live product row (stock is used for validation only).
 *
 * @return array<int, array<string, mixed>>
 */
function kiosk_cart_items(int $orderId): array
{
    $stmt = db_store()->prepare(
        'SELECT koi.id, koi.product_id, koi.quantity, koi.unit_price,
                p.sku, p.name, p.stock_qty, p.is_active
           FROM kiosk_order_items koi
           JOIN products p ON p.id = koi.product_id
          WHERE koi.order_id = ?
          ORDER BY koi.id'
    );
    $stmt->execute([$orderId]);

    return $stmt->fetchAll();
}

/**
 * Keep `kiosk_orders.total_amount` in step with the cart. The confirmation
 * procedure re-computes the real total from the line snapshots, so this column
 * is only the figure shown to the customer and the cashier queue.
 */
function kiosk_sync_total(PDO $pdo, int $orderId): void
{
    $pdo->prepare(
        'UPDATE kiosk_orders
            SET total_amount = COALESCE(
                (SELECT SUM(unit_price * quantity)
                   FROM kiosk_order_items
                  WHERE order_id = ?), 0)
          WHERE id = ?'
    )->execute([$orderId, $orderId]);
}

/**
 * Add units of one product to the open cart. The price always comes from the
 * products table, never from the browser.
 */
function kiosk_add_item(int $orderId, int $productId, int $quantity): void
{
    if ($quantity < 1 || $quantity > KIOSK_MAX_LINE_QTY) {
        throw new KioskError('Choose a quantity between 1 and ' . KIOSK_MAX_LINE_QTY . '.');
    }

    db_transaction(static function (PDO $pdo) use ($orderId, $productId, $quantity): void {
        $stmt = $pdo->prepare(
            'SELECT id, name, price, stock_qty, is_active FROM products WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$productId]);
        $product = $stmt->fetch();

        if ($product === false) {
            throw new KioskError('That product is no longer available.');
        }
        if ((int)$product['is_active'] !== 1) {
            throw new KioskError('"' . $product['name'] . '" is not available today.');
        }

        $stock = (int)$product['stock_qty'];
        if ($stock < 1) {
            throw new KioskError('"' . $product['name'] . '" is out of stock.');
        }

        $stmt = $pdo->prepare(
            'SELECT id, quantity FROM kiosk_order_items
              WHERE order_id = ? AND product_id = ? LIMIT 1'
        );
        $stmt->execute([$orderId, $productId]);
        $existing = $stmt->fetch();

        $newQuantity = $quantity + ($existing !== false ? (int)$existing['quantity'] : 0);

        if ($newQuantity > $stock) {
            throw new KioskError('Only ' . $stock . ' unit(s) of "' . $product['name'] . '" are available.');
        }

        if ($existing !== false) {
            $pdo->prepare(
                'UPDATE kiosk_order_items SET quantity = ?, unit_price = ? WHERE id = ?'
            )->execute([$newQuantity, $product['price'], (int)$existing['id']]);
        } else {
            $pdo->prepare(
                'INSERT INTO kiosk_order_items (order_id, product_id, quantity, unit_price)
                 VALUES (?, ?, ?, ?)'
            )->execute([$orderId, $productId, $quantity, $product['price']]);
        }

        kiosk_sync_total($pdo, $orderId);
    });
}

/**
 * Set one cart line to an exact quantity (0 removes the line).
 */
function kiosk_set_item_quantity(int $orderId, int $itemId, int $quantity): void
{
    if ($quantity < 0 || $quantity > KIOSK_MAX_LINE_QTY) {
        throw new KioskError('Choose a quantity between 0 and ' . KIOSK_MAX_LINE_QTY . '.');
    }

    db_transaction(static function (PDO $pdo) use ($orderId, $itemId, $quantity): void {
        $stmt = $pdo->prepare(
            'SELECT koi.id, koi.product_id, p.name, p.price, p.stock_qty, p.is_active
               FROM kiosk_order_items koi
               JOIN products p ON p.id = koi.product_id
              WHERE koi.id = ? AND koi.order_id = ?
              LIMIT 1'
        );
        $stmt->execute([$itemId, $orderId]);
        $item = $stmt->fetch();

        if ($item === false) {
            throw new KioskError('That cart item no longer exists.');
        }

        if ($quantity === 0) {
            $pdo->prepare('DELETE FROM kiosk_order_items WHERE id = ?')->execute([$itemId]);
            kiosk_sync_total($pdo, $orderId);
            return;
        }

        if ((int)$item['is_active'] !== 1) {
            throw new KioskError('"' . $item['name'] . '" is not available today. Remove it from your cart.');
        }

        $stock = (int)$item['stock_qty'];
        if ($quantity > $stock) {
            throw new KioskError('Only ' . $stock . ' unit(s) of "' . $item['name'] . '" are available.');
        }

        $pdo->prepare(
            'UPDATE kiosk_order_items SET quantity = ?, unit_price = ? WHERE id = ?'
        )->execute([$quantity, $item['price'], $itemId]);

        kiosk_sync_total($pdo, $orderId);
    });
}

/**
 * Empty the open cart (still no stock movement).
 */
function kiosk_clear_cart(int $orderId): void
{
    db_transaction(static function (PDO $pdo) use ($orderId): void {
        $pdo->prepare('DELETE FROM kiosk_order_items WHERE order_id = ?')->execute([$orderId]);
        kiosk_sync_total($pdo, $orderId);
    });
}

/**
 * Send the open cart to the counter.
 *
 * Stock is still untouched: the procedure only assigns the order number and
 * flips the status to `submitted` (AGENTS.md §5 rule 1).
 */
function kiosk_submit_order(int $orderId, int $sessionId, string $customerName): array
{
    $order = kiosk_order_for_session($orderId, $sessionId);
    if ($order === null) {
        throw new KioskError('This kiosk order could not be found.');
    }
    if ($order['status'] !== 'building') {
        throw new KioskError('This order has already been sent to the counter.');
    }

    $items = kiosk_cart_items($orderId);
    if ($items === []) {
        throw new KioskError('Add at least one item before sending your order.');
    }

    $customerName = kiosk_valid_customer_name($customerName);

    // Save the counter reference and refresh the price snapshot from the
    // database, then re-read the lines.
    db_transaction(static function (PDO $pdo) use ($orderId, $customerName): void {
        $pdo->prepare(
            'UPDATE kiosk_orders SET customer_name = ? WHERE id = ?'
        )->execute([$customerName, $orderId]);

        $pdo->prepare(
            'UPDATE kiosk_order_items koi
               JOIN products p ON p.id = koi.product_id
                SET koi.unit_price = p.price
              WHERE koi.order_id = ?'
        )->execute([$orderId]);

        kiosk_sync_total($pdo, $orderId);
    });

    $items = kiosk_cart_items($orderId);

    foreach ($items as $item) {
        if ((int)$item['is_active'] !== 1) {
            throw new KioskError('"' . $item['name'] . '" is no longer available. Please remove it from your cart.');
        }
        if ((int)$item['stock_qty'] < (int)$item['quantity']) {
            $left = max(0, (int)$item['stock_qty']);
            throw new KioskError('Only ' . $left . ' unit(s) of "' . $item['name'] . '" are left. Please update your cart.');
        }
    }

    try {
        // The procedure owns its transaction; never wrap this CALL in one.
        $stmt = db_store()->prepare('CALL sp_submit_kiosk_order(?)');
        $stmt->execute([$orderId]);
        $stmt->closeCursor();
    } catch (PDOException $e) {
        error_log('sp_submit_kiosk_order failed: ' . $e->getMessage());
        throw new KioskError('This order could not be sent to the counter. Please check your cart and try again.');
    }

    $updated = kiosk_order_for_session($orderId, $sessionId);
    if ($updated === null || $updated['status'] !== 'submitted') {
        throw new KioskError('This order could not be sent to the counter. Please try again.');
    }

    return $updated;
}

/**
 * JSON-friendly snapshot of the cart (or the last order) for the kiosk UI.
 *
 * @param array<int, array<string, mixed>> $items
 * @return array<string, mixed>
 */
function kiosk_cart_payload(?array $order, array $items, array $session): array
{
    $total = 0.0;
    $units = 0;
    $lines = [];

    foreach ($items as $item) {
        $quantity = (int)$item['quantity'];
        $price = (float)$item['unit_price'];
        $lineTotal = round($price * $quantity, 2);

        $total += $lineTotal;
        $units += $quantity;

        $lines[] = [
            'id'         => (int)$item['id'],
            'product_id' => (int)$item['product_id'],
            'sku'        => (string)$item['sku'],
            'name'       => (string)$item['name'],
            'quantity'   => $quantity,
            'unit_price' => $price,
            'line_total' => $lineTotal,
            'available'  => (int)$item['stock_qty'],
            'is_active'  => (int)$item['is_active'] === 1,
        ];
    }

    return [
        'session' => [
            'id'    => (int)$session['id'],
            'code'  => (string)$session['kiosk_code'],
            'token' => (string)$session['session_token'],
        ],
        'order' => $order === null ? null : [
            'id'            => (int)$order['id'],
            'order_no'      => (string)$order['order_no'],
            'customer_name' => (string)($order['customer_name'] ?? ''),
            'status'        => (string)$order['status'],
            'created_at'   => $order['created_at'],
            'submitted_at' => $order['submitted_at'],
            'confirmed_at' => $order['confirmed_at'],
            'total_amount' => (float)$order['total_amount'],
        ],
        'items'  => $lines,
        'totals' => [
            'item_count'  => count($lines),
            'total_units' => $units,
            'total'       => round($total, 2),
        ],
        'csrf'        => csrf_token(),
        'server_time' => date('c'),
    ];
}

/**
 * CSRF check for the anonymous kiosk: accepts the token from the form body or
 * the `X-CSRF-Token` header.
 */
function kiosk_verify_csrf(): bool
{
    $sent = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $known = $_SESSION['csrf_token'] ?? '';

    return is_string($sent)
        && is_string($known)
        && $known !== ''
        && hash_equals($known, $sent);
}
