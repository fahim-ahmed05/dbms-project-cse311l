# Application Architecture - Database Interaction & Authentication

**CSE311.6L - Group 06**
Inventory & Point of Sale (POS) System with Self-Service Kiosk Ordering

This document explains how the PHP website talks to the two databases and how
employee authentication, sessions, CSRF protection and role-based access are
implemented. It is written for the project report and for teammates who need
to understand or defend the code.

---

## 1. Overview

- **Stack:** HTML, CSS, JavaScript, PHP (no framework), MySQL/MariaDB on XAMPP.
- **Two databases on one server instance:**
  - `pos_store_db` - live operational data (users, products, kiosk carts, sales).
  - `pos_analytics_logs_db` - append-only audit logs and archived reports.
- **Entry point for every PHP page:** `includes/bootstrap.php`.

```text
Browser request
   |
   v
php page (login.php, pos.php, inventory/products.php, ...)
   |
   v
includes/bootstrap.php
   1. helpers.php   -> config/config.php, base_url(), e(), flash()
   2. db.php        -> db_store(), db_logs(), db_transaction()
   3. auth.php      -> sessions, roles, CSRF, login/lockout helpers
   4. db_sync_timezone()
   5. auth_start_session()
   6. auth_check_timeout()
   |
   v
Page controller: require_role(...), require_csrf(), PDO queries
   |
   v
HTML rendered by includes/layout/header.php and footer.php
```

Both databases must use **InnoDB** and live on the **same server instance**.
That is what allows a trigger, a stored procedure, or a single transaction to
change rows in both schemas atomically.

---

## 2. How the website connects to the database

### 2.1 Configuration

Database credentials live in `config/config.php`, which is copied from
`config/config.example.php` and listed in `.gitignore`. It is **never committed**.
`includes/helpers.php` loads it through `app_config()`; if the file is missing,
the app shows a setup message instead of crashing with a stack trace.

`config/config.php` defines the host, port, user, password, charset, the two
database names, `base_url`, and optional session/lockout settings.

### 2.2 Two PDO connection helpers - `includes/db.php`

The connection layer opens **two separate PDO connections** using the same
credentials:

| Helper | Database | Used for |
| --- | --- | --- |
| `db_store()` | `pos_store_db` | users, products, suppliers, kiosk carts, transactions |
| `db_logs()` | `pos_analytics_logs_db` | login logs, stock audit logs, archived daily sales |

Because both databases are on one MariaDB server, SQL can reference the other
schema by its full name, for example:

```sql
INSERT INTO pos_analytics_logs_db.stock_audit_logs (...)
```

That is how triggers in `pos_store_db` write audit rows into the logs database
inside the same transaction.

The PDO options are:

- `PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION` - database errors are caught.
- `PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC` - rows come back as arrays.
- `PDO::ATTR_EMULATE_PREPARES => false` - **native prepared statements**; user
  input is sent separately from SQL and cannot be treated as SQL code.
- `PDO::ATTR_STRINGIFY_FETCHES => false` - numeric values keep their types.
- `PDO::ATTR_PERSISTENT => false` - no persistent connections.
- Session `sql_mode` is set to strict mode so invalid values fail loudly.

Connection errors are wrapped in a friendly message that never exposes the
password or raw DSN.

### 2.3 Transactions and helper functions

- `db_transaction($callback, $role)` runs a block of work inside a transaction,
  commits on success, rolls back and rethrows on any exception, and **refuses
  to nest** on the same connection.
- `db_value($sql, $params, $role)` reads a single scalar with a prepared
  statement.
- `db_sync_timezone()` matches PHP's timezone to the MariaDB server clock so
  PHP timestamps and SQL `NOW()`/`CURDATE()` agree.
- `db_diagnostics()` produces the health report displayed on
  `admin/db_status.php` (server version, same-server check, InnoDB coverage,
  object counts).
- `db_is_duplicate_key($e)` detects duplicate-key violations (SQLSTATE `23000`).

**Important rule:** stored procedures that manage their own transaction
(`sp_confirm_kiosk_order`, `sp_archive_daily_sales`) are called directly and are
**never** wrapped in `db_transaction()` / `beginTransaction()`.

### 2.4 Database-enforced invariants

The schema does real work inside MariaDB, not just in PHP:

- **`transaction_items.line_total`** is a generated column. PHP never inserts
  or updates it.
- **`trg_transaction_items_bi`** rejects non-positive quantities and sales that
  exceed available stock.
- **`trg_transaction_items_ai`** deducts `products.stock_qty` after a sale line
  is inserted and writes a `stock_audit_logs` row.
