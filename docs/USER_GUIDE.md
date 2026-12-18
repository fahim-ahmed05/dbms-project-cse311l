# User Guide — Inventory, Audit Logs & Sales Reports

**CSE311.6L — Database Systems Lab · Group 06**
Inventory & Point of Sale System with Self-Service Kiosk Ordering

This guide covers the shared layout and the modules owned by **Jubaer Alam**:
inventory & suppliers, stock adjustment, audit logs, sales reports/archival,
and the shared design used by every page.

---

## 1. Getting the application running

1. Start **Apache** and **MySQL** in XAMPP.
2. Import the four SQL files in order — see [`../sql/README.md`](../sql/README.md):
   `pos_analytics_logs_db.sql` → `pos_store_db.sql` → `analytics_routines.sql` → `seed_data.sql`.
3. Copy `config/config.example.php` to `config/config.php` and set `db_user`,
   `db_pass` and `base_url` for your machine. **Never commit `config.php`.**
4. Open `http://localhost/dbms-project-cse311l/login.php` in a browser.
5. Sign in with a demo account (all passwords are `admin123`):

| Username | Staff account | Role | What they can open |
| --- | --- | --- | --- |
| `admin` | Imrul Kader | Administrator | Dashboard, Inventory, Reports, Audit logs, User accounts and Database status |
| `manager1` | Bashar Islam | Manager | Dashboard, Inventory, Reports, Audit logs |
| `cashier1` | Rakib Hossain | Cashier | Dashboard, POS terminal, Kiosk order queue |

Role checks run **server-side** on every page (`require_role(['manager', 'admin'])`),
not just in the navigation menu. A cashier who types an inventory or report URL
directly receives a styled **403 Access denied** page.

---

## 2. Navigation & shared layout

Files owned by Jubaer:

| File | Purpose |
| --- | --- |
| `includes/layout/header.php` | Sidebar, top bar, role-based navigation, flash messages |
| `includes/layout/footer.php` | Closes the shell and loads shared JavaScript |
| `assets/css/style.css` | Complete responsive design system with Catppuccin Latte/Mocha light and dark themes (cards, tables, forms, badges, charts, login) |
| `assets/css/fonts.css`, `assets/fonts/` | Bundled Inter (UI) and JetBrains Mono (codes/numbers) fonts |
| `assets/js/app.js` | Mobile sidebar toggle, flash dismissal, `data-confirm` prompts |
| `assets/js/theme.js` | Light/dark theme switch saved in `localStorage` (Catppuccin Latte / Mocha) |

The layout is mobile-friendly: below 960 px the sidebar slides in from the left
using the hamburger button in the top bar.

The interface uses **Inter** for text and **JetBrains Mono** for codes/numbers,
served from the local `assets/fonts/` files (no external font requests). It
starts in **Catppuccin Latte** (light) or **Mocha** (dark) based on the operating
system preference, and the sun/moon button in the top bar (top-right on the
login screen and kiosk) switches themes and remembers the choice in
`localStorage`.

### Minimal page template (for teammates adding pages)

```php
<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);          // omit for cashier pages / use ['cashier']

$page_title    = 'Page title';
$page_subtitle = 'Optional subtitle';
$active_nav    = 'inventory.products';        // key from header.php nav definitions
$page_actions  = '<a class="btn btn-primary" href="...">Action</a>';

require __DIR__ . '/../includes/layout/header.php';
// ... page content ...
require __DIR__ . '/../includes/layout/footer.php';
```

`includes/db.php` (Fahim Ahmed) is the **final** two-database connection layer:

| Helper | Purpose |
| --- | --- |
| `db_store()` | PDO handle to `pos_store_db` (users, catalog, kiosk, sales) |
| `db_logs()` | PDO handle to `pos_analytics_logs_db` (audit, login events, archive) |
| `db_transaction($fn)` | Runs work in one transaction; rolls back and re-throws on error; refuses to nest |
| `db_value($sql, $params)` | Prepared scalar read |
| `db_diagnostics()` | Schema/engine/server health snapshot (used by `admin/db_status.php`) |

Both handles are real prepared statements (`ATTR_EMULATE_PREPARES = false`)
pointing at the same MariaDB instance, so a trigger can write to the audit
schema inside the same transaction. `includes/auth.php` is likewise Fahim's
final version: session, `current_user()`, `require_login()`, `require_role()`,
`csrf_field()`, `require_csrf()`, plus `auth_attempt()` (brute-force limited
sign-in), idle/absolute session timeouts and `auth_record_event()`.

