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

### Team

| Member | Owns |
| --- | --- |
| Fahim Ahmed | Database schema, triggers, views, procedures, two-DB connection layer, authentication and role-based access (login, session/auth helpers) |
| Ariful Anam Afridi | Kiosk UI (HTML/CSS/JS), cart interactions, cart AJAX endpoints, counter queue, cashier checkout / confirmation flow |
| Jubaer Alam | Inventory module, audit logging, sales reports, shared layout/styling, testing and documentation |

---

## 2. Repository map

| Path | Contents |
| --- | --- |
| `proposal.md` | Revised project proposal (scope, features, kiosk flow, architecture, responsibilities) |
| `.gitignore` | Files that must stay local (`.temp/`, real credentials, logs, OS/IDE files, scratch output) |
| `config/config.example.php` | **Commit this.** Copy to `config/config.php` and fill in real DB credentials; the real file is ignored |
| `sql/pos_analytics_logs_db.sql` | Analytics/logging schema (3 tables) — import first |
| `sql/pos_store_db.sql` | Operational schema (9 tables, 5 views, 4 triggers, 2 procedures) |
| `sql/analytics_routines.sql` | `sp_archive_daily_sales` — import third |
| `sql/seed_data.sql` | Demo data — import last |
| `sql/README.md` | Import instructions and smoke test |
| `erd/ERD.md` | Figure index, legend, relationship notes and regeneration steps |
| `erd/erd-chen-classical.dot` | **Classical Chen ERD source** — all relationships solid, uniform styling |
| `erd/erd-chen-classical.svg`, `.png` | **ERD figure** — double lines = total participation |
| `erd/erd-chen-classical-clean.svg`, `erd/add_double_lines.py` | Intermediate SVG and script that adds the double strokes |
| `SCHEMA.md` | **Relational schema** in textbook notation — relations, keys, FKs, views, triggers, procedures |
| `erd/generate_schema_diagram.py` | Generates `erd/schema-diagram.dot` from the table definitions |
| `erd/schema-diagram.dot`, `.svg`, `.png` | Relational schema diagram (tables with PK/UQ/FK, grouped by database) |

### Git: what to commit

**Commit:** `README.md`, `AGENTS.md`, `proposal.md`, `SCHEMA.md`, `.gitignore`,
`config/config.example.php`, `setup.cmd`, `start.cmd`, everything under `sql/`
and `erd/`, and the application source files.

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
- Both databases must be on the **same MariaDB/MySQL server instance** and use
  **InnoDB**. This is what makes a single transaction cover both schemas.
- Import order is strict:

```powershell
$mysql = "C:\Users\Fahim\scoop\apps\xampp\current\mysql\bin\mysql.exe"
# 1) pos_analytics_logs_db.sql  2) pos_store_db.sql
# 3) analytics_routines.sql     4) seed_data.sql
```

- Demo accounts: `admin` (Imrul Kader), `cashier1` (Rakib Hossain), `manager1` (Bashar Islam) - all password `admin123`.
- The whole SQL set has been imported and smoke-tested against MariaDB 10.4.32.

---

## 4. Architecture

### `pos_store_db` (live operations)

`users`, `categories`, `suppliers`, `products`, `kiosk_sessions`,
`kiosk_orders`, `kiosk_order_items`, `transactions`, `transaction_items`

**Views**

- `vw_low_stock` — reorder dashboard (product + supplier contact)
- `vw_kiosk_catalog` — restricted public catalog; **no cost price, no supplier data**
- `vw_kiosk_pending_orders` — counter queue of `submitted` kiosk orders
- `vw_daily_sales`, `vw_top_selling_products` — reports

**Triggers**

- `trg_transaction_items_bi` — rejects non-positive quantity / insufficient stock
- `trg_transaction_items_ai` — deducts stock, writes an audit row
- `trg_transaction_items_ad` — restocks when a sale line is deleted (void)
- `trg_products_au` — audits manual stock changes; uses `@pos_ctx_type` /
  `@pos_ctx_id` so sale deductions are not double-logged as manual edits

**Procedures**

- `sp_submit_kiosk_order(order_id)` — rejects empty carts, assigns order number,
  sets status `submitted`
- `sp_confirm_kiosk_order(order_id, cashier_id, payment_method)` — locks the
  order, creates the sale, fires the stock triggers, marks it `confirmed`, all
  in one transaction with `ROLLBACK` on any error

### `pos_analytics_logs_db` (history / reports)

`stock_audit_logs`, `user_login_logs`, `daily_sales_archival`

These tables are **deliberately decoupled**: no cross-database foreign keys.
They keep a `product_id` value plus `reference_type` / `reference_id` and are
append-only.

---

## 5. Hard invariants — do not break these

1. **Kiosk carts never change stock.** Creating or submitting a
   `kiosk_order_items` row must not touch `products.stock_qty`.
