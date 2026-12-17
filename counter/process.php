<?php
/**
 * Counter — process one kiosk order.
 *
 * Owner: Ariful Anam Afridi.
 *
 * Cashier reviews live stock, may adjust/remove short items, picks a payment
 * method and confirms. Confirmation is delegated to
 * `sp_confirm_kiosk_order(order_id, cashier_id, payment_method)` which owns its
 * transaction (AGENTS.md §5 rule 3) — the CALL is never wrapped in
 * beginTransaction(). The procedure creates the sale, fires the stock triggers
 * and marks the kiosk order confirmed atomically.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$allowedRoles = ['cashier', 'manager', 'admin'];
$user = require_role($allowedRoles);
$store = db_store();

/**
 * One kiosk order with its kiosk code and confirming cashier.
 */
function process_load_order(PDO $store, int $orderId): ?array
{
    $stmt = $store->prepare(
        'SELECT ko.id, ko.session_id, ko.order_no, ko.customer_name, ko.status,
                ko.created_at, ko.submitted_at, ko.confirmed_at, ko.confirmed_by,
                ko.total_amount, ks.kiosk_code, u.full_name AS cashier_name
           FROM kiosk_orders ko
           JOIN kiosk_sessions ks ON ks.id = ko.session_id
           LEFT JOIN users u ON u.id = ko.confirmed_by
          WHERE ko.id = ?
          LIMIT 1'
    );
    $stmt->execute([$orderId]);

    return $stmt->fetch() ?: null;
}

/**
 * Cart lines with live product data (stock, active flag, current price).
 *
 * @return array<int, array<string, mixed>>
 */
function process_load_items(PDO $store, int $orderId): array
{
    $stmt = $store->prepare(
        'SELECT koi.id, koi.product_id, koi.quantity, koi.unit_price,
                p.sku, p.name, p.price AS current_price, p.stock_qty, p.is_active
           FROM kiosk_order_items koi
           JOIN products p ON p.id = koi.product_id
          WHERE koi.order_id = ?
          ORDER BY koi.id ASC'
    );
    $stmt->execute([$orderId]);

    return $stmt->fetchAll();
}

/**
 * Keep kiosk_orders.total_amount aligned with the adjusted cart.
 */
function process_sync_total(PDO $pdo, int $orderId): void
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
 * Receipt created by sp_confirm_kiosk_order for this kiosk order.
 */
function process_load_receipt(PDO $store, int $orderId): ?array
{
    $stmt = $store->prepare(
        'SELECT t.id, t.trans_no, t.subtotal, t.discount_amount, t.total_amount,
                t.payment_method, t.trans_date, u.full_name AS cashier_name
           FROM transactions t
           JOIN users u ON u.id = t.cashier_id
          WHERE t.kiosk_order_id = ?
          ORDER BY t.id DESC
          LIMIT 1'
    );
    $stmt->execute([$orderId]);
    $transaction = $stmt->fetch();

    if ($transaction === false) {
        return null;
    }

    $itemsStmt = $store->prepare(
        'SELECT ti.product_id, ti.quantity, ti.unit_price, ti.line_total,
                p.name, p.sku
           FROM transaction_items ti
           JOIN products p ON p.id = ti.product_id
          WHERE ti.transaction_id = ?
          ORDER BY ti.id ASC'
    );
    $itemsStmt->execute([(int)$transaction['id']]);
    $transaction['items'] = $itemsStmt->fetchAll();

    return $transaction;
}

$orderId = (int)($_GET['order'] ?? $_POST['order_id'] ?? 0);
if ($orderId <= 0) {
    flash('warning', 'Choose a kiosk order from the queue.');
    redirect('counter/queue.php');
}

$order = process_load_order($store, $orderId);
if ($order === null) {
    flash('error', 'That kiosk order could not be found.');
    redirect('counter/queue.php');
}

$pageUrl = 'counter/process.php?order=' . $orderId;