**Admins only:** `admin/db_status.php` shows both schemas, the shared server
instance check, InnoDB coverage and the expected table/view/trigger/routine
counts — the quickest way to confirm the import order was followed.
`admin/users.php` lets an administrator create and edit employee accounts,
deactivate or reactivate them, and delete accounts with no sales history
(accounts linked to transactions or confirmed kiosk orders must be deactivated
to preserve the audit trail). The currently signed-in account cannot delete,
deactivate or demote itself, and the last active administrator is protected.

---

## 3. Manager / admin workflow

### 3.1 Products — `inventory/products.php`

- Search by name, SKU or barcode; filter by category, supplier, active status
  and stock level (low / out of stock).
- **+ Add product** (`inventory/product_form.php`): captures name, SKU, optional
  barcode, description, category, supplier, selling price, cost price, low-stock
  threshold, active flag and optional **opening stock**.
  - Opening stock is inserted as 0 and then incremented with a single
    `UPDATE products SET stock_qty = ?`, which fires `trg_products_au` and writes
    a `restock` row to `stock_audit_logs` inside the same transaction.
  - Selling price below cost price is rejected as a sanity check.
  - Duplicate SKU/barcode (SQLSTATE `23000`) is reported on the form, not as a crash.
- **Edit** changes pricing, cost, category, supplier, alert threshold and active
  flag. Stock is intentionally **not** editable here — use Restock & adjust so the
  change is audited.
- **Deactivate / Activate** toggles `products.is_active` with a confirmation
  prompt. Inactive products disappear from `vw_kiosk_catalog` and the POS view.

### 3.2 Suppliers — `inventory/suppliers.php`

- Search suppliers by company, contact, phone or email.
- Shows how many products each supplier provides and how many of those are
  currently low on stock.
- **Add / Edit** (`inventory/supplier_form.php`) validates required company/phone
  and email format.
- **Delete** is refused with a friendly message when any product still
  references the supplier (preserves the foreign key).

### 3.3 Low-stock alerts — `inventory/low_stock.php`

- Reads only the `vw_low_stock` view (no cost price exposed).
- Summary cards: items needing reorder, out-of-stock count, units short of
  threshold.
- Each product card shows on-hand quantity, minimum alert level, a suggested
  order quantity (`2 × min_alert − stock_qty`, at least 1), supplier name,
  click-to-call phone and a pre-filled "Restock" button.
- "Restock N units" opens Restock & adjust with product, mode `in` and quantity
  preselected.

### 3.4 Restock & adjust — `inventory/restock.php`

- **Stock in** = receiving a shipment → logged by the trigger as `restock`.
- **Stock out** = damage, wastage or correction → logged as `manual_adjustment`.
- The update runs inside a small transaction using `SELECT ... FOR UPDATE` on
  the product row, then `UPDATE products SET stock_qty = stock_qty + ?`.
  - Negative resulting stock is refused before any write.
  - The trigger `trg_products_au` writes the audit row in the same transaction;
    PHP never inserts a duplicate audit row.
- The right-hand panel shows the 8 latest audit movements; the product table
  below lets you preselect any product.

### 3.5 Sales & revenue — `reports/sales.php`

- Date-range filter (defaults to the current month) with quick ranges for Today,
  Last 7 days, This month and Last 30 days.
- **KPI cards**: net sales, gross sales + discounts, completed transactions +
  items sold, gross profit + margin.
- **Revenue trend**: pure CSS bar chart of net sales per day.
- **Daily sales breakdown**: data from the `vw_daily_sales` view merged with a
  per-day aggregate of units sold and profit calculated from
  `(unit_price − cost_price) × quantity`.