- **`trg_transaction_items_ad`** restocks products when a sale line is deleted.
- **`trg_products_au`** audits manual stock changes and uses session variables
  `@pos_ctx_type` / `@pos_ctx_id` so sale deductions are not double-logged as
  manual edits.
- **`sp_submit_kiosk_order`** validates the cart and marks an order `submitted`
  without touching stock.
- **`sp_confirm_kiosk_order`** locks the kiosk order, creates the sale, fires
  the stock triggers, marks the order `confirmed`, and commits or rolls back
  everything in one transaction.
- **`sp_archive_daily_sales`** recalculates an archived daily summary row in
  `pos_analytics_logs_db.daily_sales_archival`.

---

## 3. How each application area uses the database

| Area | Main files | Database interaction |
| --- | --- | --- |
| **Login / logout** | `login.php`, `logout.php`, `includes/auth.php` | Reads `pos_store_db.users`, verifies the password hash with `password_verify()`, updates `last_login_at`, writes `login` / `failed_login` / `logout` rows to `pos_analytics_logs_db.user_login_logs`. |
| **Kiosk catalog and cart** | `kiosk.php`, `kiosk_api.php`, `includes/kiosk.php` | Creates an anonymous `kiosk_sessions` row; reads only `vw_kiosk_catalog` (no cost price or supplier data); writes `kiosk_orders` / `kiosk_order_items` in `building` status. Cart edits run through prepared statements and `db_transaction()` where needed. **Stock is never changed here.** |
| **Send to counter** | `includes/kiosk.php` | Calls `CALL sp_submit_kiosk_order(?)`; the procedure rejects empty carts and sets status `submitted`. No PHP transaction wraps the call. |
| **Counter queue** | `counter/queue.php` | Reads `vw_kiosk_pending_orders` for submitted orders; the JSON endpoint lets the queue auto-refresh. |
| **Counter order processing** | `counter/process.php` | Reads live stock and order items; cashier quantity adjustments update `kiosk_order_items`; confirmation calls `CALL sp_confirm_kiosk_order(order_id, cashier_id, payment_method)` directly. Receipt is read back from the created transaction. |
| **Direct POS sale** | `pos.php` | Reads products with prepared statements; checkout inserts into `transactions` and `transaction_items` inside `db_transaction()`. Stock deduction and audit logging happen through the `transaction_items` triggers. Prices come from the database, never the browser. |
| **Inventory & suppliers** | `inventory/products.php`, `inventory/product_form.php`, `inventory/suppliers.php`, `inventory/supplier_form.php` | CRUD operations on `products`, `categories`, `suppliers` (manager/admin only); all queries use prepared statements. Editing a product never changes `stock_qty`; opening stock for a new product is set by an audited `UPDATE` that fires `trg_products_au`. |
| **Restock & low stock** | `inventory/restock.php`, `inventory/low_stock.php` | Low-stock alerts read `vw_low_stock`. Restock performs an explicit `UPDATE products SET stock_qty = ...`, which fires `trg_products_au` to write the audit row; the change and audit are committed together. |
| **Sales reports & archive** | `reports/sales.php` | Reads `vw_daily_sales`, `vw_top_selling_products`, and `transactions`; the archive button calls `CALL pos_analytics_logs_db.sp_archive_daily_sales(?)` without wrapping it in a PHP transaction. |
| **Audit & login logs** | `logs/stock_audit.php`, `logs/login_logs.php` | Read-only queries against `pos_analytics_logs_db.stock_audit_logs` and `user_login_logs`, with filters and pagination using bound parameters. Audit tables are append-only; PHP never updates or deletes them. |
| **Admin account management** | `admin/users.php`, `admin/user_edit.php` | Admin-only CRUD on `pos_store_db.users`; passwords stored with `password_hash()`. Deleting accounts linked to sales or confirmed kiosk orders is blocked to preserve history. |
| **Admin database status** | `admin/db_status.php` | Uses `db_diagnostics()` to show both schemas, the shared server check, InnoDB status, and expected objects. Password is never displayed. |

### Kiosk identity

A kiosk is **not** an employee account. On first use the app creates a row in
`pos_store_db.kiosk_sessions` with a random `session_token`; the token is kept
in an HttpOnly cookie and in browser `localStorage`. Cart requests are matched
to that anonymous session. Submitting shows only the order number and does not
poll order status.

---

## 4. How authentication is handled

Authentication code lives in `includes/auth.php`; the pages use its helpers
instead of reading `$_SESSION` directly.

### 4.1 Session start and cookie settings

