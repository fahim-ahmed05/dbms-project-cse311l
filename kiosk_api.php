<?php
/**
 * Kiosk cart AJAX endpoint (JSON).
 *
 * Owner: Ariful Anam Afridi.
 *
 * Actions
 *   GET  ?action=cart      current cart / last order snapshot
 *   GET  ?action=status    status of one order of this kiosk session
 *   POST action=add        product_id, quantity
 *   POST action=update     item_id, quantity
 *   POST action=remove     item_id
 *   POST action=clear      empty the open cart
 *   POST action=submit     send the open cart to the counter (customer_name required)
 *   POST action=new_cart   start a fresh order after a confirmed/cancelled one
 *
 * The browser only ever sends ids and quantities; prices are read from the
 * database inside includes/kiosk.php.
 */

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/kiosk.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

/**
 * Send a JSON error response and stop.
 *
 * @param array<string, mixed> $extra
 */
function kiosk_api_fail(string $message, int $status = 400, array $extra = []): void
{
    http_response_code($status);
    echo json_encode(array_merge(['ok' => false, 'error' => $message], $extra));
    exit;
}

/**
 * Send a JSON success response and stop.
 *
 * @param array<string, mixed> $payload
 */
function kiosk_api_ok(array $payload): void
{
    echo json_encode(array_merge(['ok' => true], $payload));
    exit;
}

$action = input_string($_REQUEST, 'action');
$postActions = ['add', 'update', 'remove', 'clear', 'submit', 'new_cart'];

if ($action === '') {
    kiosk_api_fail('No kiosk action was requested.', 400);
}

if (in_array($action, $postActions, true)) {
    if (!is_post()) {
        kiosk_api_fail('This action must be sent with POST.', 405);
    }
    if (!kiosk_verify_csrf()) {
        kiosk_api_fail('Your security token expired. Please refresh the kiosk page.', 419);
    }
}

try {
    $session = kiosk_session(true);
    if ($session === null) {
        kiosk_api_fail('The kiosk session could not be started.', 500);
    }

    $sessionId = (int)$session['id'];
    $building = kiosk_current_order($sessionId, false);

    switch ($action) {
        case 'cart':
            $order = $building ?? kiosk_latest_order($sessionId);
            $items = $order !== null ? kiosk_cart_items((int)$order['id']) : [];
            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        case 'add':
            $productId = (int)($_POST['product_id'] ?? 0);
            $quantity = (int)($_POST['quantity'] ?? 1);

            if ($productId <= 0) {
                kiosk_api_fail('Choose a product to add.', 422);
            }

            if ($building === null) {
                $latest = kiosk_latest_order($sessionId);
                if ($latest !== null && $latest['status'] === 'submitted') {
                    kiosk_api_fail(
                        'Order ' . $latest['order_no'] . ' is already at the counter. Please collect it before starting a new order.',
                        409,
                        ['order' => [
                            'id'       => (int)$latest['id'],
                            'order_no' => (string)$latest['order_no'],
                            'status'   => (string)$latest['status'],
                        ]]
                    );
                }
                $building = kiosk_new_order($sessionId);
            }

            kiosk_add_item((int)$building['id'], $productId, $quantity);

            $order = kiosk_order_by_id((int)$building['id']);
            $items = $order !== null ? kiosk_cart_items((int)$order['id']) : [];
            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        case 'update':
            $itemId = (int)($_POST['item_id'] ?? 0);
            $quantity = (int)($_POST['quantity'] ?? 0);

            if ($building === null) {
                kiosk_api_fail('There is no open cart to update.', 409);
            }
            if ($itemId <= 0) {
                kiosk_api_fail('Choose a cart item to update.', 422);
            }

            kiosk_set_item_quantity((int)$building['id'], $itemId, $quantity);

            $order = kiosk_order_by_id((int)$building['id']);
            $items = $order !== null ? kiosk_cart_items((int)$order['id']) : [];
            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        case 'remove':
            $itemId = (int)($_POST['item_id'] ?? 0);

            if ($building === null) {
                kiosk_api_fail('There is no open cart to update.', 409);
            }
            if ($itemId <= 0) {
                kiosk_api_fail('Choose a cart item to remove.', 422);
            }

            kiosk_set_item_quantity((int)$building['id'], $itemId, 0);

            $order = kiosk_order_by_id((int)$building['id']);
            $items = $order !== null ? kiosk_cart_items((int)$order['id']) : [];
            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        case 'clear':
            if ($building === null) {
                kiosk_api_fail('There is no open cart to clear.', 409);
            }

            kiosk_clear_cart((int)$building['id']);

            $order = kiosk_order_by_id((int)$building['id']);
            $items = $order !== null ? kiosk_cart_items((int)$order['id']) : [];
            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        case 'submit':
            if ($building === null) {
                kiosk_api_fail('There is no open cart to send to the counter.', 409);
            }

            $customerName = input_string($_POST, 'customer_name');
            $submitted = kiosk_submit_order((int)$building['id'], $sessionId, $customerName);
            $items = kiosk_cart_items((int)$submitted['id']);

            kiosk_api_ok(kiosk_cart_payload($submitted, $items, $session));
            break;

        case 'new_cart':
            $order = kiosk_new_order($sessionId);
            $items = kiosk_cart_items((int)$order['id']);

            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        case 'status':
            $orderId = (int)($_REQUEST['order_id'] ?? 0);
            if ($orderId <= 0) {
                kiosk_api_fail('No order was specified.', 422);
            }

            $order = kiosk_order_for_session($orderId, $sessionId);
            if ($order === null) {
                kiosk_api_fail('That order does not belong to this kiosk.', 404);
            }

            $items = kiosk_cart_items($orderId);
            kiosk_api_ok(kiosk_cart_payload($order, $items, $session));
            break;

        default:
            kiosk_api_fail('Unknown kiosk action.', 400);
    }
} catch (KioskError $e) {
    kiosk_api_fail($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('Kiosk API failure: ' . $e->getMessage());
    kiosk_api_fail('The kiosk is temporarily unavailable. Please ask a staff member for help.', 500);
}