- **Top 5 best sellers**: read from `vw_top_selling_products`.
- **End-of-day archive**: pick a date and click *Archive / refresh day*. PHP calls
  `CALL pos_analytics_logs_db.sp_archive_daily_sales(?)` using a prepared statement
  (database-qualified because the PDO connection's default schema is `pos_store_db`)
  — the procedure runs its own transaction and upserts `daily_sales_archival`, so
  re-running a date is safe. Future dates are rejected.
- **Archived daily summaries**: latest 14 rows from
  `pos_analytics_logs_db.daily_sales_archival`.

> Profit is calculated with each product's **current** `cost_price`, because the
> schema does not snapshot cost at sale time. Mention this assumption in the report.

### 3.6 Stock audit log — `logs/stock_audit.php`

- Reads the append-only, decoupled `pos_analytics_logs_db.stock_audit_logs`.
- Filters: product name / notes, change type, source (`reference_type`),
  from/to date. Newest rows first, 20 per page.
- Summary cards respect the active filters: matching events, units added, units
  removed, distinct products.
- Each row shows timestamp, product snapshot name + id, change-type badge,
  signed quantity change, before → after stock, reference chip (`sale #12`,
  `void #12`, `manual`) and notes.

### 3.7 Login activity — `logs/login_logs.php`

- Filters: username / IP address, event type (`login`, `failed_login`, `logout`),
  from/to date. 20 per page.
- Summary cards: matching events, successful logins, failed attempts, sign-outs.
- The login and logout pages write these rows automatically; `login.php` also
  never reveals whether a username exists.

### 3.8 User accounts — `admin/users.php`

- Admin-only page (managers and cashiers receive 403).
- **Create account**: full name, username, role, optional email/phone, and a
  password (at least 8 characters mixing letters and numbers). Passwords are
  stored with `password_hash()` and never displayed.
- **Edit** (`admin/user_edit.php`): update the account's full name, username,
  role, email, phone or active status, and optionally set a new password
  (leave the password fields blank to keep the current one).
- **Deactivate / Activate** toggles `users.is_active`; deactivated employees
  cannot sign in.
- **Delete** removes an account only when it has no sale or kiosk confirmation
  history. Accounts referenced by those records must be deactivated instead.
- The signed-in account cannot be deleted, deactivated or demoted, and the last
  active administrator is protected.

---

## 4. Cashier workflow (shared shell)

Cashiers see only the counter tools in the sidebar and dashboard:

- **POS terminal** — `pos.php` (owned by Ariful)
- **Kiosk order queue** — `counter/queue.php` (owned by Ariful)

Their dashboard shows the number of kiosk orders waiting and their completed
sales count for today, with no inventory, pricing or report data.

The customer kiosk is the standalone public page `kiosk.php` (owned by Ariful);
it opens from the **Open customer kiosk** button on the login page and is not
shown in the employee sidebar. Customers use it without an employee sign-in.

**Kiosk session:** a kiosk is anonymous and is not tied to a cashier account.
Browser tabs on the same origin share the kiosk cookie/session token, so they
show the same cart. When the customer presses **Send to counter**, the kiosk
shows only the order number (for example `K-000002`) and asks the customer to
tell that number to the cashier so the counter can match the right order. The
kiosk does not poll order status; a **Start a new order** button opens a fresh
empty cart for the next customer.

---

## 5. Database safety checklist

| Rule (from `AGENTS.md`) | How the implementation respects it |
| --- | --- |
| Prepared statements for all user input | Every query uses PDO `prepare()` with bound parameters; `LIMIT/OFFSET` bound as integers |
| Role enforcement on every page | `require_role(['manager','admin'])` at the top of every inventory/report/log page |
| Stock only changes via triggers | Inventory edits never write `stock_qty` directly except the restock transaction's single `UPDATE`, which fires `trg_products_au` |
| Audit table is append-only | No `UPDATE` or `DELETE` against `stock_audit_logs` / `user_login_logs` anywhere in PHP |
| Archive procedure owns its transaction | `CALL pos_analytics_logs_db.sp_archive_daily_sales(?)` is executed directly, never wrapped in `beginTransaction()` |
| Prices from the database | Product form stores `price`/`cost_price`; reports read transaction line prices from the DB |
| XSS protection | All dynamic output passes through `e()` (`htmlspecialchars` with `ENT_QUOTES`) |
| CSRF protection | Every POST form sends `csrf_field()` and handlers call `require_csrf()`; tokens are rotated on sign-in |
| Session hardening | HttpOnly + SameSite=Lax cookie, strict mode, id rotation on login/logout, idle and absolute timeouts, user-agent binding |
| Brute-force protection | `auth_attempt()` locks a username+IP pair after N failed sign-ins inside the window and writes `failed_login` rows |
| Two-database atomicity | `db_store()` and `db_logs()` are checked to share one `@@server_id`; every table is verified to be InnoDB |
| No secrets committed | `config/config.php` is gitignored; helpers show a setup message if missing |