`auth_start_session()` starts a session named `pos_session` with:

- `session.use_strict_mode = 1` - PHP rejects attacker-chosen session IDs.
- `session.use_only_cookies = 1` - no session ID in URLs.
- `HttpOnly` cookie - JavaScript cannot read it.
- `SameSite=Lax` - reduces cross-site request exposure.
- `secure` flag when the request is HTTPS.
- cookie path `/`, lifetime 0 (until browser closes), garbage-collection
  lifetime at least as long as the absolute session timeout.

### 4.2 What is stored in the session

On successful sign-in, `auth_login()` stores only:

- `user` - `id`, `full_name`, `username`, `role`
- `login_time` - when sign-in happened
- `last_activity` - last request time
- `user_agent_hash` - SHA-256 hash of the browser User-Agent
- `csrf_token` - generated later on demand

Password hashes and passwords are **never** stored in the session.

`auth_login()` also calls `session_regenerate_id(true)` to prevent session
fixation and removes the pre-login CSRF token so it cannot be reused.

### 4.3 Sign-in flow (`login.php` + `auth_attempt()`)

1. `login.php` requires the bootstrap.
2. A POST must include a valid CSRF token (`verify_csrf()`).
3. `auth_attempt($username, $password)` trims and limits the username.
4. `auth_lockout_state()` checks how many `failed_login` rows exist in
   `pos_analytics_logs_db.user_login_logs` for the same **username + IP** inside
   the lockout window. If the limit is reached, sign-in is refused with a
   retry message and `login.php` sends a `Retry-After` header.
5. A prepared statement selects the user row from `pos_store_db.users` by
   username.
6. `password_verify()` checks the password. For an unknown username, PHP still
   verifies against a dummy hash so unknown-user and wrong-password attempts
   take similar time.
7. If the password is correct and `is_active = 1`:
   - `password_needs_rehash()` upgrades an old hash on the next successful login.
   - `users.last_login_at` is updated.
   - A `login` row is appended to `user_login_logs`.
   - `auth_login()` stores the safe user fields and rotates the session ID.
   - The user is redirected to `index.php`.
8. On failure:
   - A `failed_login` row is appended (with `user_id = NULL` when the username
     does not exist or the password did not match).
   - Unknown user and wrong password both show
     `Invalid username or password.`; a correctly authenticated but deactivated
     account is told that the account is deactivated.
   - After some attempts the message warns how many attempts remain before a
     temporary lock.
9. Audit logging is best-effort: `auth_record_event()` catches failures so a
   logging problem never blocks sign-in.

### 4.4 Password rules and storage

- Passwords are stored only as `password_hash($password, PASSWORD_DEFAULT)`.
- `auth_password_problem()` requires at least 8 characters and a mix of letters
  and numbers for new/reset passwords.
- Demo seed accounts (`admin`/Imrul Kader, `manager1`/Bashar Islam, `cashier1`/Rakib Hossain) use `admin123`; these are
  demo-only credentials.
- Password hashes are never rendered in HTML forms or pages; edit forms leave
  password fields blank and only update the hash when a new password is entered.

### 4.5 Session timeouts and hijacking checks

`includes/bootstrap.php` calls `auth_check_timeout()` on every request. A
session is invalid if:

- it has been idle longer than `session_idle_timeout` (default 1800 seconds),
- it is older than `session_absolute_timeout` (default 28800 seconds), or
- the browser's User-Agent hash no longer matches the one stored at sign-in.

When a session expires, the app records a best-effort `logout` event for the
employee, clears the session, rotates the session ID, and shows a warning flash
asking the user to sign in again. `require_login()` also checks the session
again so a page included on its own still fails safely.

### 4.6 Sign-out

`logout.php` accepts **POST only** and requires a valid CSRF token. It writes a
`logout` event, calls `auth_logout()` (clears `$_SESSION` and rotates the ID),
queues the "You have been signed out." flash, and redirects to `login.php`. A
GET request cannot log someone out.

### 4.7 CSRF protection

- `csrf_token()` creates a random 32-byte token stored per session and shown as
  64 hex characters.
- `csrf_field()` prints `<input type="hidden" name="csrf_token" ...>` inside
  every POST form.
- `verify_csrf()` compares tokens with `hash_equals()`.
- `require_csrf()` rejects a POST without a valid token: it returns HTTP 400,
  queues "Security token expired", and redirects back without changing data.
- The token is rotated on sign-in. Kiosk API requests use `kiosk_verify_csrf()`,
  which accepts the same session CSRF token from the POST body or the
  `X-CSRF-Token` header.

