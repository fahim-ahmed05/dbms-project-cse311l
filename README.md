# dbms-project-cse311l

**CSE311.6L — Group 06.** Inventory & Point of Sale (POS) System with
Self-Service Kiosk Ordering.

## Stack

HTML · CSS · JavaScript · PHP · MySQL/MariaDB  
Two databases (`pos_store_db`, `pos_analytics_logs_db`) on the same XAMPP server.

## Start here

| File | What it is |
| --- | --- |
| [proposal.md](proposal.md) | Revised proposal — scope, 8 features, kiosk → counter flow, team roles |
| [AGENTS.md](AGENTS.md) | **Working agreement** — hard rules, architecture, what to commit |
| [SCHEMA.md](SCHEMA.md) | Relational schema in textbook notation |
| [erd/ERD.md](erd/ERD.md) | Diagrams: textbook Chen ERD (report figure), conceptual ERD, schema diagram |
| [sql/README.md](sql/README.md) | SQL import order and smoke test |
| [docs/USER_GUIDE.md](docs/USER_GUIDE.md) | Application guide: roles, inventory, audit logs, sales reports |
| [docs/TESTING.md](docs/TESTING.md) | Test plan and verification checklist for Jubaer's modules |
| [docs/TESTING_AUTH.md](docs/TESTING_AUTH.md) | Test plan + automated suite for the two-DB layer, auth and role guards |
| [docs/TESTING_POS.md](docs/TESTING_POS.md) | Test plan + automated suite for kiosk, counter queue and POS terminal |
| [tests/](tests/) | `auth_db_tests.php` (CLI), `http_security_tests.php` (live server), `pos_flow_tests.php` (live server) |

## Local setup

1. Import the SQL files in order (see [sql/README.md](sql/README.md)):
   `pos_analytics_logs_db.sql` → `pos_store_db.sql` → `analytics_routines.sql` → `seed_data.sql`.
2. Copy `config/config.example.php` to `config/config.php` and fill in your DB
   credentials. **`config.php` is gitignored — never commit it.**
3. Demo accounts: `admin`, `cashier1`, `manager1` — password `admin123`.
4. Open `http://localhost/dbms-project-cse311l/login.php` in the browser
   (adjust `base_url` in `config/config.php` if the folder name differs).

## Application modules

| Area | Entry point | Owner |
| --- | --- | --- |
| Login / logout / session, auth & role guard | `login.php`, `logout.php`, `includes/auth.php`, `includes/bootstrap.php` | Fahim |
| Two-database PDO layer + admin status page | `includes/db.php`, `admin/db_status.php` | Fahim |
| Admin account management (create / deactivate / delete) | `admin/users.php` | Fahim |
| Shared layout, styling, fonts & theme | `includes/layout/`, `assets/css/`, `assets/fonts/`, `assets/js/app.js`, `assets/js/theme.js` | Jubaer |
| Products, suppliers, restock, low-stock alerts | `inventory/*.php` | Jubaer |
| Sales reports & end-of-day archive | `reports/sales.php` | Jubaer |
| Stock audit log & login activity viewer | `logs/stock_audit.php`, `logs/login_logs.php` | Jubaer |
| Kiosk, counter queue, POS terminal | `kiosk.php`, `counter/*.php`, `pos.php` | Ariful |

Role access is enforced in PHP on every page: cashiers only reach the POS
counter and kiosk queue; managers/admins reach inventory, pricing, reports and
audit logs. Cashiers who request inventory, report or audit-log pages directly
receive a **403** page.

## What stays local

`.gitignore` excludes `.temp/`, real credential files, `.env`, logs, local DB
dumps, scratch render output, and OS/IDE files. Commit the `.example` config,
never the real one.
