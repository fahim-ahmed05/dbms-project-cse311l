<?php
/**
 * POS terminal — direct counter sales for cashiers.
 *
 * Owner: Ariful Anam Afridi.
 *
 * The cart lives in the browser (localStorage) and sends only product ids and
 * quantities. Checkout re-reads every price and stock level from the database
 * inside one transaction, inserts `transactions` + `transaction_items`, and
 * lets the existing triggers deduct stock and write the audit row
 * (AGENTS.md §5 rules 2, 4, 10).
 */

require_once __DIR__ . '/includes/bootstrap.php';

$allowedRoles = ['cashier', 'manager', 'admin'];
$user = require_role($allowedRoles);
$store = db_store();

/**
 * User-safe checkout validation failure.
 */
class PosCheckoutError extends RuntimeException
{
}

// ---------------------------------------------------------------------
// POST: complete a direct sale.
// ---------------------------------------------------------------------
if (is_post() && input_string($_POST, 'action') === 'checkout') {
    require_csrf();

    $payment = input_string($_POST, 'payment_method');
    if (!in_array($payment, ['cash', 'card', 'mobile'], true)) {
        flash('error', 'Choose a payment method (cash, card or mobile).');
        redirect('pos.php');
    }

    $rawItems = $_POST['items'] ?? '';
    $decoded = is_string($rawItems) ? json_decode($rawItems, true) : null;

    if (!is_array($decoded) || $decoded === []) {
        flash('error', 'Add at least one product to the sale before checking out.');
        redirect('pos.php');
    }

    $lines = [];
    foreach ($decoded as $line) {
        if (!is_array($line)) {
            flash('error', 'The cart data was not valid. Please clear the cart and try again.');
            redirect('pos.php');
        }

        $productId = filter_var($line['product_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT);

        if ($productId === false || $productId <= 0 || $quantity === false || $quantity <= 0 || $quantity > 999) {
            flash('error', 'Every cart line needs a valid product and a whole quantity between 1 and 999.');
            redirect('pos.php');
        }

        $lines[$productId] = ($lines[$productId] ?? 0) + $quantity;
        if ($lines[$productId] > 999 || count($lines) > 100) {
            flash('error', 'The cart is too large. Split the sale into smaller transactions.');
            redirect('pos.php');
        }
    }

    // Lock product rows in a stable order so concurrent sales cannot deadlock.
    ksort($lines);

    try {
        $receipt = db_transaction(static function (PDO $pdo) use ($lines, $payment, $user): array {
            $ids = array_keys($lines);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

            $stmt = $pdo->prepare(
                "SELECT id, sku, name, price, stock_qty, is_active
                   FROM products
                  WHERE id IN ($placeholders)
                  ORDER BY id
                  FOR UPDATE"
            );
            $stmt->execute($ids);

            $products = [];
            foreach ($stmt->fetchAll() as $row) {
                $products[(int)$row['id']] = $row;
            }

            $total = 0.0;
            $items = [];

            foreach ($lines as $productId => $quantity) {
                if (!isset($products[$productId])) {
                    throw new PosCheckoutError('A product in the cart no longer exists. Remove it and try again.');
                }

                $product = $products[$productId];

                if ((int)$product['is_active'] !== 1) {
                    throw new PosCheckoutError('"' . $product['name'] . '" is inactive and cannot be sold. Remove it from the cart.');
                }

                $stock = (int)$product['stock_qty'];
                if ($stock < $quantity) {
                    throw new PosCheckoutError(
                        'Only ' . $stock . ' unit(s) of "' . $product['name'] . '" are in stock. Adjust the quantity and try again.'
                    );
                }

                $price = (float)$product['price'];
                $lineTotal = round($price * $quantity, 2);
                $total += $lineTotal;

                $items[] = [
                    'product_id' => (int)$product['id'],
                    'sku'        => (string)$product['sku'],
                    'name'       => (string)$product['name'],
                    'quantity'   => $quantity,
                    'unit_price' => $price,
                    'line_total' => $lineTotal,
                ];
            }

            $total = round($total, 2);
            $transNo = 'T-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(2)));

            $pdo->prepare(
                "INSERT INTO transactions
                    (trans_no, cashier_id, kiosk_order_id, subtotal, discount_amount,
                     total_amount, payment_method, trans_date, status)
                 VALUES (?, ?, NULL, ?, 0.00, ?, ?, NOW(), 'completed')"
            )->execute([$transNo, (int)$user['id'], $total, $total, $payment]);

            $transactionId = (int)$pdo->lastInsertId();

            // Inserts fire trg_transaction_items_bi / _ai: stock check,
            // deduction and the audit row are all handled by the database.
            $insertItem = $pdo->prepare(
                'INSERT INTO transaction_items (transaction_id, product_id, quantity, unit_price)
                 VALUES (?, ?, ?, ?)'
            );

            foreach ($items as $item) {
                $insertItem->execute([$transactionId, $item['product_id'], $item['quantity'], $item['unit_price']]);
            }

            return [
                'transaction_id' => $transactionId,
                'trans_no'       => $transNo,
                'items'          => $items,
                'total'          => $total,
                'payment_method' => $payment,
                'cashier_name'   => (string)$user['full_name'],
                'trans_date'     => date('Y-m-d H:i:s'),
            ];
        });
    } catch (PosCheckoutError $e) {
        flash('error', $e->getMessage());
        redirect('pos.php');
    } catch (Throwable $e) {
        $message = $e->getMessage();
        error_log('POS checkout failed: ' . $message);

        if (stripos($message, 'Insufficient stock') !== false) {
            $friendly = 'One of the items ran out of stock while you were paying. Adjust the cart and try again.';
        } elseif (stripos($message, 'Duplicate entry') !== false) {
            $friendly = 'The receipt number collided with an earlier sale. Please try again.';
        } else {
            $friendly = 'The sale could not be completed. No stock was changed.';
        }

        flash('error', $friendly);
        redirect('pos.php');
    }

    // Store the receipt for the next GET (Post/Redirect/Get) and clear the cart.
    $_SESSION['pos_last_receipt'] = $receipt;
    flash('success', 'Sale completed · receipt ' . $receipt['trans_no'] . ' · ' . money($receipt['total']) . '.');
    redirect('pos.php');
}

// ---------------------------------------------------------------------
// GET: last receipt (shown once after a completed sale).
// ---------------------------------------------------------------------
$receipt = null;
if (isset($_SESSION['pos_last_receipt']) && is_array($_SESSION['pos_last_receipt'])) {
    $receipt = $_SESSION['pos_last_receipt'];
    unset($_SESSION['pos_last_receipt']);
}

// ---------------------------------------------------------------------
// GET: catalog search (active products with stock only).
// ---------------------------------------------------------------------
$q = input_string($_GET, 'q');
$categoryId = (int)($_GET['category_id'] ?? 0);

$sql = 'SELECT p.id, p.sku, p.barcode, p.name, p.price, p.stock_qty, p.min_stock_alert,
               p.category_id, c.name AS category_name
          FROM products p
          JOIN categories c ON c.id = p.category_id
         WHERE p.is_active = 1 AND p.stock_qty > 0';
$params = [];

if ($q !== '') {
    $sql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)';
    $like = '%' . $q . '%';
    $params = [$like, $like, $like];
}
if ($categoryId > 0) {
    $sql .= ' AND p.category_id = ?';
    $params[] = $categoryId;
}

$sql .= ' ORDER BY p.name ASC LIMIT 48';

$stmt = $store->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$categories = $store->query('SELECT id, name FROM categories ORDER BY name ASC')->fetchAll();

$posConfig = [
    'userId'     => (int)$user['id'],
    'storageKey' => 'pos_cart_' . (int)$user['id'],
    'clearCart'  => $receipt !== null,
];
$posConfigJson = json_encode($posConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$page_title = 'POS terminal';
$page_subtitle = 'Search or scan products, build the sale and take payment. Stock is deducted by database triggers.';
$active_nav = 'pos';
$page_actions = '<a class="btn btn-secondary" href="' . e(base_url('counter/queue.php')) . '">Kiosk queue</a>';

require __DIR__ . '/includes/layout/header.php';
?>
<link rel="stylesheet" href="<?= e(asset('assets/css/pos.css')) ?>">

<?php if ($receipt !== null): ?>
    <div id="posCheckoutSuccess" hidden></div>
    <div class="card pos-receipt mb-16">
        <div class="pos-receipt-head">
            <div>
                <h2>Sale complete · <span class="pos-receipt-no"><?= e($receipt['trans_no']) ?></span></h2>
                <p class="muted" style="font-size:12.5px">
                    Cashier: <?= e($receipt['cashier_name']) ?>
                    · Payment: <?= e(ucfirst((string)$receipt['payment_method'])) ?>
                    · <?= e(format_dt($receipt['trans_date'], true)) ?>
                </p>
            </div>
            <div style="text-align:right">
                <div class="muted" style="font-size:11.5px;text-transform:uppercase;letter-spacing:.06em">Total paid</div>
                <div style="font-size:26px;font-weight:800;letter-spacing:-.03em"><?= e(money($receipt['total'])) ?></div>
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
                            <span class="cell-main"><?= e($line['name']) ?></span>
                            <span class="cell-sub"><?= e($line['sku']) ?></span>
                        </td>
                        <td class="num"><?= e(money($line['unit_price'])) ?></td>
                        <td class="num"><?= (int)$line['quantity'] ?></td>
                        <td class="num"><strong><?= e(money($line['line_total'])) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="3">Total</td>
                        <td class="num"><?= e(money($receipt['total'])) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="form-actions no-print">
            <a class="btn btn-primary" href="<?= e(base_url('pos.php')) ?>">New sale</a>
            <button class="btn btn-secondary" type="button" onclick="window.print()">Print receipt</button>
            <a class="btn btn-secondary" href="<?= e(base_url('counter/queue.php')) ?>">Kiosk queue</a>
        </div>
    </div>
<?php endif; ?>

<div class="pos-layout">
    <div>
        <form class="card" method="get" action="<?= e(base_url('pos.php')) ?>">
            <div class="card-header">
                <div>
                    <h2>Find a product</h2>
                    <p>Search by name, SKU or barcode. Only active products with stock are listed.</p>
                </div>
                <?php if ($q !== '' || $categoryId > 0): ?>
                    <a class="card-link" href="<?= e(base_url('pos.php')) ?>">Reset filters</a>
                <?php endif; ?>
            </div>

            <div class="pos-search-row">
                <div class="form-group mb-0">
                    <label class="form-label" for="q">Search / scan</label>
                    <input class="form-control" type="search" id="q" name="q" value="<?= e($q) ?>"
                           placeholder="Product name, SKU or barcode" autocomplete="off" spellcheck="false" autofocus>
                </div>
                <div class="form-group mb-0">
                    <label class="form-label" for="category_id">Category</label>
                    <select class="form-control" id="category_id" name="category_id" data-autosubmit>
                        <option value="">All categories</option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= (int)$category['id'] ?>"<?= $categoryId === (int)$category['id'] ? ' selected' : '' ?>>
                                <?= e($category['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button class="btn btn-primary" type="submit">Search</button>
            </div>
            <p class="form-hint" style="margin-top:10px">
                Tip: scan or type an exact SKU/barcode and press Enter to add it straight to the cart.
            </p>
        </form>

        <div class="card mt-16">
            <div class="card-header">
                <div>
                    <h2>Products</h2>
                    <p><?= count($products) ?> product<?= count($products) === 1 ? '' : 's' ?> available to sell<?= $q !== '' ? ' for “' . e($q) . '”' : '' ?>.</p>
                </div>
            </div>

            <?php if (!$products): ?>
                <div class="empty-state">
                    <div class="empty-icon">0</div>
                    <h3>No products match</h3>
                    <p>Try a different search term or category. Products with zero stock are hidden because they cannot be sold.</p>
                    <a class="btn btn-secondary" href="<?= e(base_url('pos.php')) ?>">Show all products</a>
                </div>
            <?php else: ?>
                <div class="pos-grid" id="posGrid">
                    <?php foreach ($products as $product):
                        $stock = (int)$product['stock_qty'];
                        $low = $stock <= (int)$product['min_stock_alert'];
                        ?>
                        <article class="pos-product">
                            <div class="pos-product-top">
                                <div>
                                    <div class="pos-product-name"><?= e($product['name']) ?></div>
                                    <span class="pos-product-meta"><?= e($product['sku']) ?><?= !empty($product['barcode']) ? ' · ' . e($product['barcode']) : '' ?></span>
                                </div>
                                <span class="badge <?= $low ? 'badge-warning' : 'badge-success' ?>"><?= $stock ?> in stock</span>
                            </div>
                            <span class="badge badge-muted" style="align-self:flex-start"><?= e($product['category_name']) ?></span>
                            <div class="pos-product-foot">
                                <span class="pos-price"><?= e(money($product['price'])) ?></span>
                                <button class="btn btn-primary btn-sm" type="button"
                                        data-pos-add
                                        data-product-id="<?= (int)$product['id'] ?>"
                                        data-product-sku="<?= e($product['sku']) ?>"
                                        data-product-barcode="<?= e((string)($product['barcode'] ?? '')) ?>"
                                        data-product-name="<?= e($product['name']) ?>"
                                        data-product-price="<?= e(number_format((float)$product['price'], 2, '.', '')) ?>"
                                        data-product-stock="<?= $stock ?>">
                                    Add
                                </button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <aside class="card pos-cart" aria-label="Current sale">
        <div class="card-header">
            <div>
                <h2>Current sale</h2>
                <p id="posCartCount">0 items</p>
            </div>
            <button class="btn btn-ghost btn-sm" type="button" id="posClearBtn" hidden>Clear</button>
        </div>

        <div class="pos-empty" id="posCartEmpty">
            Cart is empty. Add products from the list on the left.
        </div>
        <div class="pos-cart-items" id="posCartItems"></div>

        <form method="post" action="<?= e(base_url('pos.php')) ?>" id="posCheckoutForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="checkout">
            <input type="hidden" name="items" id="posItemsInput" value="[]">

            <div class="form-group">
                <label class="form-label" for="payment_method">Payment method</label>
                <select class="form-control" id="payment_method" name="payment_method">
                    <option value="cash">Cash</option>
                    <option value="card">Card</option>
                    <option value="mobile">Mobile wallet</option>
                </select>
            </div>

            <div class="pos-total-row">
                <span>Total</span>
                <strong id="posTotal">৳0.00</strong>
            </div>

            <button class="btn btn-primary btn-block" id="posCheckoutBtn" type="submit" disabled>
                Complete sale
            </button>
        </form>
    </aside>
</div>

<div class="pos-toast" id="posToast" role="status" aria-live="polite" hidden></div>

<script>window.POS_TERMINAL = <?= $posConfigJson ?>;</script>
<script src="<?= e(asset('assets/js/pos.js')) ?>"></script>
<?php require __DIR__ . '/includes/layout/footer.php'; ?>
