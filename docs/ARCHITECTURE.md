# Architecture

How the website is put together: the two databases, the PHP files, the login
session and the roles. Everything here uses only the ideas from the CSE311L lab
manuals and the PHP notes (HTML, CSS, JavaScript, PHP with MySQLi, and plain SQL
with `SELECT`, `JOIN`, `GROUP BY`).

---

## 1. Folder layout

```
config/            config.php (real credentials, gitignored) + example
includes/
  helpers.php      config, base_url(), e(), money(), flash messages
  db.php           mysqli connection + small query helpers
  auth.php         session login, roles, login logging
  kiosk.php        kiosk session and cart functions
  bootstrap.php    loads the three files above and starts the session
  layout/          header.php (sidebar + topbar) and footer.php
login.php  logout.php  index.php
kiosk.php  kiosk_api.php
counter/queue.php  counter/process.php  pos.php
inventory/  reports/  logs/  admin/
assets/            css, js, fonts
sql/               the two schemas and the demo data
tests/             three small test scripts
```

A page always starts the same way:

```php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);   // or ['cashier'] / ['admin']

$rows = db_rows('SELECT ... FROM products WHERE is_active = 1');
```

---

## 2. The two databases

| Database | Tables | Used for |
| --- | --- | --- |
| `pos_store_db` | `users`, `categories`, `suppliers`, `products`, `kiosk_sessions`, `kiosk_orders`, `kiosk_order_items`, `transactions`, `transaction_items` | Live store data: products, stock, kiosk carts, sales |
| `pos_analytics_logs_db` | `stock_audit_logs`, `user_login_logs`, `daily_sales_archival` | History: stock changes, login events, saved daily totals |

Both databases are on the same MariaDB server and every table is InnoDB.

**There are no foreign keys between the two databases.** `stock_audit_logs`
keeps `product_id` and `product_name_snapshot` as plain values, plus
`reference_type` / `reference_id` to say which sale or restock caused the
change. That keeps the log readable even if a product is renamed later.

---

## 3. The database layer — `includes/db.php`

Two connections, opened once per request and reused:

```php
db_store();   // mysqli connection to pos_store_db
db_logs();    // mysqli connection to pos_analytics_logs_db
```

Both use `mysqli_connect()` with the settings from `config/config.php`,
`mysqli_set_charset($link, 'utf8mb4')`, and they set the session time zone to
PHP's time zone so `NOW()` and `date()` agree.

Small helpers on top of `mysqli_query()`:

| Helper | What it does |
| --- | --- |
| `db_query($sql, $role)` | Runs a query, stops with a readable message on error |
| `db_insert($sql, $role)` | Runs an `INSERT` and returns the new id |
| `db_rows($sql, $role)` | All rows as an array (a `while` loop over `mysqli_fetch_array`) |
| `db_row($sql, $role)` | The first row, or `null` |
| `db_value($sql, $role)` | The first column of the first row |
| `db_escape($value)` | `mysqli_real_escape_string()` plus the quotes, for `pos_store_db` |
| `db_escape_logs($value)` | The same for `pos_analytics_logs_db` |

Values that come from the browser are always escaped before they go into a
query string:

```php
$like = db_escape('%' . $q . '%');
$rows = db_rows("SELECT * FROM products WHERE name LIKE $like ORDER BY name");
```

Numbers are cast with `(int)` or `(float)` instead of being escaped. `LIMIT` and
`OFFSET` are written directly from those casts.

---

## 4. Login and roles — `includes/auth.php`

1. `login.php` posts `username` and `password` to `auth_attempt()`.
2. `auth_attempt()` reads the row with
   `SELECT ... FROM users WHERE username = '...' LIMIT 1`, then checks the
   password with `password_verify()`. The password itself is never stored; the
   `users.password_hash` column holds the output of `password_hash()`.
3. On success it updates `users.last_login_at`, writes a `login` row to
   `user_login_logs`, and stores four fields in `$_SESSION['user']`: id, full
   name, username and role. The hash is never put in the session.
4. A wrong password writes a `failed_login` row and shows the same message as an
   unknown username, so the page does not reveal which usernames exist.
5. `logout.php` writes a `logout` row, empties `$_SESSION` and returns to the
   login page.

Role checks:

```php
has_role('cashier')               // true / false
require_role(['manager','admin']); // redirects to login, or shows the 403 page
```

The 403 page is produced by `deny_access()` in `includes/auth.php`, so a cashier
who types `inventory/products.php` in the address bar still cannot see it.

---

## 5. What each page does

