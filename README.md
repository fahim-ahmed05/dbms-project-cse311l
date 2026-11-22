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

## Local setup

1. Import the SQL files in order (see [sql/README.md](sql/README.md)):
   `pos_analytics_logs_db.sql` → `pos_store_db.sql` → `analytics_routines.sql` → `seed_data.sql`.
2. Copy `config/config.example.php` to `config/config.php` and fill in your DB
   credentials. **`config.php` is gitignored — never commit it.**
3. Demo accounts: `admin`, `cashier1`, `manager1` — password `admin123`.

## What stays local

`.gitignore` excludes `.temp/`, real credential files, `.env`, logs, local DB
dumps, scratch render output, and OS/IDE files. Commit the `.example` config,
never the real one.
