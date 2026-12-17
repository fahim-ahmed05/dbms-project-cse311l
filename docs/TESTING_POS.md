# Test Plan & Verification — Ariful Anam Afridi's Modules

**Scope:** self-service kiosk (`kiosk.php`, `kiosk_api.php`,
`includes/kiosk.php`, `assets/js/kiosk.js`, `assets/css/kiosk.css`),
counter queue and kiosk order confirmation (`counter/queue.php`,
`counter/process.php`, `assets/js/queue.js`, `assets/css/counter.css`) and the
direct POS terminal (`pos.php`, `assets/js/pos.js`, `assets/css/pos.css`).

Run against a freshly imported database (see `sql/README.md`). Demo accounts
use password `admin123`. The automated flow test completes real sales, so
re-import `sql/seed_data.sql` if you want the original demo stock back.

---

## 0. Automated flow test

```powershell
# 1) Serve the project root (any port works)
php -S 127.0.0.1:8080 -t .

# 2) In a second terminal (base URL defaults to base_url in config/config.php)
php tests\pos_flow_tests.php http://127.0.0.1:8080/
```

The script exits `0` only when every assertion passes. It uses cURL with cookie
jars, signs in as `cashier1` for the counter/POS pages and drives the kiosk API
like the browser does. Verified result: **62 passed, 0 failed** (PHP 8.3,
MariaDB 10.11, schema imported from `sql/`).

| ID | Check | Expected |
| --- | --- | --- |
| K-01 | `kiosk.php` loads without login | HTTP 200, catalog rendered, session row created in `kiosk_sessions` |
| K-02 | Catalog HTML only | Shows product name/price; no supplier name, no `cost_price`, no employee data |
| K-03 | Add to cart (`product_id` + `quantity`; fake `price=0.01` sent) | Line and total use `products.price` from the DB (2 × 20.00 = 40.00) |
| K-04 | New building order | `order_no` matches `K-000003` format, status `building` |
| K-05 | Add more than stock | HTTP 422, friendly message, cart unchanged |
| K-06 | Update quantity | Total recalculated (180.00); `kiosk_orders.total_amount` synced |
| K-07 | Building cart | `products.stock_qty` unchanged; no `stock_audit_logs` rows |
| K-08 | Submit without name | HTTP 422; cart stays `building` |
| K-08b | Submit with customer name | Status `submitted`, `customer_name` saved and echoed, `submitted_at` set, no `transactions` row, stock still unchanged |
| K-09 | Add after submit | HTTP 409 with the order number; cannot mutate a submitted order |
| K-10 | Status poll | `?action=status&order_id=…` returns `submitted`, later `confirmed` |
| C-01 | `counter/queue.php` as cashier | HTTP 200, submitted order listed with live totals and customer name |
| C-02 | `counter/queue.php?format=json` | Valid JSON with the order and `customer_name`; no cost/supplier fields |
| C-03 | `counter/process.php?order=…` | Loads live stock per line, payment options and customer name |
| C-04 | Confirm payment | Calls `sp_confirm_kiosk_order`; redirect shows receipt |
| C-05 | Database effects | `kiosk_orders.status = confirmed`; one `transactions` row (total 180.00) with 2 `transaction_items` |
| C-06 | Stock + audit | Stock deducted for both lines by `trg_transaction_items_ai`; 2 audit rows with `change_type='sale'` |
| C-07 | Double confirm | Rejected; still exactly one transaction for the kiosk order |
| C-08 | New order after confirmation | `new_cart` opens an empty `building` order |
| C-09 | Short stock flagged | When stock falls below the cart line the process page marks it `Short` |
| C-10 | Confirm with short stock | Refused, order stays `submitted`, no stock changed |
| C-11 | Reduce quantity and confirm | Succeeds; sale total matches adjusted quantity; stock deducted once |
| P-01 | `pos.php` as cashier | HTTP 200, product grid and "Current sale" panel render |
| P-02 | Search by barcode | `?q=1001002` lists Orange Juice 250ml |
| P-03 | Complete sale (client sends fake price) | Receipt shown; total from DB prices (2×20 + 35 = 75.00) |
| P-04 | POS stock + audit | Triggers deduct stock for both lines and write 2 audit rows; transaction count +1 |
| P-05 | Oversell (qty 999) | Rejected with friendly message, no transaction row |
| P-06 | Checkout with bad CSRF token | Rejected, no transaction row |
| A-01 | Cashier opens `inventory/products.php` | HTTP 403 (role enforced server-side) |
| A-02 | Kiosk B requests kiosk A's order | HTTP 404 (order must belong to the session) |

---

## 1. Manual browser checklist

### Kiosk (`kiosk.php`)

| ID | Steps | Expected |
| --- | --- | --- |
| UI-01 | Open `http://localhost/.../kiosk.php?kiosk=KIOSK-02` in a private window | Top bar shows `KIOSK-02`, "Staff sign in" link present, no employee sidebar |
| UI-02 | Type in search, click a category chip | Grid filters instantly; "No matching products" appears when nothing matches |
| UI-03 | Click **Add** on a product twice | Cart panel shows the line with quantity 2, units/total update; toast confirms |
| UI-04 | Use `+`, `−`, **Remove**, **Clear** | Server responds with recalculated totals; `+` stops at live stock |
| UI-05 | Type a name/reference, click **Send to counter** | Button stays disabled while the name box is empty; after submit the state pill turns "At the counter", order number + name appear, catalog Add buttons become disabled |
| UI-05b | Try submitting without a name | Toast asks for a name/reference; no state change; server rejects the request too |
| UI-06 | Reload the kiosk page | Same cart / submitted order is restored from the session cookie + `localStorage` token |
| UI-07 | Cashier confirms the order in another browser | Within ~5 s the kiosk shows "Confirmed — payment received" and a **Start a new order** button |
| UI-08 | Run with DevTools → Network | Requests go only to `kiosk_api.php?action=…`; POST bodies include `product_id`/`item_id`/`quantity`, never a price |
| UI-09 | View page source | No `cost_price`, supplier contact, or `users` data anywhere in the HTML/JSON |

