# Database setup (XAMPP / MariaDB)

Both databases must live on the **same MySQL/MariaDB server instance** and use
**InnoDB**. That is what makes a single PHP transaction (and the stored
procedure `sp_confirm_kiosk_order`) update `pos_store_db` and the audit tables
in `pos_analytics_logs_db` atomically.

## Import order

1. `pos_analytics_logs_db.sql` — log/report tables (must exist first: a trigger references `stock_audit_logs`)
2. `pos_store_db.sql` — operational tables, views, triggers, procedures
3. `analytics_routines.sql` — end-of-day archival procedure (reads both databases)
4. `seed_data.sql` — optional demo data (all demo logins use password `admin123`)

## Option A — phpMyAdmin (easiest)

1. Start Apache and MySQL in the XAMPP control panel.
2. Open <http://localhost/phpmyadmin>.
3. Use **Import** four times, in the order above. No need to create the databases first — the scripts do it.

## Option B — command line

From the repository root:

```powershell
$mysql = "C:\Users\Fahim\scoop\apps\xampp\current\mysql\bin\mysql.exe"
& $mysql -u root <password-flag-if-any> < sql\pos_analytics_logs_db.sql
& $mysql -u root <password-flag-if-any> < sql\pos_store_db.sql
& $mysql -u root <password-flag-if-any> < sql\analytics_routines.sql
& $mysql -u root <password-flag-if-any> < sql\seed_data.sql
```

If XAMPP's MariaDB has a root password, add `-p` (or `-pYourPassword`).
To confirm: `SHOW DATABASES;` and check that both databases and 12 tables exist.

## Quick smoke test

```sql
-- 1. Low-stock view should list "Potato Chips 90g" from the seed data.
SELECT * FROM pos_store_db.vw_low_stock;

-- 2. Counter queue should contain order K-000002 (customer Nusrat).
SELECT * FROM pos_store_db.vw_kiosk_pending_orders;

-- 3. Confirm the kiosk order. Stock drops by 3 juices + 1 notebook,
--    two audit rows appear, and the order becomes 'confirmed'.
CALL pos_store_db.sp_confirm_kiosk_order(2, 2, 'cash');
SELECT stock_qty FROM pos_store_db.products WHERE id IN (2,5);
SELECT * FROM pos_analytics_logs_db.stock_audit_logs;
SELECT status FROM pos_store_db.kiosk_orders WHERE id = 2;

-- 4. Repeat the archive and read the report.
CALL pos_analytics_logs_db.sp_archive_daily_sales(CURDATE());
SELECT * FROM pos_analytics_logs_db.daily_sales_archival;
```

Expected audit log rows after step 3: `change_type = 'sale'`,
`reference_type = 'sale'`, `reference_id` = the new transaction id.

## PHP connection note

Create two PDO connections (same host/user/password, different dbname) or one
connection with fully-qualified table names. Use prepared statements for every
query. Do **not** wrap `CALL sp_confirm_kiosk_order(...)` in a PHP
`beginTransaction()` — the procedure starts and commits its own transaction.
