# User Guide — Inventory, Audit Logs & Sales Reports

**CSE311.6L — Database Systems Lab · Group 06**
Inventory & Point of Sale System with Self-Service Kiosk Ordering

This guide covers the shared layout and the modules owned by **Jubaer Alam**:
inventory & suppliers, stock adjustment, audit logs, sales reports/archival,
and the shared design used by every page.

---

## 1. Getting the application running

1. Start **Apache** and **MySQL** in XAMPP.
2. Import the three SQL files in order — see [`../sql/README.md`](../sql/README.md):
   `pos_analytics_logs_db.sql` → `pos_store_db.sql` → `seed_data.sql`.
3. Copy `config/config.example.php` to `config/config.php` and set `db_user`,
   `db_pass` and `base_url` for your machine. **Never commit `config.php`.**
4. Open `http://localhost/dbms-project-cse311l/login.php` in a browser.
5. Sign in with a demo account (all passwords are `admin123`):

| Username | Staff account | Role | What they can open |
| --- | --- | --- | --- |
| `admin` | Imrul Kader | Administrator | Dashboard, Inventory, Reports, Audit logs, User accounts |
| `manager1` | Bashar Islam | Manager | Dashboard, Inventory, Reports, Audit logs |
| `cashier1` | Rakib Hossain | Cashier | Dashboard, POS terminal, Kiosk order queue |

Role checks run **server-side** on every page (`require_role(['manager', 'admin'])`),
not just in the navigation menu. A cashier who types an inventory or report URL
directly receives a **403 Access denied** page.

---

## 2. Navigation & shared layout

Files owned by Jubaer:

| File | Purpose |
| --- | --- |
| `includes/layout/header.php` | Sidebar, top bar, role-based navigation, flash messages |
| `includes/layout/footer.php` | Closes the shell and loads shared JavaScript |
| `assets/css/style.css` | Responsive design with Catppuccin Latte/Mocha light and dark themes (cards, tables, forms, badges, charts, login) |
| `assets/css/fonts.css`, `assets/fonts/` | Bundled Inter (UI) and JetBrains Mono (codes/numbers) fonts |
| `assets/js/app.js` | Mobile sidebar toggle, flash dismissal, `data-confirm` prompts |
| `assets/js/theme.js` | Light/dark theme switch saved in `localStorage` |

The layout is mobile-friendly: below 960 px the sidebar slides in from the left
using the hamburger button in the top bar.

### Minimal page template (for teammates adding pages)

```php
<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_role(['manager', 'admin']);          // or ['cashier'] for counter pages

$page_title    = 'Page title';
$page_subtitle = 'Optional subtitle';
$active_nav    = 'inventory.products';        // key from header.php nav definitions
$page_actions  = '<a class="btn btn-primary" href="...">Action</a>';

require __DIR__ . '/../includes/layout/header.php';
// ... page content ...
require __DIR__ . '/../includes/layout/footer.php';
```

`includes/db.php` (Fahim Ahmed) is the two-database connection layer:

| Helper | Purpose |
| --- | --- |
| `db_store()` | mysqli connection to `pos_store_db` (users, catalog, kiosk, sales) |
| `db_logs()` | mysqli connection to `pos_analytics_logs_db` (audit, login events, archive) |
| `db_query($sql, $role)` | Runs a query; stops with a readable message on error |
| `db_insert($sql, $role)` | Runs an `INSERT` and returns the new id |
| `db_rows($sql, $role)` | All rows of a query as an array |
| `db_row($sql, $role)` | First row, or `null` |
| `db_value($sql, $role)` | First column of the first row |
| `db_escape($value)` | Escapes a value for `pos_store_db` (adds the quotes) |
| `db_escape_logs($value)` | Escapes a value for `pos_analytics_logs_db` |

Both connections use `mysqli_connect()` on the same MariaDB instance.
`includes/auth.php` holds the session helpers: `current_user()`,
`require_login()`, `require_role()`, `has_role()`, `role_label()` and
`auth_attempt()` (which also writes the login log rows).

**Admins only:** `admin/users.php` lets an administrator create and edit
employee accounts, deactivate or reactivate them, and delete accounts with no
sales history (accounts linked to transactions or confirmed kiosk orders must
be deactivated instead). The currently signed-in account cannot delete,
deactivate or demote itself, and the last active administrator is protected.

---

## 3. Manager / admin workflow

### 3.1 Products — `inventory/products.php`

- Search by name, SKU or barcode; filter by category, supplier, active status
  and stock level (low / out of stock).
- **+ Add product** (`inventory/product_form.php`): captures name, SKU, optional
  barcode, description, category, supplier, selling price, cost price, low-stock
  threshold, active flag and optional **opening stock**.
  - Opening stock is saved as 0 first, then updated with a single
    `UPDATE products SET stock_qty = ...`, and a `restock` row is inserted into
    `stock_audit_logs`.
  - Selling price below cost price is rejected as a sanity check.
  - A duplicate SKU or barcode is reported on the form.
- **Edit** changes pricing, cost, category, supplier, alert threshold and active
  flag. Stock is intentionally **not** editable here — use Restock & adjust so
  the change is written to the audit log.