// ---------------------------------------------------------------------
// POST: adjust quantities, confirm payment or cancel the order.
// ---------------------------------------------------------------------
if (is_post()) {
    require_csrf();

    $action = input_string($_POST, 'action');

    if ($action === 'cancel') {
        if ($order['status'] !== 'submitted') {
            flash('error', 'Only an order waiting at the counter can be cancelled.');
            redirect($pageUrl);
        }

        try {
            $stmt = $store->prepare(
                "UPDATE kiosk_orders SET status = 'cancelled'
                  WHERE id = ? AND status = 'submitted'"
            );
            $stmt->execute([$orderId]);

            if ($stmt->rowCount() > 0) {
                flash('success', 'Kiosk order ' . $order['order_no'] . ' cancelled. No stock was changed.');
            } else {
                flash('error', 'This order could no longer be cancelled.');
            }
        } catch (Throwable $e) {
            error_log('Cancel kiosk order failed: ' . $e->getMessage());
            flash('error', 'The order could not be cancelled. Please try again.');
        }

        redirect($pageUrl);
    }

    if ($action !== 'adjust' && $action !== 'confirm') {
        flash('error', 'Unknown action. Choose an option below.');
        redirect($pageUrl);
    }

    if ($order['status'] !== 'submitted') {
        flash('error', 'Only an order waiting at the counter can be changed.');
        redirect($pageUrl);
    }

    $payment = input_string($_POST, 'payment_method');
    if ($action === 'confirm' && !in_array($payment, ['cash', 'card', 'mobile'], true)) {
        flash('warning', 'Choose a payment method before confirming.');
        redirect($pageUrl);
    }

    $items = process_load_items($store, $orderId);
    if ($items === []) {
        flash('error', 'This kiosk order has no items. Cancel it instead.');
        redirect($pageUrl);
    }

    $posted = $_POST['qty'] ?? [];
    if (!is_array($posted)) {
        $posted = [];
    }

    $quantities = [];
    $totalQuantity = 0;

    foreach ($items as $item) {
        $itemId = (int)$item['id'];
        $quantity = (int)$item['quantity'];

        if (array_key_exists($itemId, $posted)) {
            $raw = $posted[$itemId];
            if (!is_scalar($raw) || preg_match('/^\d{1,4}$/', trim((string)$raw)) !== 1) {
                flash('error', 'Quantities must be whole numbers between 0 and 999.');
                redirect($pageUrl);
            }
            $quantity = (int)$raw;
        }

        if ($quantity > 999) {
            flash('error', 'Quantities must be whole numbers between 0 and 999.');
            redirect($pageUrl);
        }

        if ($quantity > 0) {
            if ((int)$item['is_active'] !== 1) {
                flash('error', '"' . $item['name'] . '" is no longer active. Set its quantity to 0 to remove it.');
                redirect($pageUrl);
            }
            if ($quantity > (int)$item['stock_qty']) {
                flash('error', 'Only ' . (int)$item['stock_qty'] . ' unit(s) of "' . $item['name'] . '" are in stock. Reduce the quantity or remove the line.');
                redirect($pageUrl);
            }
        }

        $quantities[$itemId] = $quantity;
        $totalQuantity += $quantity;
    }

    if ($totalQuantity < 1) {
        flash('error', 'A submitted order must keep at least one item. Cancel the order instead of removing everything.');
        redirect($pageUrl);
    }

    try {
        db_transaction(static function (PDO $pdo) use ($orderId, $quantities): void {
            $update = $pdo->prepare(
                'UPDATE kiosk_order_items SET quantity = ? WHERE id = ? AND order_id = ?'
            );
            $delete = $pdo->prepare(
                'DELETE FROM kiosk_order_items WHERE id = ? AND order_id = ?'
            );

            foreach ($quantities as $itemId => $quantity) {
                if ($quantity === 0) {
                    $delete->execute([$itemId, $orderId]);
                } else {
                    $update->execute([$quantity, $itemId, $orderId]);
                }
            }

            // Charge the current database price at checkout.
            $pdo->prepare(
                'UPDATE kiosk_order_items koi
                   JOIN products p ON p.id = koi.product_id
                    SET koi.unit_price = p.price
                  WHERE koi.order_id = ?'
            )->execute([$orderId]);

            process_sync_total($pdo, $orderId);
        });
    } catch (Throwable $e) {
        error_log('Adjust kiosk order failed: ' . $e->getMessage());
        flash('error', 'The order could not be updated. No stock was changed.');
        redirect($pageUrl);
    }

    if ($action === 'adjust') {
        flash('success', 'Order updated using live stock and current prices.');
        redirect($pageUrl);
    }

    // --- Confirm payment -------------------------------------------------
    $freshItems = process_load_items($store, $orderId);
    if ($freshItems === []) {
        flash('error', 'The order has no items to confirm. Cancel it instead.');
        redirect($pageUrl);
    }

    foreach ($freshItems as $item) {
        if ((int)$item['is_active'] !== 1) {
            flash('error', '"' . $item['name'] . '" is no longer active. Remove it before confirming.');
            redirect($pageUrl);
        }
        if ((int)$item['quantity'] > (int)$item['stock_qty']) {
            flash('error', 'Only ' . (int)$item['stock_qty'] . ' unit(s) of "' . $item['name'] . '" are in stock. Reduce the quantity and try again.');
            redirect($pageUrl);
        }
    }

    try {
        // The procedure manages its own transaction and locks the order row.
        $stmt = $store->prepare('CALL sp_confirm_kiosk_order(?, ?, ?)');
        $stmt->execute([$orderId, (int)$user['id'], $payment]);
        $stmt->closeCursor();

        flash('success', 'Payment confirmed for order ' . $order['order_no'] . '. Stock has been deducted and the sale was recorded.');
    } catch (PDOException $e) {
        $dbMessage = $e->getMessage();
        error_log('sp_confirm_kiosk_order failed: ' . $dbMessage);

        $friendly = 'Payment could not be confirmed. The order is still waiting and no stock was changed.';
        if (stripos($dbMessage, 'Insufficient stock') !== false) {
            $friendly = 'One of the items no longer has enough stock. Reduce the quantity and try again.';
        } elseif (stripos($dbMessage, 'not waiting at the counter') !== false) {
            $friendly = 'This kiosk order has already been processed or is no longer waiting at the counter.';
        } elseif (stripos($dbMessage, 'not found') !== false) {
            $friendly = 'This kiosk order no longer exists.';
        }

        flash('error', $friendly);
    }

    redirect($pageUrl);
}