| Area | Files | How it works |
| --- | --- | --- |
| **Kiosk** | `kiosk.php`, `kiosk_api.php`, `includes/kiosk.php`, `assets/js/kiosk.js` | `kiosk.php` creates an anonymous `kiosk_sessions` row and sets a cookie with the token. The catalog is a `SELECT ... JOIN` over `products` and `categories` (active, in stock; no cost price or supplier columns). The JavaScript sends `product_id` and `quantity` to `kiosk_api.php`, which reads the price from `products` and writes `kiosk_orders` / `kiosk_order_items`. **Stock never changes here.** |
| **Send to counter** | `includes/kiosk.php` (`kiosk_submit_order`) | Refuses an empty cart, writes the order number (`K-000007`), sets `status = 'submitted'` and `submitted_at`. Stock is still untouched. |
| **Counter queue** | `counter/queue.php`, `assets/js/queue.js` | Lists submitted orders with a `SELECT ... GROUP BY` over `kiosk_orders` and `kiosk_order_items`. `?format=json` returns the same data so the page can refresh itself. |
| **Counter confirmation** | `counter/process.php` | Shows the items next to live stock, lets the cashier change quantities, then on confirm: inserts `transactions`, inserts each `transaction_items` row, updates `products.stock_qty`, inserts a `stock_audit_logs` row per line, and sets the kiosk order to `confirmed`. It first checks the order is still `submitted` and that stock is enough. |
| **POS terminal** | `pos.php`, `assets/js/pos.js` | Search, cart in JavaScript, checkout. The browser sends product ids and quantities only; PHP reads the prices, then does the same four steps as the counter. |
| **Inventory** | `inventory/products.php`, `product_form.php`, `suppliers.php`, `supplier_form.php`, `low_stock.php`, `restock.php` | Plain `SELECT` / `INSERT` / `UPDATE` pages. Editing a product does not change stock; opening stock on a new product and every restock write a `stock_audit_logs` row. Low stock is a `JOIN` between `products` and `suppliers`. |
| **Reports** | `reports/sales.php` | Daily totals with `GROUP BY DATE(trans_date)`, top sellers with `SUM(quantity)` and `GROUP BY`, profit from `(unit_price - cost_price) * quantity`. The archive button saves the day's totals into `daily_sales_archival` (`UPDATE` if the date exists, otherwise `INSERT`). |
| **Logs** | `logs/stock_audit.php`, `logs/login_logs.php` | Filtered, paged `SELECT` queries over the two log tables. |
| **Admin** | `admin/users.php`, `admin/user_edit.php` | Create, edit, deactivate and delete employee accounts. The last active administrator cannot be removed, and an account that appears in sales cannot be deleted. |
| **Dashboard** | `index.php` | A few `COUNT` / `SUM` queries, plus links that depend on the signed-in role. |

---

## 6. Sale confirmation, step by step

This is the most important piece of logic, in `counter/process.php`:

```php
// 1. read the order and check it is still waiting
$order = db_row("SELECT * FROM kiosk_orders WHERE id = $orderId LIMIT 1");
if ($order['status'] !== 'submitted') { /* stop */ }

// 2. read the items and the live stock
$items = db_rows("SELECT ... FROM kiosk_order_items k
                    JOIN products p ON p.id = k.product_id
                   WHERE k.order_id = $orderId");

// 3. check every line against products.stock_qty, then
// 4. insert the sale
$transId = db_insert("INSERT INTO transactions (...) VALUES (...)");

// 5. insert the lines, deduct stock and write the audit rows
foreach ($items as $item) {
    db_query("INSERT INTO transaction_items (...) VALUES (...)");
    db_query("UPDATE products SET stock_qty = $after WHERE id = $productId");
    db_query("INSERT INTO stock_audit_logs (...) VALUES (...)");
}

// 6. close the kiosk order
db_query("UPDATE kiosk_orders SET status = 'confirmed', ... WHERE id = $orderId");
```

`pos.php` uses exactly the same steps for a direct counter sale (without the
kiosk order).

The course lab notes do not cover transactions, triggers or stored procedures,
so the steps are written one after another in PHP. Stock can only change in
these two pages (and in `inventory/restock.php` and `inventory/product_form.php`
for restocking and opening stock).

---

## 7. File map

| File | Purpose |
| --- | --- |
| `includes/db.php` | Two mysqli connections, query helpers, escaping. |
| `includes/auth.php` | Session user, roles, login check, login logging. |
| `includes/kiosk.php` | Kiosk token, cart add/update/remove, submit. |
| `includes/helpers.php` | Config, `base_url()`, `e()`, `money()`, flash messages. |
| `includes/bootstrap.php` | Loads the helpers, database and auth, starts the session. |
| `includes/layout/*` | Shared header (sidebar, topbar, theme toggle) and footer. |
| `sql/*.sql` | Two schemas + demo data. |
| `tests/*.php` | Connection/login test, HTTP test, kiosk-to-POS flow test. |