### Counter queue (`counter/queue.php`)

| ID | Steps | Expected |
| --- | --- | --- |
| Q-01 | Signed in as `cashier1`, open **Kiosk queue** | Stat cards and the waiting table render; seeded order `K-000002` is listed with customer `Nusrat` |
| Q-02 | Submit a new order from another browser as a kiosk | Row appears within ~8 s without reloading; stats update |
| Q-03 | Open the same URL signed out | Redirect to `login.php` |
| Q-04 | Click **Process** | Opens `counter/process.php?order=…` |

### Counter order processing (`counter/process.php`)

| ID | Steps | Expected |
| --- | --- | --- |
| R-01 | Open a submitted order | Customer name shown in the header and payment summary; items with current price, live stock badges, payment radio group, total |
| R-02 | Set one quantity to `0`, click **Save quantities** | Line removed, total recalculated and stored on `kiosk_orders.total_amount` |
| R-03 | Set a quantity above live stock, click **Save quantities** | Rejected with the available number; nothing saved |
| R-04 | Click **Confirm payment** | Browser asks for confirmation; receipt with `T-…` number appears |
| R-05 | Reload the confirmed order URL | Receipt still visible (read from `transactions` + `transaction_items`) |
| R-06 | Open the receipt again in another tab while cashier A changes it | Row lock in the procedure means only the first confirmation succeeds |
| R-07 | Cancel a waiting order | Status `cancelled`; stock never changed; a cancelled order cannot be confirmed |
| R-08 | Any POST without the CSRF token / after token change | Rejected by `require_csrf()`; no state change |

### POS terminal (`pos.php`)

| ID | Steps | Expected |
| --- | --- | --- |
| T-01 | Open **POS terminal** as `cashier1` | Search form, product cards with live stock badges, "Current sale" panel |
| T-02 | Add several products, change quantities, reload | Cart persists in `localStorage` per employee id; totals correct |
| T-03 | Type an exact SKU or barcode and press Enter | Matching product added directly to the cart; other queries perform the normal search |
| T-04 | Click **Complete sale** | Redirects (Post/Redirect/Get) to a receipt; cart is cleared |
| T-05 | Check DB after sale | New `transactions` row (`kiosk_order_id NULL`), `transaction_items` rows, stock reduced, 2 audit rows; `transaction_items.line_total` generated by the DB |
| T-06 | Manually inflate cart quantity via DevTools beyond stock, then checkout | Server rejects inside the transaction; no partial sale, no stock change |
| T-07 | Check with a manager/admin account | POS terminal and queue are available; inventory/reports still only manager/admin |
| T-08 | Sign in as `manager1` → **Kiosk queue** / **POS terminal** | Allowed; manager/admin are a superset of cashier for sales pages |

---

## 2. Invariant checks (SQL)

Run these before and after a full kiosk → counter → POS walkthrough:

```sql
-- Kiosk building/submitted carts never move stock (only 'confirmed' orders
-- appear in transactions / audit rows):
SELECT ko.order_no, ko.status, t.trans_no
  FROM pos_store_db.kiosk_orders ko
  LEFT JOIN pos_store_db.transactions t ON t.kiosk_order_id = ko.id
 ORDER BY ko.id DESC;

-- Every confirmed kiosk order has exactly one sale and matching audit rows:
SELECT ko.id, ko.order_no, COUNT(DISTINCT t.id) AS sales
  FROM pos_store_db.kiosk_orders ko
  LEFT JOIN pos_store_db.transactions t ON t.kiosk_order_id = ko.id
 WHERE ko.status = 'confirmed'
 GROUP BY ko.id, ko.order_no
HAVING sales <> 1;

-- Stock audit rows are written by the triggers, with reference_type='sale':
SELECT change_type, reference_type, COUNT(*)
  FROM pos_analytics_logs_db.stock_audit_logs
 GROUP BY change_type, reference_type;
```

---

## 3. Security notes covered by the design

- All SQL that touches request data uses PDO prepared statements; every output
  goes through `e()`.
- Kiosk POST actions and every counter/POS POST require the session CSRF token
  (`kiosk_verify_csrf()` or `require_csrf()`).
- Kiosk pages read only `vw_kiosk_catalog`; the API only returns product name,
  SKU, price, live stock and cart figures for the caller's own order.
- Order ownership is checked (`kiosk_order_for_session`) before any read or
  mutation, so one kiosk cannot inspect another kiosk's order.
- Kiosk session cookies are `HttpOnly`, `SameSite=Lax`, and validated as 64-hex
  tokens before use; `?kiosk=` values are restricted to `[A-Z0-9-]{3,20}`.
- The confirmation `CALL` is never wrapped in a PHP transaction, and POS stock
  deduction relies on the existing `transaction_items` triggers only.
