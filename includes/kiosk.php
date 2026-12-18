<?php
/**
 * Kiosk session and cart functions.
 *
 * A kiosk customer does not log in. The browser keeps a random token in a
 * cookie, and kiosk_sessions stores that token. Cart rows are kept in
 * kiosk_order_items. Building a cart never changes products.stock_qty; stock
 * is only reduced by counter/process.php when the cashier confirms the order.
 *
 * The browser sends a product id and a quantity. The price is always read from
 * the products table.
 */

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

const KIOSK_COOKIE_NAME = 'pos_kiosk_token';
const KIOSK_SESSION_LIFETIME = 7200;
const KIOSK_MAX_LINE_QTY = 99;

/**
 * A kiosk problem with a message that is safe to show to the customer.
 */
class KioskError extends RuntimeException
{
}

/** Accept only a 64 character hex token. */
function kiosk_normalize_token($value): string
{
    if (!is_string($value)) {
        return '';
    }

    $value = strtolower(trim($value));

    return preg_match('/^[a-f0-9]{64}$/', $value) === 1 ? $value : '';
}

/** Token sent by this browser: header first, then cookie. */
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

/** Save the token in a cookie. */
function kiosk_set_token_cookie(string $token): void
{
    if (headers_sent()) {
        return;
    }

    setcookie(KIOSK_COOKIE_NAME, $token, time() + KIOSK_SESSION_LIFETIME, '/');
    $_COOKIE[KIOSK_COOKIE_NAME] = $token;
}

/**
 * Resume this browser's kiosk session, or create a new one.
 */
