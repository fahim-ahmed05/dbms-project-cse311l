# AGENTS.md — Project Working Agreement

This file is the single source of truth for the project. **Teammates:** read it
before changing anything. **AI agents:** treat the rules below as hard
constraints, not suggestions.

---

## 1. Project

**CSE311.6L — Database Systems Lab, Group 06**

**Title:** Inventory & Point of Sale (POS) System with Self-Service Kiosk Ordering

A PHP web application for a retail store. Cashiers can sell directly at the
counter, and customers can build a cart at a public kiosk and send it to the
counter for payment and fulfillment. Managers handle inventory, suppliers,
audit logs and sales reports.

### Assignment constraints (non-negotiable)

1. Use **at least two databases**, each with several tables.
2. Stack is limited to **HTML + CSS + PHP + JavaScript** (no framework).

### Course scope (the "lab notes" rule)

This version of the project deliberately uses **only** the SQL and PHP taught in
the CSE311L lab manuals and PHP notes (Labs 01–05 + Lab 10):

- SQL: `CREATE TABLE`, `PRIMARY KEY`, `FOREIGN KEY`, `UNIQUE`, `NOT NULL`,
  `DEFAULT`, `AUTO_INCREMENT`, `SELECT ... WHERE`, `JOIN`, `GROUP BY`,
  subqueries, `INSERT`, `UPDATE`, `DELETE`.
- PHP: `mysqli_connect()`, `mysqli_query()`, `mysqli_fetch_array()`,
  `mysqli_real_escape_string()`, `password_hash()` / `password_verify()`,
  sessions, `include` / `require`, `header('Location: ...')`.

**Do not add:** views, triggers, stored procedures/functions, events, PDO,
prepared statements, transactions, CSRF tokens, brute-force lockout, idle
timeouts, generated columns, `ENUM` or `CHECK` constraints. If a feature needs
one of these, write it as ordinary PHP with plain SQL instead.

### Team

| Member | Owns |
| --- | --- |
| Fahim Ahmed | Database schema, two-database mysqli connection layer, authentication and role-based access (login, session/auth helpers) |
| Ariful Anam Afridi | Kiosk UI (HTML/CSS/JS), cart interactions, cart AJAX endpoints, counter queue, cashier checkout / confirmation flow |
| Jubaer Alam | Inventory module, audit logging, sales reports, shared layout/styling, testing and documentation |

---

## 2. Repository map

| Path | Contents |
| --- | --- |
| `TODO.md` | Progress tracker for the lab-notes rewrite |
| `proposal.md` | Revised project proposal (scope, features, kiosk flow, architecture, responsibilities) |
| `.gitignore` | Files that must stay local (`.temp/`, real credentials, logs, OS/IDE files, scratch output) |
| `config/config.example.php` | **Commit this.** Copy to `config/config.php` and fill in real DB credentials; the real file is ignored |
| `sql/pos_analytics_logs_db.sql` | Log/report schema (3 tables) — import first |
| `sql/pos_store_db.sql` | Operational schema (9 tables) |
| `sql/seed_data.sql` | Demo data — import last |
| `sql/README.md` | Import instructions and smoke test |
| `erd/ERD.md` | Figure index, legend, relationship notes and regeneration steps |
| `erd/erd-chen-classical.dot` | **Classical Chen ERD source** — all relationships solid, uniform styling |
| `erd/erd-chen-classical.svg`, `.png` | **ERD figure** — double lines = total participation |
| `erd/erd-chen-classical-clean.svg`, `erd/add_double_lines.py` | Intermediate SVG and script that adds the double strokes |
| `SCHEMA.md` | **Relational schema** in textbook notation — relations, keys, FKs only |
| `erd/generate_schema_diagram.py` | Generates `erd/schema-diagram.dot` from the table definitions |
| `erd/schema-diagram.dot`, `.svg`, `.png` | Relational schema diagram (tables with PK/UQ/FK, grouped by database) |

### Git: what to commit