2. **Stock changes only through `transaction_items` inserts/deletes** (or an
   explicit manager restock). Do not deduct stock in PHP.
3. **All kiosk confirmations go through `sp_confirm_kiosk_order`.** Do not
   reimplement the conversion in PHP. Do **not** wrap the `CALL` in a PHP
   `beginTransaction()` — the procedure manages its own transaction.
4. **Prices come from the database.** The browser sends only `product_id` and
   `quantity`. Never trust a client-supplied price.
5. **The kiosk reads only `vw_kiosk_catalog`.** Never expose `cost_price`,
   supplier details, employee data, or admin pages to a kiosk session.
6. **Kiosks are anonymous.** Identify them with `kiosk_sessions.session_token`
   (cookie/localStorage), not a `users` account.
7. **Roles:** cashiers → POS counter + kiosk queue only; managers/admins →
   inventory, pricing, reports, logs. Enforce in PHP on every page, not just in
   the navigation menu.
8. **Keep both databases on one server with InnoDB** or the atomicity guarantee
   is lost.
9. **Use prepared statements** (PDO/MySQLi) for every query that contains user
   input. `password_hash()` / `password_verify()` for passwords only.
10. `transaction_items.line_total` is a **generated column** — never insert or
    update it directly.

---

## 6. Kiosk → counter flow (agreed behaviour)

1. Session created → `kiosk_sessions`, token in browser.
2. Customer browses `vw_kiosk_catalog` and adds items via AJAX →
   `kiosk_order_items` under a `building` order.
3. "Send to Counter" → `sp_submit_kiosk_order` → status `submitted`, order
   number like `K-000007`; **stock still untouched**.
4. Counter queue (`vw_kiosk_pending_orders`) auto-refreshes for cashiers.
5. Cashier reviews live stock, may adjust short items, picks payment method.
6. Cashier confirms → `sp_confirm_kiosk_order` → one transaction → sale +
   stock deduction + audit + status `confirmed`.
7. Kiosk shows the order number and asks the customer to tell it to the
   cashier. It does not poll order status; **Start a new order** begins a fresh
   cart when needed.

---

## 7. Current status & next work

**Done:** revised proposal, both SQL schemas, all views/triggers/procedures,
seed data, import docs, ERD (source + SVG + PNG), SQL validated by real import.

**Done — Fahim (auth + two-DB layer):**

- `includes/helpers.php` — config, `base_url()`, `e()`, flash, small validators
- `includes/db.php` — `db_store()` / `db_logs()` PDO handles (native prepared
  statements), `db_transaction()` (non-nesting, rollback + re-throw),
  `db_value()`, `db_diagnostics()`
- `includes/auth.php` — session start, `current_user()`, `has_role()`,
  `is_manager()` / `is_cashier()`, `require_login()`, `require_role()`,
  `deny_access()`, `csrf_token()` / `csrf_field()` / `verify_csrf()` /
  `require_csrf()`, `auth_attempt()` with brute-force lockout,
  `auth_record_event()` login auditing, idle + absolute session timeouts
- `login.php`, `logout.php`, `index.php` role-aware dashboard
- `admin/db_status.php` — admin-only two-schema health page
- `admin/users.php` — admin-only account management (create, edit, deactivate,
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

- `includes/kiosk.php` — anonymous kiosk session (HttpOnly cookie token),
  cart helpers reading only DB prices, total sync, `sp_submit_kiosk_order`
  wrapper (never wrapped in a PHP transaction)
- `kiosk.php`, `kiosk_api.php` (add/update/remove/clear/submit/new_cart JSON
  actions + CSRF), `assets/js/kiosk.js`, `assets/css/kiosk.css`
- `counter/queue.php` (+ `?format=json` auto-refresh), `assets/js/queue.js`,
  `assets/css/counter.css`
- `counter/process.php` — live stock review, quantity adjustment, cancel, and
  confirmation via `sp_confirm_kiosk_order` with receipt view
- `pos.php`, `assets/js/pos.js`, `assets/css/pos.css` — direct counter sales;
  stock changes only through the `transaction_items` triggers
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
3. ~~`kiosk.php` — catalog VIEW, JS cart, send-to-counter~~ — [Ariful] **done**
4. ~~`counter/queue.php` + `counter/process.php` — confirmation flow~~ — [Ariful] **done**
5. ~~Direct POS terminal (`pos.php`) for cashiers~~ — [Ariful] **done**
6. ~~Inventory / suppliers / restocking~~ — [Jubaer] **done**
7. ~~Audit log viewer + sales reports + archive action~~ — [Jubaer] **done**
8. End-to-end testing and screenshots for the final submission — [Jubaer]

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
- Keep passwords, DB credentials and demo tokens out of committed source —
  put them in a config file that is listed in `.gitignore`.