### 4.8 Roles and page protection

The `users.role` column is an `ENUM('cashier', 'manager', 'admin')`.

| Role | Allowed areas |
| --- | --- |
| `cashier` | POS terminal, kiosk queue, counter order processing, own dashboard |
| `manager` | Cashier areas plus inventory, suppliers, restock, reports, stock/login logs |
| `admin` | Everything, plus user accounts and database status |

Role checks are enforced in PHP on **every** page, not just in the sidebar:

- `require_login()` redirects signed-out visitors to `login.php`.
- `require_role(['manager', 'admin'])` or `require_role(['admin'])` calls
  `deny_access()` for the wrong role, which renders a styled **403** page and
  exits.
- `has_role()`, `is_manager()`, and `is_cashier()` decide which navigation
  links and dashboard cards are shown. Hiding links is only a convenience; the
  page-level `require_role()` call is the real security boundary.
- The public kiosk pages do not use employee login; they operate through the
  anonymous kiosk session token.

### 4.9 Admin account safeguards

`admin/users.php` and `admin/user_edit.php` are admin-only and require CSRF on
all changes.

- Usernames must be unique and match `^[A-Za-z0-9._-]{3,50}$`.
- The signed-in administrator cannot delete, deactivate, or demote their own
  account.
- The last active administrator cannot be deactivated, demoted, or deleted.
- Accounts referenced by sales or confirmed kiosk orders cannot be hard-deleted;
  they must be deactivated to preserve the audit trail.
- When an administrator edits their own name, username, or role, the session's
  cached user fields are updated so the topbar reflects the change immediately.

### 4.10 Output escaping and error handling

- All dynamic HTML output is escaped with `e()` (`htmlspecialchars` with
  `ENT_QUOTES`), reducing XSS risk.
- Database errors are caught and shown as friendly messages on user-facing
  pages; credentials, SQL, and stack traces are not shown to normal users.
- `config/config.php`, `.env`, logs, and local database dumps are gitignored.

---

## 5. Security notes and design limitations

1. **Audit database failure fails open for lockout checks.** If
   `pos_analytics_logs_db` is unreachable, `auth_lockout_state()` returns
   "not locked" so users can still reach the sign-in attempt; the connection
   error then appears when the attempt tries to read/write the database.
2. **Transactions are intentionally non-nesting.** Kiosk confirmation and daily
   archiving are owned by stored procedures; wrapping them in a PHP transaction
   would break the single-transaction guarantee.
3. **Kiosk sessions are anonymous by design.** They identify a cart, not a
   person, and cannot access employee pages.
4. **The two databases are deliberately decoupled.** There are no
   cross-database foreign keys; audit rows keep a `product_id` plus
   `reference_type` / `reference_id` and a snapshot of the product name.
5. **Login screen kiosk button is a public link.** It only opens the anonymous
   kiosk and never exposes employee data.

---

## 6. Quick file map

| File | Responsibility |
| --- | --- |
| `includes/bootstrap.php` | Single include for every page; starts DB/auth/session checks. |
| `includes/db.php` | Two PDO connections, prepared statements, transactions, diagnostics. |
| `includes/auth.php` | Sessions, login/logout, password checks, lockout, CSRF, roles. |
| `includes/helpers.php` | Config loading, URLs, escaping, flash messages, input helpers. |
| `includes/kiosk.php` | Anonymous kiosk session, cart helpers, `sp_submit_kiosk_order`. |
| `login.php`, `logout.php` | Sign-in form and sign-out handler. |
| `index.php` | Role-aware dashboard. |
| `admin/db_status.php` | Admin database health page. |
| `admin/users.php`, `admin/user_edit.php` | Admin account management. |
| `kiosk.php`, `kiosk_api.php` | Public kiosk page and JSON cart endpoints. |
| `counter/queue.php`, `counter/process.php` | Counter queue and kiosk confirmation. |
| `pos.php` | Direct cashier POS sales. |
| `inventory/*.php` | Products, suppliers, low stock, restock. |
| `reports/sales.php` | Sales report and daily archive action. |
| `logs/stock_audit.php`, `logs/login_logs.php` | Audit and login log viewers. |
| `sql/*.sql` | Schemas, views, triggers, procedures, seed data. |
| `config/config.example.php` | Config template; real `config.php` stays local. |
| `tests/*.php` | Automated checks for the DB layer, auth, security, and POS flow. |

For test instructions see `docs/TESTING_AUTH.md`, `docs/TESTING_POS.md`, and
`docs/TESTING.md`. Schema notation is in `SCHEMA.md`.