**Commit:** `README.md`, `AGENTS.md`, `TODO.md`, `proposal.md`, `SCHEMA.md`,
`.gitignore`, `config/config.example.php`, `setup.cmd`, `start.cmd`,
everything under `sql/` and `erd/`, and the application source files.

**Never commit:** `.temp/` (and `temp/` / `tmp/`), `xampp/` or `downloads/`
(created by `setup.cmd`), `config/config.php` or any file containing real DB
credentials, `.env`, `*.log`, local database dumps, OS/IDE files, or scratch
render output. These are covered by `.gitignore`.

If you create a new credentials file with a different name, add it to
`.gitignore` in the same commit.

---

## 3. Environment & setup

- XAMPP is installed via **scoop** at
  `C:\Users\Fahim\scoop\apps\xampp\current\mysql\bin`.
- Both databases live on the **same MariaDB server instance** and use **InnoDB**.
- Import order is strict:

```powershell
$mysql = "C:\Users\Fahim\scoop\apps\xampp\current\mysql\bin\mysql.exe"
# 1) pos_analytics_logs_db.sql  2) pos_store_db.sql  3) seed_data.sql
```

- Demo accounts: `admin` (Imrul Kader), `cashier1` (Rakib Hossain),
  `manager1` (Bashar Islam) - all password `admin123`.
- The whole SQL set has been imported and smoke-tested against MariaDB 10.4.32.

---

## 4. Architecture

### `pos_store_db` (live operations)

`users`, `categories`, `suppliers`, `products`, `kiosk_sessions`,
`kiosk_orders`, `kiosk_order_items`, `transactions`, `transaction_items`

Plain tables with primary keys, foreign keys and unique keys only. There are no
views, triggers, stored procedures, generated columns or `ENUM`/`CHECK`
constraints. `role`, `status`, `payment_method` and `change_type` are plain
`VARCHAR` columns validated in PHP.

### `pos_analytics_logs_db` (history / reports)

`stock_audit_logs`, `user_login_logs`, `daily_sales_archival`

These tables are **deliberately decoupled**: no cross-database foreign keys.
They keep a `product_id` value plus `reference_type` / `reference_id`.
`daily_sales_archival.sales_date` is `UNIQUE` so each day has at most one row.

### Where the logic lives

| Logic | File |
| --- | --- |
| Product list, filters, pagination | `inventory/products.php`, `pos.php` |
| Kiosk catalog (`products JOIN categories`, active and in stock) | `kiosk.php` |
| Cart add / update / remove / submit | `includes/kiosk.php`, `kiosk_api.php` |
| Counter queue (`GROUP BY` over `kiosk_orders` + `kiosk_order_items`) | `counter/queue.php` |
| Sale confirmation (sale + items + stock update + audit rows) | `counter/process.php` |
| POS checkout (sale + items + stock update + audit rows) | `pos.php` |
| Opening stock and restock (stock update + audit row) | `inventory/product_form.php`, `inventory/restock.php` |
| Low-stock list (`products JOIN suppliers`) | `inventory/low_stock.php`, `index.php` |
| Daily sales, top sellers, archive (`UPDATE` or `INSERT`) | `reports/sales.php` |
| Log viewers | `logs/stock_audit.php`, `logs/login_logs.php` |
| Login, failed login, logout rows | `includes/auth.php`, `logout.php` |

---

## 5. Hard invariants — do not break these

1. **Kiosk carts never change stock.** Creating or submitting a
   `kiosk_order_items` row must not touch `products.stock_qty`.
2. **Stock changes only in these four places:** `counter/process.php`, `pos.php`,
   `inventory/restock.php` and the opening-stock step in
   `inventory/product_form.php`. Each one reads the old `stock_qty`, writes the
   new value with `UPDATE products SET stock_qty = ...`, and inserts one
   `stock_audit_logs` row with before/after values.
3. **All kiosk confirmations go through `counter/process.php`.** Check the order
   is still `submitted` and that stock is enough before inserting anything.
   Never deduct stock in `includes/kiosk.php`.
4. **Prices come from the database.** The browser sends only `product_id` and
   `quantity`. Never trust a client-supplied price.