// ---------------------------------------------------------------------
// GET: reload fresh state and render.
// ---------------------------------------------------------------------
$order = process_load_order($store, $orderId);
$items = process_load_items($store, $orderId);
$receipt = $order['status'] === 'confirmed' ? process_load_receipt($store, $orderId) : null;

$grandTotal = 0.0;
$hasShortage = false;
foreach ($items as $item) {
    $grandTotal += (float)$item['current_price'] * (int)$item['quantity'];
    if ((int)$item['is_active'] !== 1 || (int)$item['quantity'] > (int)$item['stock_qty']) {
        $hasShortage = true;
    }
}
$grandTotal = round($grandTotal, 2);

$statusLabels = [
    'building'  => ['Building', 'badge-muted'],
    'submitted' => ['Waiting at counter', 'badge-warning'],
    'confirmed' => ['Confirmed', 'badge-success'],
    'cancelled' => ['Cancelled', 'badge-danger'],
];
$statusInfo = $statusLabels[$order['status']] ?? [$order['status'], 'badge-muted'];
$customerLabel = trim((string)($order['customer_name'] ?? '')) !== ''
    ? (string)$order['customer_name']
    : 'Walk-in customer';

$page_title = 'Order ' . $order['order_no'];
$page_subtitle = 'Review live stock, adjust short items if needed, then confirm payment.';
$active_nav = 'counter.queue';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('counter/queue.php')) . '">Back to queue</a>'
              . '<a class="btn btn-secondary" href="' . e(base_url('pos.php')) . '">POS terminal</a>';

require __DIR__ . '/../includes/layout/header.php';
?>
<link rel="stylesheet" href="<?= e(asset('assets/css/counter.css')) ?>">

