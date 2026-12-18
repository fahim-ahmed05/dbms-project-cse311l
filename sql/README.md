# Database setup (XAMPP / MariaDB)

Two databases on the **same MySQL/MariaDB server instance**, using InnoDB.

- `pos_store_db` - operational tables (users, catalogue, kiosk orders, sales)
- `pos_analytics_logs_db` - stock audit log, login log and saved daily reports

## Import order

1. `pos_analytics_logs_db.sql` - log/report tables
2. `pos_store_db.sql` - operational tables
3. `seed_data.sql` - optional demo data (all demo logins use password `admin123`)

## Option A - phpMyAdmin (easiest)

1. Start Apache and MySQL in the XAMPP control panel.
2. Open <http://localhost/phpmyadmin>.
3. Use **Import** three times, in the order above. No need to create the databases first - the scripts do it.

## Option B - command line

From the repository root:

```powershell
$mysql = "C:\Users\Fahim\scoop\apps\xampp\current\mysql\bin\mysql.exe"
& $mysql -u root <password-flag-if-any> < sql\pos_analytics_logs_db.sql
& $mysql -u root <password-flag-if-any> < sql\pos_store_db.sql
& $mysql -u root <password-flag-if-any> < sql\seed_data.sql
```

If XAMPP's MariaDB has a root password, add `-p` (or `-pYourPassword`).
To confirm: `SHOW DATABASES;` and check that both databases and 12 tables exist.

## Quick smoke test

```sql
-- 1. Low-stock products (Potato Chips 90g from the seed data).
SELECT p.sku, p.name, p.stock_qty, p.min_stock_alert
  FROM pos_store_db.products p
 WHERE p.is_active = 1 AND p.stock_qty <= p.min_stock_alert;

-- 2. Counter queue: orders waiting for payment.
SELECT ko.order_no, ko.status, ko.total_amount
  FROM pos_store_db.kiosk_orders ko
 WHERE ko.status = 'submitted';

-- 3. Audit rows in the logs database.
SELECT product_name_snapshot, change_type, quantity_change, stock_before, stock_after
  FROM pos_analytics_logs_db.stock_audit_logs
 ORDER BY id;

-- 4. Saved daily summaries.
SELECT sales_date, total_transactions, total_items_sold, net_sales, total_profit
  FROM pos_analytics_logs_db.daily_sales_archival;
```

To test the kiosk confirmation: log in as `cashier1` / `admin123`, open
**Kiosk queue**, click **Process** on order `K-000002`, choose a payment method
and confirm. Stock drops by 3 juices + 1 notebook, two audit rows appear and
the order becomes `confirmed`.

## PHP connection note

`includes/db.php` opens two `mysqli_connect()` connections - one per database
(`db_store()` and `db_logs()`). Queries are built as SQL strings, with values
escaped by `mysqli_real_escape_string()` through the `db_escape()` helper.
Log-database tables are also reachable with a fully-qualified name such as
`pos_analytics_logs_db.stock_audit_logs`.