function kiosk_session(bool $create = true): ?array
{
    $token = kiosk_token_from_request();

    if ($token !== '') {
        $session = db_row(
            "SELECT id, session_token, created_at, expires_at, status
               FROM kiosk_sessions
              WHERE session_token = " . db_escape($token) . "
                AND status = 'active'
                AND (expires_at IS NULL OR expires_at > NOW())
              LIMIT 1"
        );

        if ($session !== null) {
            kiosk_set_token_cookie($token);

            return $session;
        }
    }

    if (!$create) {
        return null;
    }

    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', time() + KIOSK_SESSION_LIFETIME);

    $id = db_insert(
        "INSERT INTO kiosk_sessions (session_token, expires_at, status)
         VALUES (" . db_escape($token) . ', ' . db_escape($expires) . ", 'active')"
    );

    kiosk_set_token_cookie($token);

    return db_row('SELECT id, session_token, created_at, expires_at, status
                     FROM kiosk_sessions WHERE id = ' . $id . ' LIMIT 1');
}

/** One kiosk order by id. */
function kiosk_order_by_id(int $orderId): ?array
{
    return db_row(
        'SELECT id, session_id, order_no, status, created_at, submitted_at,
                confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders WHERE id = ' . $orderId . ' LIMIT 1'
    );
}

/** The cart this session is still building, if there is one. */
function kiosk_current_order(int $sessionId, bool $create = false): ?array
{
    $order = db_row(
        "SELECT id, session_id, order_no, status, created_at, submitted_at,
                confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders
          WHERE session_id = " . $sessionId . " AND status = 'building'
          ORDER BY id DESC
          LIMIT 1"
    );

    if ($order !== null) {
        return $order;
    }

    return $create ? kiosk_new_order($sessionId) : null;
}

/** The most recent order of this session. */
function kiosk_latest_order(int $sessionId): ?array
{
    return db_row(
        'SELECT id, session_id, order_no, status, created_at, submitted_at,
                confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders
          WHERE session_id = ' . $sessionId . '
          ORDER BY id DESC
          LIMIT 1'
    );
}

/** An order that belongs to this session. */
function kiosk_order_for_session(int $orderId, int $sessionId): ?array
{
    return db_row(
        'SELECT id, session_id, order_no, status, created_at, submitted_at,
                confirmed_at, confirmed_by, total_amount
           FROM kiosk_orders
          WHERE id = ' . $orderId . ' AND session_id = ' . $sessionId . '
          LIMIT 1'
    );
}

/**
 * Start a new cart, or return the one already open.
 *
 * The order number is only known after the row has an id, so a temporary
 * number is inserted first and replaced with K-000123 straight after.
 */
function kiosk_new_order(int $sessionId): array
{
    $existing = kiosk_current_order($sessionId, false);
    if ($existing !== null) {
        return $existing;
    }

    $temporary = 'P' . bin2hex(random_bytes(8));

    $orderId = db_insert(
        "INSERT INTO kiosk_orders (session_id, order_no, status, total_amount)
         VALUES (" . $sessionId . ', ' . db_escape($temporary) . ", 'building', 0.00)"
    );

    db_query(
        "UPDATE kiosk_orders
            SET order_no = CONCAT('K-', LPAD(id, 6, '0'))
          WHERE id = " . $orderId
    );

    $order = kiosk_order_by_id($orderId);
    if ($order === null) {
        throw new KioskError('Could not start a new kiosk order. Please try again.');
    }

    return $order;
}

/** Cart lines joined with the product row. */
function kiosk_cart_items(int $orderId): array
{
    return db_rows(
        'SELECT koi.id, koi.product_id, koi.quantity, koi.unit_price,
                p.sku, p.name, p.stock_qty, p.is_active
           FROM kiosk_order_items koi
           JOIN products p ON p.id = koi.product_id
          WHERE koi.order_id = ' . $orderId . '
          ORDER BY koi.id'
    );
}

/** Keep the total shown on the kiosk in step with the cart. */
function kiosk_sync_total(int $orderId): void
{
    db_query(
        'UPDATE kiosk_orders
            SET total_amount = COALESCE(
                (SELECT SUM(unit_price * quantity)
                   FROM kiosk_order_items
                  WHERE order_id = ' . $orderId . '), 0)
          WHERE id = ' . $orderId
    );
}

/** Add units of one product to the cart. */
function kiosk_add_item(int $orderId, int $productId, int $quantity): void
{
    if ($quantity < 1 || $quantity > KIOSK_MAX_LINE_QTY) {
        throw new KioskError('Choose a quantity between 1 and ' . KIOSK_MAX_LINE_QTY . '.');
    }

    $product = db_row(
        'SELECT id, name, price, stock_qty, is_active FROM products
          WHERE id = ' . $productId . ' LIMIT 1'
    );

    if ($product === null) {
        throw new KioskError('That product is no longer available.');
    }
    if ((int)$product['is_active'] !== 1) {
        throw new KioskError('"' . $product['name'] . '" is not available today.');
    }

    $stock = (int)$product['stock_qty'];
    if ($stock < 1) {
        throw new KioskError('"' . $product['name'] . '" is out of stock.');
    }

    $existing = db_row(
        'SELECT id, quantity FROM kiosk_order_items
          WHERE order_id = ' . $orderId . ' AND product_id = ' . $productId . ' LIMIT 1'
    );

    $newQuantity = $quantity + ($existing !== null ? (int)$existing['quantity'] : 0);

    if ($newQuantity > $stock) {
        throw new KioskError('Only ' . $stock . ' unit(s) of "' . $product['name'] . '" are available.');
    }

    if ($existing !== null) {
        db_query(
            'UPDATE kiosk_order_items
                SET quantity = ' . $newQuantity . ',
                    unit_price = ' . db_escape($product['price']) . '
              WHERE id = ' . (int)$existing['id']
        );
    } else {
        db_query(
            "INSERT INTO kiosk_order_items (order_id, product_id, quantity, unit_price)
             VALUES (" . $orderId . ', ' . $productId . ', ' . $quantity . ', '
             . db_escape($product['price']) . ')'
        );
    }

    kiosk_sync_total($orderId);
}

/** Set one cart line to an exact quantity. Zero removes the line. */
function kiosk_set_item_quantity(int $orderId, int $itemId, int $quantity): void
{
    if ($quantity < 0 || $quantity > KIOSK_MAX_LINE_QTY) {
        throw new KioskError('Choose a quantity between 0 and ' . KIOSK_MAX_LINE_QTY . '.');
    }

    $item = db_row(
        'SELECT koi.id, koi.product_id, p.name, p.price, p.stock_qty, p.is_active
           FROM kiosk_order_items koi
           JOIN products p ON p.id = koi.product_id
          WHERE koi.id = ' . $itemId . ' AND koi.order_id = ' . $orderId . '
          LIMIT 1'
    );

    if ($item === null) {
        throw new KioskError('That cart item no longer exists.');
    }

    if ($quantity === 0) {
        db_query('DELETE FROM kiosk_order_items WHERE id = ' . $itemId);
        kiosk_sync_total($orderId);

        return;
    }

    if ((int)$item['is_active'] !== 1) {
        throw new KioskError('"' . $item['name'] . '" is not available today. Remove it from your cart.');
    }

    $stock = (int)$item['stock_qty'];
    if ($quantity > $stock) {
        throw new KioskError('Only ' . $stock . ' unit(s) of "' . $item['name'] . '" are available.');
    }

    db_query(
        'UPDATE kiosk_order_items
            SET quantity = ' . $quantity . ',
                unit_price = ' . db_escape($item['price']) . '
          WHERE id = ' . $itemId
    );

    kiosk_sync_total($orderId);
}

/** Empty the cart. Stock is not touched. */
function kiosk_clear_cart(int $orderId): void
{
    db_query('DELETE FROM kiosk_order_items WHERE order_id = ' . $orderId);
    kiosk_sync_total($orderId);
}

/**
 * Send the cart to the counter.
 *
 * Stock is still untouched here. The order becomes 'submitted' and appears in
 * the cashier queue.
 */
function kiosk_submit_order(int $orderId, int $sessionId): array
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

    // Refresh the price snapshot from the products table.
    db_query(
        'UPDATE kiosk_order_items koi
           JOIN products p ON p.id = koi.product_id
            SET koi.unit_price = p.price
          WHERE koi.order_id = ' . $orderId
    );
    kiosk_sync_total($orderId);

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

    db_query(
        "UPDATE kiosk_orders
            SET status = 'submitted', submitted_at = NOW()
          WHERE id = " . $orderId
    );

    $updated = kiosk_order_for_session($orderId, $sessionId);
    if ($updated === null || $updated['status'] !== 'submitted') {
        throw new KioskError('This order could not be sent to the counter. Please try again.');
    }

    return $updated;
}

/**
 * Data for the kiosk JavaScript.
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
            'token' => (string)$session['session_token'],
        ],
        'order' => $order === null ? null : [
            'id'           => (int)$order['id'],
            'order_no'     => (string)$order['order_no'],
            'status'       => (string)$order['status'],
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
        'server_time' => date('c'),
    ];
}
