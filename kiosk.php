<?php
/**
 * Public self-service kiosk.
 *
 * Owner: Ariful Anam Afridi.
 *
 * Reads ONLY `vw_kiosk_catalog` (no cost price, no supplier, no employee data)
 * and stores the cart through includes/kiosk.php. No login is required: the
 * kiosk is identified by an anonymous `kiosk_sessions.session_token`.
 */

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/kiosk.php';

$fatalError = null;
$session = null;
$initial = null;
$catalog = [];
$categories = [];

try {
    $session = kiosk_session(true);
    if ($session === null) {
        throw new RuntimeException('Kiosk session could not be started.');
    }

    $order = kiosk_current_order((int)$session['id'], false);
    if ($order === null) {
        $order = kiosk_latest_order((int)$session['id']);
    }

    $items = $order !== null ? kiosk_cart_items((int)$order['id']) : [];
    $initial = kiosk_cart_payload($order, $items, $session);

    $catalog = db_store()->query(
        'SELECT id, sku, name, description, price, category_name
           FROM vw_kiosk_catalog
          ORDER BY category_name ASC, name ASC'
    )->fetchAll();

    $categories = db_store()->query(
        'SELECT DISTINCT category_name FROM vw_kiosk_catalog ORDER BY category_name ASC'
    )->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    error_log('Kiosk page failure: ' . $e->getMessage());
    $fatalError = 'The kiosk cannot reach the store right now. Please ask a staff member for help.';
}