5. **The kiosk selects only safe columns** (`id, sku, name, description, price`,
   category name). Never select or show `cost_price`, supplier details or
   employee data on `kiosk.php` / `kiosk_api.php`.
6. **Kiosks are anonymous.** Identify them with `kiosk_sessions.session_token`
   (cookie), not a `users` account.
7. **Roles:** cashiers → POS counter + kiosk queue only; managers/admins →
   inventory, pricing, reports, logs; admin only → user accounts. Enforce in PHP
   on every page with `require_role([...])`, not just in the navigation menu.
8. **Escape every value from the browser** with `db_escape()` /
   `db_escape_logs()` (`mysqli_real_escape_string()`) before putting it in a SQL
   string; cast numbers with `(int)` / `(float)`. Use `e()` for every HTML output.
   `password_hash()` / `password_verify()` for passwords only.
9. **The `line_total` of a transaction line is not stored** — reports compute
   `quantity * unit_price` in the `SELECT`.
10. **Do not bring back** views, triggers, procedures, PDO, prepared statements,
    `beginTransaction()`, CSRF tokens, lockout or session timeouts.

---

## 6. Kiosk → counter flow (agreed behaviour)

1. Session created → `kiosk_sessions` row, token in a cookie.
2. Customer browses the catalog and adds items via AJAX → `kiosk_order_items`
   under a `building` order. Stock is never touched.
3. "Send to Counter" → status `submitted`, order number like `K-000007`; **stock
   still untouched**.
4. Counter queue (`counter/queue.php`, `?format=json`) auto-refreshes for
   cashiers.
5. Cashier reviews live stock, may adjust short items, picks a payment method.
6. Cashier confirms → `counter/process.php` inserts `transactions` and
   `transaction_items`, updates `products.stock_qty`, inserts one
   `stock_audit_logs` row per line and sets the kiosk order to `confirmed`.
7. Kiosk shows the order number and asks the customer to tell it to the
   cashier. It does not poll order status; **Start a new order** begins a fresh
   cart when needed.

---

## 7. Current status & next work

**Done:** revised proposal, both SQL schemas, seed data, import docs, ERD
(source + SVG + PNG), SQL valid by real import, lab-notes rewrite of every PHP
page, new simple tests, updated docs.

**Done — Fahim (auth + two-DB layer):**

- `includes/helpers.php` — config, `base_url()`, `e()`, flash, small validators
- `includes/db.php` — `db_store()` / `db_logs()` mysqli connections (same
  `mysqli_connect()` settings, session time zone matched to PHP),
  `db_query()`, `db_insert()`, `db_rows()`, `db_row()`, `db_value()`,
  `db_escape()`, `db_escape_logs()`
- `includes/auth.php` — session start, `current_user()`, `has_role()`,
  `is_manager()` / `is_cashier()`, `require_login()`, `require_role()`,
  `deny_access()`, `auth_attempt()` (login/failed_login rows written to
  `user_login_logs`), `auth_record_event()`, `auth_password_problem()`
- `login.php`, `logout.php`, `index.php` role-aware dashboard
- `admin/users.php` — admin-only account management (create, deactivate,
  delete unlinked accounts)
- `admin/user_edit.php` — admin-only account editing (details, role, active
  status, optional password reset; protects self and the last active admin)
- `setup.cmd` — one-time Windows setup: downloads and extracts project-local
  XAMPP into `xampp/`, links the project into `htdocs`, creates
  `config/config.php`, imports the demo databases (`xampp/` and `downloads/`
  are gitignored)
- `start.cmd` — starts the project-local MySQL and Apache services and opens
  the app in Chrome
- `tests/auth_db_tests.php`, `tests/http_security_tests.php`,
  `docs/TESTING_AUTH.md`

**Done — Ariful (kiosk, counter, POS):**

- `includes/kiosk.php` — anonymous kiosk session (cookie token), cart helpers
  reading only DB prices, total sync, submit order
- `kiosk.php`, `kiosk_api.php` (add/update/remove/clear/submit/new_cart JSON
  actions), `assets/js/kiosk.js`, `assets/css/kiosk.css`
