# Lab-notes rewrite — progress tracker

Goal: rebuild the project using only ideas from the CSE311L lab manuals and PHP
notes (Labs 01–05 + Lab 10). Two databases stay (assignment rule). Remove
views, triggers, stored procedures, PDO/prepared statements, CSRF, lockout and
other features the course never covered.

Backup of the old version: branch `lab-notes-version` (commit 45ed69a).

## 1. Database
- [x] Rewrite `sql/pos_store_db.sql`: 9 tables, PK/FK/UNIQUE only, no views,
      no triggers, no procedures, no generated column, no ENUM/CHECK
- [x] Rewrite `sql/pos_analytics_logs_db.sql`: 3 tables, plain columns
- [x] Delete `sql/analytics_routines.sql` (archiving moves to PHP)
- [x] Adjust `sql/seed_data.sql` (plain status/role text, line_total values)
- [x] Update `sql/README.md` import order (3 files now)

## 2. PHP database layer
- [x] Rewrite `includes/db.php` with `mysqli_connect`, `mysqli_query`,
      `mysqli_fetch_array`, `mysqli_real_escape_string`
- [x] Simple helpers: `db_query`, `db_rows`, `db_row`, `db_value`, `db_escape`
- [x] Remove PDO, prepared statements and `db_transaction()`

## 3. Authentication
- [x] Rewrite `includes/auth.php`: session login, role check, login log only
- [x] Remove CSRF tokens, lockout, idle timeout, user-agent hash
- [x] Strip `csrf_field()` / `require_csrf()` calls from every page
- [x] Remove `admin/db_status.php` and its navigation link

## 4. Business logic (move SQL out of the database into PHP)
- [x] Kiosk: catalog query, cart add/update/remove, submit order
- [x] Counter: queue query, process page, confirmation (sale + stock + audit)
- [x] POS: product list, checkout (sale + stock + audit)
- [x] Inventory: products, suppliers, low stock, restock
- [x] Reports: daily sales, top sellers, archive (delete + insert)
- [x] Logs: stock audit and login log queries
- [x] Dashboard and admin user pages

## 5. Testing
- [x] Replace `tests/auth_db_tests.php` with a simple DB smoke test
- [x] Replace `tests/http_security_tests.php` (no CSRF checks any more)
- [x] Replace `tests/pos_flow_tests.php` with a simple flow test
- [x] Re-import databases and click through the whole app

## 6. Screenshots
- [x] Recapture UI screenshots after the rewrite
- [x] Recapture SQL screenshots (plain SELECTs, no views/triggers)
- [x] Copy them into `report/assets/screenshots/`

## 7. Report
- [x] Rewrite report as a plain student document (Times New Roman, simple
      headings, no cards/colour boxes/fancy cover)
- [x] Explain triggers/procedures are gone; show PHP + SQL code instead
- [x] Update schema/ERD sections, testing section and appendices
- [x] Render PDF and check pagination

## 8. Docs
- [x] Update `AGENTS.md` rules (no triggers, no procedures)
- [x] Update `SCHEMA.md`, `proposal.md`, `README.md`, `docs/*`
- [ ] Final `git status` check

## Progress log
- 2026-12-18: created branch and this file; old version backed up.
- 2026-12-18: rewrote both SQL schemas, seed data; deleted analytics routines; re-imported OK.
- 2026-12-18: rewrote db.php (mysqli), auth.php, bootstrap, login/logout; stripped CSRF everywhere; deleted admin/db_status.php.
- 2026-12-18: ported kiosk, counter queue/process, POS, inventory, reports, logs, admin, dashboard to plain SQL + PHP; fixed double-quoting when using db_escape().
- 2026-12-18: smoke-tested login, kiosk add/submit, counter confirm, POS checkout, archive, report pages; added session time_zone sync so PHP dates match SQL NOW().
- 2026-12-18: rewrote the three test scripts for the lab-notes version (41/41, 8/8, 55/55 passing); updated AGENTS.md, README, SCHEMA, proposal and all docs pages.
- 2026-12-18: re-imported the three SQL files, recaptured 27 app screenshots and 11 SQL screenshots from a fresh seed; fixed the sql-02 alias (LINES is a reserved word) and re-shot it.
- 2026-12-18: regenerated the architecture, schema dot/svg/png figures; rewrote report HTML + plain stylesheet; rendered the 64-page PDF, checked all 41 images load and fixed the TOC page numbers.