$clientConfig = [
    'api'        => base_url('kiosk_api.php'),
    'csrf'       => csrf_token(),
    'kioskToken' => $session['session_token'] ?? '',
    'initial'    => $initial,
];
$configJson = json_encode(
    $clientConfig,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Self-service kiosk · Inventory &amp; POS</title>
    <link rel="stylesheet" href="<?= e(asset('assets/css/kiosk.css')) ?>">
</head>
<body class="kiosk-body">
<header class="kiosk-topbar">
    <div class="kiosk-brand">
        <span class="kiosk-brand-mark">POS</span>
        <span class="kiosk-brand-text">
            <strong>Self-service ordering</strong>
            <small>Build your cart, then pay at the counter</small>
        </span>
    </div>
    <div class="kiosk-topbar-side">
        <span class="kiosk-code"><?= e($session['kiosk_code'] ?? 'KIOSK-01') ?></span>
        <a class="kiosk-staff-link" href="<?= e(base_url('login.php')) ?>">Staff sign in</a>
    </div>
</header>

<?php if ($fatalError !== null): ?>
    <main class="kiosk-fatal">
        <div class="kiosk-fatal-card">
            <div class="kiosk-fatal-icon">!</div>
            <h1>Kiosk unavailable</h1>
            <p><?= e($fatalError) ?></p>
            <button class="kiosk-btn kiosk-btn-primary" type="button" onclick="window.location.reload()">Try again</button>
        </div>
    </main>
<?php else: ?>
    <main class="kiosk-shell">
        <section class="kiosk-catalog" aria-label="Product catalog">
            <div class="kiosk-intro">
                <div>
                    <h1>Build your order</h1>
                    <p>Tap an item to add it to your cart. Nothing is charged until a cashier confirms your order.</p>
                </div>
                <div class="kiosk-intro-badge">
                    <strong><?= count($catalog) ?></strong>
                    <span>item<?= count($catalog) === 1 ? '' : 's' ?> available</span>
                </div>
            </div>

            <div class="kiosk-toolbar">
                <label class="kiosk-search">
                    <span class="kiosk-search-icon" aria-hidden="true">⌕</span>
                    <input type="search" id="kioskSearch" placeholder="Search products or scan a barcode"
                           autocomplete="off" spellcheck="false" aria-label="Search products">
                </label>
                <div class="kiosk-chips" id="kioskChips" role="group" aria-label="Filter by category">
                    <button class="kiosk-chip is-active" type="button" data-category="">All items</button>
                    <?php foreach ($categories as $category): ?>
                        <button class="kiosk-chip" type="button" data-category="<?= e($category) ?>"><?= e($category) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (!$catalog): ?>
                <div class="kiosk-empty">
                    <div class="kiosk-empty-icon">0</div>
                    <h2>No products are available right now</h2>
                    <p>Please ask a staff member to restock the shelves.</p>
                </div>
            <?php else: ?>
                <div class="kiosk-grid" id="kioskGrid">
                    <?php foreach ($catalog as $product): ?>
                        <?php
                        $initialLetter = function_exists('mb_substr')
                            ? mb_strtoupper(mb_substr((string)$product['name'], 0, 1))
                            : strtoupper(substr((string)$product['name'], 0, 1));
                        ?>
                        <article class="kiosk-product"
                                 data-name="<?= e($product['name']) ?>"
                                 data-sku="<?= e($product['sku']) ?>"
                                 data-category="<?= e($product['category_name']) ?>">
                            <div class="kiosk-product-thumb" aria-hidden="true"><?= e($initialLetter) ?></div>
                            <div class="kiosk-product-body">
                                <span class="kiosk-product-cat"><?= e($product['category_name']) ?></span>
                                <h2 class="kiosk-product-name"><?= e($product['name']) ?></h2>
                                <span class="kiosk-product-sku"><?= e($product['sku']) ?></span>
                                <?php if (!empty($product['description'])): ?>
                                    <p class="kiosk-product-desc"><?= e($product['description']) ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="kiosk-product-foot">
                                <span class="kiosk-product-price"><?= e(money($product['price'])) ?></span>
                                <button class="kiosk-btn kiosk-btn-add" type="button"
                                        data-add-product="<?= (int)$product['id'] ?>"
                                        data-product-name="<?= e($product['name']) ?>">
                                    Add
                                </button>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
                <div class="kiosk-empty" id="kioskNoResults" hidden>
                    <div class="kiosk-empty-icon">?</div>
                    <h2>No matching products</h2>
                    <p>Try a different word or choose another category.</p>
                </div>
            <?php endif; ?>
        </section>

        <aside class="kiosk-cart" aria-label="Your cart">
            <div class="kiosk-cart-head">
                <div>
                    <h2>Your cart</h2>
                    <span class="kiosk-cart-count" id="cartCount">0 items</span>
                </div>
                <button class="kiosk-clear" id="clearCartBtn" type="button" hidden>Clear</button>
            </div>

            <div class="kiosk-order-state" id="orderState" hidden>
                <span class="kiosk-state-pill" id="orderStatePill">Building</span>
                <strong id="orderNumber"></strong>
                <span class="kiosk-order-name" id="orderCustomer" hidden></span>
                <p id="orderStateText"></p>
            </div>

            <div class="kiosk-cart-items" id="cartItems"></div>

            <div class="kiosk-cart-empty" id="cartEmpty">
                <div class="kiosk-empty-icon">+</div>
                <h3>Your cart is empty</h3>
                <p>Add something from the catalog to get started.</p>
            </div>

            <div class="kiosk-cart-summary" id="cartSummary">
                <div class="kiosk-summary-row">
                    <span>Units</span>
                    <strong id="cartUnits">0</strong>
                </div>
                <div class="kiosk-summary-row kiosk-summary-total">
                    <span>Total</span>
                    <strong id="cartTotal">৳0.00</strong>
                </div>
            </div>

            <label class="kiosk-reference" for="customerName">
                <span class="kiosk-reference-label">Your name for the counter</span>
                <input type="text" id="customerName" maxlength="60"
                       placeholder="e.g. Rahim / blue shirt" autocomplete="name"
                       aria-describedby="customerNameHint">
                <span class="kiosk-reference-hint" id="customerNameHint">
                    The cashier will call this name with your order number.
                </span>
            </label>

            <button class="kiosk-btn kiosk-btn-primary kiosk-send" id="submitBtn" type="button" disabled>
                Send to counter
            </button>
            <button class="kiosk-btn kiosk-btn-primary kiosk-send" id="newOrderBtn" type="button" hidden>
                Start a new order
            </button>

            <p class="kiosk-cart-hint">
                Stock is checked again at the counter. Your cart does not change inventory.
            </p>
        </aside>
    </main>
<?php endif; ?>

<div class="kiosk-toast" id="kioskToast" role="status" aria-live="polite" hidden></div>

<?php if ($fatalError === null): ?>
    <script>window.POS_KIOSK = <?= $configJson ?>;</script>
    <script src="<?= e(asset('assets/js/kiosk.js')) ?>"></script>
<?php endif; ?>
</body>
</html>