- `counter/queue.php` (+ `?format=json` auto-refresh), `assets/js/queue.js`,
  `assets/css/counter.css`
- `counter/process.php` — live stock review, quantity adjustment, cancel, and
  confirmation (sale + lines + stock + audit rows) with receipt view
- `pos.php`, `assets/js/pos.js`, `assets/css/pos.css` — direct counter sales;
  same sale steps as the counter confirmation
- `tests/pos_flow_tests.php`, `docs/TESTING_POS.md`

**Done — Jubaer (inventory, reports, logs):**

- `includes/layout/header.php`, `includes/layout/footer.php`,
  `assets/css/style.css`, `assets/js/app.js` — shared responsive layout
- `assets/css/fonts.css`, `assets/fonts/` (bundled Inter + JetBrains Mono),
  `assets/js/theme.js` — Catppuccin Latte/Mocha light and dark theme toggle
- `inventory/products.php`, `inventory/product_form.php`,
  `inventory/suppliers.php`, `inventory/supplier_form.php`,
  `inventory/low_stock.php`, `inventory/restock.php`
- `reports/sales.php` — daily sales, profit, top sellers, end-of-day archive
- `logs/stock_audit.php`, `logs/login_logs.php` — audit and login log viewers
- `docs/USER_GUIDE.md`, `docs/TESTING.md`

Agreed build order (owner in brackets):

1. ~~Shared two-database connection helper + session/auth helpers~~ — [Fahim] **done**
2. ~~Login page and role enforcement~~ — [Fahim] **done**
3. ~~`kiosk.php` — catalog query, JS cart, send-to-counter~~ — [Ariful] **done**
4. ~~`counter/queue.php` + `counter/process.php` — confirmation flow~~ — [Ariful] **done**
5. ~~Direct POS terminal (`pos.php`) for cashiers~~ — [Ariful] **done**
6. ~~Inventory / suppliers / restocking~~ — [Jubaer] **done**
7. ~~Audit log viewer + sales reports + archive action~~ — [Jubaer] **done**
8. Report rewrite, screenshots and final testing for submission — [Jubaer]

**Before changing scope**, update `proposal.md` and this file in the same commit.

---

## 8. Team workflow

- Work in small commits with messages like `feat(kiosk): add cart AJAX endpoint`.
- Do not edit another member's owned files without telling them.
- Any schema change requires: edit the `.sql` file → update `SCHEMA.md` and
  `erd/erd-chen-classical.dot` / `erd/generate_schema_diagram.py` as needed →
  re-render both figures → re-run the smoke test in `sql/README.md`.
- Re-render the figures with:

```powershell
cd erd
# Chen ERD: DOT -> clean SVG -> double lines -> PNG
dot -Tsvg -o erd-chen-classical-clean.svg erd-chen-classical.dot
python add_double_lines.py erd-chen-classical-clean.svg erd-chen-classical.svg
python -c "from svglib.svglib import svg2rlg; from reportlab.pdfgen import canvas; import pypdfium2 as p; d=svg2rlg('erd-chen-classical.svg'); c=canvas.Canvas('_tmp.pdf',pagesize=(d.width,d.height)); d.drawOn(c,0,0); c.save(); p.PdfDocument('_tmp.pdf')[0].render(scale=7830/d.width).to_pil().save('erd-chen-classical.png')"
Remove-Item _tmp.pdf

# Relational schema diagram
python generate_schema_diagram.py
dot -Tsvg -o schema-diagram.svg schema-diagram.dot
dot -Tpng -Gdpi=180 -o schema-diagram.png schema-diagram.dot
```

- For the report use `erd-chen-classical.svg` as the ERD figure (strict Chen
  notation; **double lines = total participation**, explain the no-FK analytics
  links in the caption). Use `schema-diagram.svg` / `SCHEMA.md` for the
  relational schema. Raster PNGs get unreadable when scaled down.
- Keep passwords, DB credentials and demo tokens out of committed source — put
  them in a config file that is listed in `.gitignore`.