- **Deactivate / Activate** toggles `products.is_active` with a confirmation
  prompt. Inactive products disappear from the kiosk catalog and the POS view.

### 3.2 Suppliers — `inventory/suppliers.php`

- Search suppliers by company, contact, phone or email.
- Shows how many products each supplier provides and how many of those are
  currently low on stock.
- **Add / Edit** (`inventory/supplier_form.php`) checks the required company and
  phone fields and the email format.
- **Delete** is refused with a friendly message when any product still uses the
  supplier (the foreign key would break).

### 3.3 Low-stock alerts — `inventory/low_stock.php`

- Uses a `SELECT ... JOIN` between `products` and `suppliers` (no cost price
  shown).
- Summary cards: items needing reorder, out-of-stock count, units short of the
  threshold.
- Each product card shows on-hand quantity, minimum alert level, a suggested
  order quantity (`2 × min_alert − stock_qty`, at least 1), supplier name,
  click-to-call phone and a pre-filled "Restock" button.
- "Restock N units" opens Restock & adjust with the product, mode `in` and
  quantity preselected.

### 3.4 Restock & adjust — `inventory/restock.php`

- **Stock in** = receiving a shipment → logged as `restock`.
- **Stock out** = damage, wastage or correction → logged as
  `manual_adjustment`.
- The page reads the current `stock_qty`, refuses a result below zero, then runs
  `UPDATE products SET stock_qty = ...` and inserts one `stock_audit_logs` row
  with the before and after values.
- The right-hand panel shows the 8 latest audit movements; the product table
  below lets you preselect any product.

### 3.5 Sales & revenue — `reports/sales.php`

- Date-range filter (defaults to the current month) with quick ranges for Today,
  Last 7 days, This month and Last 30 days.
- **KPI cards**: net sales, gross sales + discounts, completed transactions +
  items sold, gross profit + margin.
- **Revenue trend**: pure CSS bar chart of net sales per day.
- **Daily sales breakdown**: `GROUP BY DATE(trans_date)` over `transactions`,
  joined with a per-day `SUM` of units sold and profit calculated from
  `(unit_price − cost_price) × quantity`.
- **Top 5 best sellers**: `SUM(quantity)` grouped by product, newest period.
- **End-of-day archive**: pick a date and click *Archive / refresh day*. PHP adds
  up the day's sales and saves them into `daily_sales_archival` (`UPDATE` when the
  date already exists, otherwise `INSERT`), so re-running a date is safe. Future
  dates are refused.
- **Archived daily summaries**: latest 14 rows from
  `pos_analytics_logs_db.daily_sales_archival`.

> Profit is calculated with each product's **current** `cost_price`, because the
> schema does not store the cost at sale time. Mention this assumption in the report.

### 3.6 Stock audit log — `logs/stock_audit.php`

- Reads `pos_analytics_logs_db.stock_audit_logs`, written by the POS page, the
  counter confirmation, the restock page and the product form.
- Filters: product name / notes, change type, source (`reference_type`),
  from/to date. Newest rows first, 20 per page.
- Summary cards respect the active filters: matching events, units added, units
  removed, distinct products.
- Each row shows timestamp, product snapshot name + id, change-type badge,
  signed quantity change, before → after stock, reference chip (`sale #12`,
  `manual`) and notes.

### 3.7 Login activity — `logs/login_logs.php`

- Filters: username / IP address, event type (`login`, `failed_login`, `logout`),
  from/to date. 20 per page.
- Summary cards: matching events, successful logins, failed attempts, sign-outs.
- `login.php`, `logout.php` and `auth_attempt()` write these rows; the login page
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
Browser tabs on the same origin share the kiosk cookie, so they show the same
cart. When the customer presses **Send to counter**, the kiosk shows only the
order number (for example `K-000002`) and asks the customer to tell that number
to the cashier so the counter can match the right order. The kiosk does not poll
order status; a **Start a new order** button opens a fresh empty cart for the
next customer.

---

## 5. Database safety checklist

| Rule | How the implementation respects it |
| --- | --- |
| Escape every value from the browser | Queries are built with `db_escape()` / `db_escape_logs()` (`mysqli_real_escape_string()`); numbers are cast with `(int)` / `(float)` |
| Role enforcement on every page | `require_role(['manager','admin'])` at the top of every inventory/report/log page |
| Stock changes only in the sale and restock pages | `counter/process.php`, `pos.php`, `inventory/restock.php` and the opening-stock step in `inventory/product_form.php` |
| Audit table is append-only | No `UPDATE` or `DELETE` against `stock_audit_logs` / `user_login_logs` anywhere in PHP |
| Archive is a plain query | The archive button adds up the day in SQL, then runs one `INSERT` or `UPDATE` on `daily_sales_archival` |
| Prices from the database | The browser sends only product ids and quantities; PHP reads `products.price` |
| Output escaping | All dynamic output passes through `e()` (`htmlspecialchars` with `ENT_QUOTES`) |
| Passwords | `password_hash()` / `password_verify()` only; the hash is never shown or put in the session |
| No secrets committed | `config/config.php` is gitignored; the helpers show a setup message if it is missing |