<div class="card">
    <div class="card-header">
        <div>
            <h2>Kiosk order <span class="queue-order-no"><?= e($order['order_no']) ?></span>
                <span class="badge <?= e($statusInfo[1]) ?>"><?= e($statusInfo[0]) ?></span>
            </h2>
            <p>
                Customer <strong><?= e($customerLabel) ?></strong>
                · Kiosk <span class="chip"><?= e($order['kiosk_code']) ?></span>
                · Submitted <?= e(format_dt($order['submitted_at'])) ?>
                · <?= count($items) ?> line<?= count($items) === 1 ? '' : 's' ?>
            </p>
        </div>
    </div>

    <?php if ($order['status'] === 'building'): ?>
        <div class="note-box">
            The customer is still building this order on the kiosk. It appears in the queue automatically once they press
            <strong>Send to counter</strong>.
        </div>
    <?php elseif ($order['status'] === 'cancelled'): ?>
        <div class="alert alert-warning" role="alert">
            <span>This kiosk order was cancelled. No stock was changed.</span>
        </div>
    <?php elseif ($order['status'] === 'submitted'): ?>

        <?php if ($hasShortage): ?>
            <div class="alert alert-error" role="alert">
                <span>Some lines are short on live stock. Reduce or remove them before confirming payment.</span>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e(base_url($pageUrl)) ?>" id="orderForm">
            <?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">

            <div class="grid grid-2">
                <div class="card">
                    <div class="card-header">
                        <div>
                            <h2>Items &amp; live stock</h2>
                            <p>Quantities are checked against <code>products.stock_qty</code> when you save and when the procedure runs.</p>
                        </div>
                    </div>

                    <div class="table-wrap">
                        <table class="table table-compact process-item-table">
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th class="num">Price</th>
                                    <th class="num">Quantity</th>
                                    <th class="num">Line total</th>
                                    <th class="num">Live stock</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($items as $item):
                                $qty = (int)$item['quantity'];
                                $stock = (int)$item['stock_qty'];
                                $short = (int)$item['is_active'] !== 1 || $qty > $stock;
                                $lineTotal = (float)$item['current_price'] * $qty;
                                ?>
                                <tr class="<?= $short ? 'process-short' : '' ?>">
                                    <td>
                                        <span class="cell-main"><?= e($item['name']) ?></span>
                                        <span class="cell-sub"><?= e($item['sku']) ?><?= (int)$item['is_active'] !== 1 ? ' · inactive' : '' ?></span>
                                    </td>
                                    <td class="num"><?= e(money($item['current_price'])) ?></td>
                                    <td class="num">
                                        <input class="form-control" type="number"
                                               name="qty[<?= (int)$item['id'] ?>]"
                                               value="<?= $qty ?>" min="0" max="999" step="1"
                                               aria-label="Quantity for <?= e($item['name']) ?>">
                                    </td>
                                    <td class="num"><?= e(money($lineTotal)) ?></td>
                                    <td class="num">
                                        <?php if ((int)$item['is_active'] !== 1): ?>
                                            <span class="badge badge-danger">Inactive</span>
                                        <?php elseif ($qty > $stock): ?>
                                            <span class="badge badge-danger">Short · <?= $stock ?> left</span>
                                        <?php elseif ($stock <= 5): ?>
                                            <span class="badge badge-warning"><?= $stock ?> left</span>
                                        <?php else: ?>
                                            <span class="badge badge-success"><?= $stock ?> available</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="process-total-row">
                        <span class="muted">Order total (current DB prices)</span>
                        <strong><?= e(money($grandTotal)) ?></strong>
                    </div>

                    <p class="form-hint mt-16">
                        Set a quantity to <strong>0</strong> to remove a line. Prices and totals are recalculated from the
                        database when you save or confirm; the browser never supplies prices.
                    </p>
                </div>

                <div class="card">
                    <div class="card-header">
                        <div>
                            <h2>Payment &amp; confirmation</h2>
                            <p>Confirming calls <code>sp_confirm_kiosk_order</code> in one InnoDB transaction.</p>
                        </div>
                    </div>

                    <div class="payment-options" role="radiogroup" aria-label="Payment method">
                        <div class="payment-option">
                            <input type="radio" id="pay-cash" name="payment_method" value="cash" checked>
                            <label for="pay-cash">Cash<small>Notes &amp; coins</small></label>
                        </div>
                        <div class="payment-option">
                            <input type="radio" id="pay-card" name="payment_method" value="card">
                            <label for="pay-card">Card<small>Debit / credit</small></label>
                        </div>
                        <div class="payment-option">
                            <input type="radio" id="pay-mobile" name="payment_method" value="mobile">
                            <label for="pay-mobile">Mobile<small>Wallet transfer</small></label>
                        </div>
                    </div>

                    <dl class="process-meta">
                        <dt>Order</dt>
                        <dd><span class="queue-order-no"><?= e($order['order_no']) ?></span></dd>
                        <dt>Customer</dt>
                        <dd><strong><?= e($customerLabel) ?></strong></dd>
                        <dt>Kiosk</dt>
                        <dd><?= e($order['kiosk_code']) ?></dd>
                        <dt>Lines</dt>
                        <dd><?= count($items) ?></dd>
                        <dt>Total</dt>
                        <dd><strong><?= e(money($grandTotal)) ?></strong></dd>
                    </dl>

                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit" name="action" value="confirm"
                                data-confirm="Confirm payment and convert this kiosk order into a sale?">
                            Confirm payment
                        </button>
                        <button class="btn btn-secondary" type="submit" name="action" value="adjust" formnovalidate>
                            Save quantities
                        </button>
                    </div>

                    <div class="note-box mt-16">
                        On confirmation the database inserts the <code>transactions</code> and
                        <code>transaction_items</code> rows, fires the stock-deduction trigger, writes the audit log
                        and marks the order <code>confirmed</code> — all or nothing.
                    </div>
                </div>
            </div>
        </form>

        <form method="post" action="<?= e(base_url($pageUrl)) ?>" class="mt-16"
              data-confirm="Cancel kiosk order <?= e($order['order_no']) ?>? No stock was ever reserved, so nothing will be restocked.">
            <?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= (int)$order['id'] ?>">
            <input type="hidden" name="action" value="cancel">
            <button class="btn btn-ghost btn-sm" type="submit">Cancel this order</button>
        </form>

    <?php else: /* confirmed */ ?>

        <div class="alert alert-success" role="alert">
            <span>Payment confirmed — this kiosk order is now a completed sale.</span>
        </div>

        <?php if ($receipt !== null): ?>
            <div class="receipt-box">
                <div class="receipt-head">
                    <div>
                        <h2>Receipt <span class="receipt-big"><?= e($receipt['trans_no']) ?></span></h2>
                        <p class="muted" style="font-size:12.5px">
                            Customer <?= e($customerLabel) ?> · Order <?= e($order['order_no']) ?>
                            · <?= e($order['kiosk_code']) ?>
                            · Confirmed <?= e(format_dt($order['confirmed_at'], true)) ?>
                        </p>
                    </div>
                    <div style="text-align:right">
                        <div class="muted" style="font-size:11.5px;text-transform:uppercase;letter-spacing:.06em">Total paid</div>
                        <div style="font-size:24px;font-weight:800;letter-spacing:-.02em"><?= e(money($receipt['total_amount'])) ?></div>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="table table-compact">
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th class="num">Unit price</th>
                                <th class="num">Quantity</th>
                                <th class="num">Line total</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($receipt['items'] as $line): ?>
                            <tr>
                                <td>
                                    <span class="receipt-item-name"><?= e($line['name']) ?></span>
                                    <span class="receipt-item-sku"><?= e($line['sku']) ?></span>
                                </td>
                                <td class="num"><?= e(money($line['unit_price'])) ?></td>
                                <td class="num"><?= (int)$line['quantity'] ?></td>
                                <td class="num"><strong><?= e(money($line['line_total'])) ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="3">Total (<?= e(ucfirst((string)$receipt['payment_method'])) ?>)</td>
                                <td class="num"><?= e(money($receipt['total_amount'])) ?></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <p class="form-hint mt-16">
                    Cashier: <strong><?= e($receipt['cashier_name']) ?></strong> ·
                    Payment method: <strong><?= e(ucfirst((string)$receipt['payment_method'])) ?></strong> ·
                    Sale time: <?= e(format_dt($receipt['trans_date'], true)) ?>
                </p>
            </div>

            <div class="form-actions no-print">
                <a class="btn btn-primary" href="<?= e(base_url('counter/queue.php')) ?>">Back to queue</a>
                <a class="btn btn-secondary" href="<?= e(base_url('pos.php')) ?>">Open POS terminal</a>
                <button class="btn btn-secondary" type="button" onclick="window.print()">Print receipt</button>
            </div>
        <?php else: ?>
            <div class="note-box">
                This order is marked confirmed, but its transaction receipt could not be loaded.
            </div>
        <?php endif; ?>

    <?php endif; ?>
</div>

<?php if ($order['status'] === 'submitted'): ?>
<script>
document.getElementById('orderForm').addEventListener('submit', function (event) {
    var submitter = event.submitter;
    if (submitter && submitter.getAttribute('data-confirm') &&
        !window.confirm(submitter.getAttribute('data-confirm'))) {
        event.preventDefault();
    }
});
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/layout/footer.php'; ?>
