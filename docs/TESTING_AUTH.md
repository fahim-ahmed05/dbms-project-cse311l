# Test Plan & Verification — Fahim Ahmed's Modules

**Scope:** the two-database connection layer (`includes/db.php`), the login
layer (`includes/auth.php`, `includes/bootstrap.php`), `login.php`,
`logout.php`, the admin user pages and role enforcement on every page.

Run against a freshly imported database (see `sql/README.md`) using XAMPP
(Apache + MariaDB). Demo accounts use password `admin123`.

---

## 0. Automated tests

Two scripts in `tests/` cover this module without a browser. Both exit `0` when
every check passes.

```powershell
# 1) Connection layer + login helpers (needs MySQL running, no web server)
php tests\auth_db_tests.php

# 2) HTTP and role checks against a temporary PHP dev server
php tests\http_security_tests.php
```

`auth_db_tests.php` checks:

| ID | Check | Expected |
| --- | --- | --- |
| DB-01 | `db_store()` / `db_logs()` | Two separate `mysqli` connections |
| DB-02 | `SELECT DATABASE()` on both | `pos_store_db` and `pos_analytics_logs_db` |
| DB-03 | `@@server_id` on both | Identical → one server instance |
| DB-04 | The 9 store tables | All exist |
| DB-05 | The 3 log tables | All exist |
| DB-06 | Views / triggers / procedures | None (the project does not use them) |
| DB-07 | `db_escape()` with `' OR 1=1 -- ` | Matches nothing, table unchanged |
| AUTH-01 | `password_hash()` / `password_verify()` | Demo password accepted, wrong one rejected |
| AUTH-02 | `auth_password_problem()` | Rejects short / letters-only passwords |
| AUTH-03 | `auth_attempt()` wrong password | Generic message, one `failed_login` row |
| AUTH-04 | `auth_attempt()` correct password | Signs in, session holds no hash |
| AUTH-05 | Deactivated account | Refused |
| AUTH-06 | `has_role()` / `is_manager()` / `is_cashier()` | Manager passes the manager guard, cashier fails it |
| AUTH-07 | `role_label()` | Prints a readable role name |

`http_security_tests.php` checks:

| ID | Check | Expected |
| --- | --- | --- |
| HTTP-01 | Signed-out `index.php` | 302 → `login.php`, no dashboard content |
| HTTP-02 | Signed-out inventory / reports / logs | 302 → `login.php` |
| HTTP-03 | Wrong password | Form shown again with a generic error, no session |
| HTTP-04 | Manager sign-in | 302 → dashboard, inventory links visible |
| HTTP-05 | Cashier on 6 manager/admin URLs | **403** on every one |
| HTTP-06 | `admin/users.php` | 403 for a manager, 200 for an admin |
| HTTP-07 | Sign out | Redirect to login, dashboard unreachable |
| HTTP-08 | Rendered pages | No `Fatal error`, `Warning:` or `db_pass` |

---

## 1. Manual browser checks

| ID | Steps | Expected result |
| --- | --- | --- |
| AUTH-01 | Open `index.php` while signed out | Redirect to `login.php` with the "Please sign in to continue." message |
| AUTH-02 | Log in as `manager1` / `admin123` (Bashar Islam) | Dashboard; "Welcome back, Bashar Islam."; inventory and reports in the sidebar |
| AUTH-03 | Log in as `cashier1` / `admin123` (Rakib Hossain) | Kiosk queue and today's sales only; sidebar shows POS terminal and Kiosk queue |
| AUTH-04 | As cashier, open `inventory/products.php`, `reports/sales.php`, `logs/stock_audit.php`, `logs/login_logs.php`, `admin/users.php` | The 403 page on every URL |
| AUTH-05 | Submit a wrong password | "Invalid username or password." |
| AUTH-06 | Submit an unknown username | Same message; a `failed_login` row with `user_id = NULL` |
| AUTH-07 | Click **Sign out** | Logout event written, session cleared, dashboard not reachable |
| AUTH-08 | Sign in as `admin`, open `admin/users.php`, create a cashier | The new account appears in the table and can sign in |
| AUTH-09 | Edit that account and deactivate it | Sign-in is refused with the "deactivated" message |
| AUTH-10 | Try to delete the signed-in admin account | Refused ("last active administrator") |
| AUTH-11 | Stop MariaDB, then reload any page | Friendly "Could not connect to the database" message, no stack trace |

SQL checks:

```sql
-- Login / logout / failure trail (newest first)
SELECT username, event_type, ip_address, user_agent, event_at
FROM pos_analytics_logs_db.user_login_logs
ORDER BY id DESC LIMIT 10;

-- Accounts and their last sign-in
SELECT id, full_name, username, role, is_active, last_login_at
FROM pos_store_db.users ORDER BY id;
```

---

## 2. Known limitations (worth mentioning in the report)

1. **No CSRF token.** The course notes do not cover it, so the forms post
   directly. Every value is still escaped with `mysqli_real_escape_string()`
   before it goes into a query.
2. **No brute-force lockout.** Each failed attempt is written to
   `user_login_logs`, so a manager can see repeated failures on the login log
   page, but the account is not blocked automatically.
3. **No PHP transaction around the sale.** The sale is saved in four steps
   (insert sale, insert lines, update stock, write audit). This is what the lab
   notes show; a failure in the middle of those steps is not undone
   automatically.
4. **Passwords are never stored in the session**; only the id, name, username
   and role are kept in `$_SESSION['user']`.

---

## 3. Pre-submission checklist

- [ ] Import the three SQL files on a clean database.
- [ ] `php tests\auth_db_tests.php` → `Failed: 0`.
- [ ] `php tests\http_security_tests.php` → `Failed: 0`.
- [ ] Sign in as `admin`; `admin/users.php` lists the three demo accounts.
- [ ] Sign in as `cashier1`; inventory / report / log / admin URLs return 403.
- [ ] Sign out → logout event recorded, dashboard unreachable.
