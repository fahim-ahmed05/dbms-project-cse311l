# Test Plan & Verification — Fahim Ahmed's Modules

**Scope:** two-database connection layer (`includes/db.php`), session/auth/CSRF
layer (`includes/auth.php`, `includes/bootstrap.php`), login/logout pages, the
admin database-status page and role enforcement on every page.

Run against a freshly imported database (see `sql/README.md`) using XAMPP
(Apache + MariaDB). Demo accounts use password `admin123`.

---

## 0. Automated suite (fastest path)

Two scripts in `tests/` cover this module without a browser. Both exit `0` when
every assertion passes and clean up the audit rows they create.

```powershell
# 1) Connection layer + auth helpers (needs MySQL running, no web server)
php tests\auth_db_tests.php

# 2) HTTP/security/role checks against a temporary PHP dev server
php tests\http_security_tests.php
```

`auth_db_tests.php` proves:

| ID | Check | Expected |
| --- | --- | --- |
| DB-01 | `db_config()` | Returns host, port, user, charset, both schema names |
| DB-02 | `db_store()` / `db_logs()` | Two distinct cached PDO handles |
| DB-03 | `@@server_id` on both handles | Identical → one server instance |
| DB-04 | `DATABASE()` on both handles | `pos_store_db` and `pos_analytics_logs_db` |
| DB-05 | Engines in both schemas | Every base table is `InnoDB` |
| DB-06 | `ATTR_EMULATE_PREPARES` | Off (native prepared statements) |
| DB-07 | Injection probe `' OR 1=1 -- ` as a bound value | Matches nothing, table unchanged |
| DB-08 | `db_diagnostics()` | No missing tables/views/triggers/routines; `same_server = true` |
| DB-09 | `db_transaction()` commit | Row visible inside and after the transaction |
| DB-10 | `db_transaction()` failure | Rolls back, re-throws the original exception, leaves no open transaction |
| DB-11 | Nested `db_transaction()` | Throws `LogicException`, connection stays clean |
| DB-12 | `db_is_duplicate_key()` | Recognises a duplicate SKU (SQLSTATE 23000) |
| AUTH-20 | `auth_settings()` | Sane defaults, absolute timeout > idle timeout |
| AUTH-21 | `auth_password_problem()` | Rejects short / letters-only / digits-only |
| AUTH-22 | `has_role()` / `is_manager()` / `is_cashier()` | Manager passes `['manager','admin']`, cashier fails it |
| AUTH-23 | `auth_login()` | Session stores only id, full_name, username, role |
| AUTH-24 | `auth_session_problem()` | Flags idle, expired and user-agent-changed sessions |
| AUTH-25 | CSRF | 64-hex token, stable per session, rejects wrong/non-string tokens |
| AUTH-26 | `auth_attempt()` bad password | Generic message, no session, one `failed_login` row |
| AUTH-27 | `auth_attempt()` unknown user | Same message, `user_id` NULL in the log |
| AUTH-28 | `auth_attempt()` demo account | Signs in, one `login` row, `last_login_at` stamped |
| AUTH-29 | Deactivated account | Refused with the "deactivated" message |
| AUTH-30 | Repeated failures | Locks the username+IP pair; even the right password is refused |
| AUTH-31 | Old failures outside the window | Do not lock the account |
| AUTH-32 | `require_role()` | Returns the signed-in user for an allowed role |
| AUTH-33 | `require_login()` when signed out | Stops the page (redirect + exit) |

`http_security_tests.php` proves (see also §2 below for the browser version):

| ID | Check | Expected |
| --- | --- | --- |
| AUTH-01 | Signed-out `index.php` | 302 → `login.php`, no dashboard content in the body |
| AUTH-01b | Signed-out protected pages | 302 for `admin/db_status.php`, inventory and reports URLs |
| AUTH-05 | Wrong password | Form re-rendered with a generic error, no session |
| AUTH-08 | POST without / with a forged CSRF token | Rejected, no session created |
| AUTH-02 | Manager sign-in | 302 → dashboard, session id rotates, manager nav visible |
| AUTH-04 | Cashier on 6 manager/admin URLs | Styled **403** on every one; no inventory links on the dashboard |
| DB-20 | `admin/db_status.php` | 403 for a manager, 200 for an admin, both schemas listed, no password rendered |
| AUTH-07 | Logout POST | Redirect to login, dashboard unreachable, confirmation flash |
| AUTH-07b | GET `logout.php` | Redirects but the session survives |
| AUTH-34 | Rendered pages | No `Fatal error`, `Warning:`, stack trace or credential text |

---

## 1. Manual browser checks

| ID | Steps | Expected result |
| --- | --- | --- |
| AUTH-01 | Open `index.php` while signed out | Redirect to `login.php` with the "Please sign in to continue." flash |
| AUTH-02 | Log in as `manager1` / `admin123` (Bashar Islam) | Dashboard; "Welcome back, Bashar Islam."; Inventory + Analytics in the sidebar |
| AUTH-03 | Log in as `cashier1` / `admin123` (Rakib Hossain) | Kiosk waiting count and completed sales only; sidebar shows POS terminal + Kiosk queue |
| AUTH-04 | As cashier, open `inventory/products.php`, `reports/sales.php`, `logs/stock_audit.php`, `logs/login_logs.php`, `admin/db_status.php` | Styled 403 page on every URL |
| AUTH-05 | Submit a wrong password | "Invalid username or password."; after 3 failures a warning that 2 / 1 attempts are left |
| AUTH-06 | Submit an unknown username | Same generic message; `failed_login` row with `user_id = NULL` |
| AUTH-07 | Click **Sign out** | Logout event written; session cleared; back button cannot reopen the dashboard |
| AUTH-08 | Remove `csrf_token` in dev tools and submit any POST form | "Security token expired" and no data change |
| AUTH-11 | Fail the password 5 times, then use the *correct* password | Temporarily locked: "Too many failed sign-in attempts…" |
| AUTH-12 | Sign in, wait past `session_idle_timeout` (default 1800 s, lower it in `config.php` to test), reload | Signed out with "after a period of inactivity" |
| AUTH-13 | Sign in, copy the cookie, replay it with a different User-Agent | Session rejected ("could not be verified") |
| AUTH-14 | Sign in, inspect the session cookie in dev tools | `HttpOnly`, `SameSite=Lax`, new id compared with the pre-login cookie |
| DBT-01 | Sign in as `admin` and open `admin/db_status.php` | Server version, "Same server instance: Yes", both schemas with green **Complete** badges |
| DBT-02 | Stop MariaDB, then reload any page | Friendly "Cannot connect to …" message, never a stack trace or credentials |

SQL checks:

```sql
-- Login / logout / failure trail (newest first)
SELECT username, event_type, ip_address, user_agent, event_at
FROM pos_analytics_logs_db.user_login_logs
ORDER BY id DESC LIMIT 10;

-- seed data plus the audit rows produced above
SELECT COUNT(*) FROM pos_store_db.users;
SELECT username, last_login_at FROM pos_store_db.users ORDER BY id;
```

---

## 2. Known limitations / notes for the report

1. **Brute-force state lives in the audit database.** `auth_lockout_state()`
   counts `failed_login` rows for the same username *and* IP inside the
   lockout window, so one attacker cannot lock a real cashier out from another
   machine. If the audit schema is unreachable, sign-in fails open for
   usability and the connection error is shown on the attempt itself.
2. **Passwords are never stored in the session**, and `password_needs_rehash()`
   upgrades an old hash on the next successful sign-in.
3. **`db_transaction()` is deliberately non-nesting.** Kiosk confirmation and
   the daily archive call stored procedures that own their own
   `START TRANSACTION`/`COMMIT`; wrapping them in a PHP transaction would break
   the cross-database atomicity guarantee.
4. **The idle timeout is checked once per request** in `bootstrap.php`, so a
   long-running import script that never makes an HTTP request is not affected.

---

## 3. Pre-submission smoke checklist

- [ ] Import all four SQL files on a clean database.
- [ ] `php tests\auth_db_tests.php` → `Failed: 0`.
- [ ] `php tests\http_security_tests.php` → `Failed: 0`.
- [ ] Sign in as `admin`; `admin/db_status.php` shows **Complete** for both schemas.
- [ ] Sign in as `cashier1`; inventory / report / log / admin URLs return 403.
- [ ] Sign out → logout event recorded, dashboard unreachable.
- [ ] Five failed sign-ins lock the account for the configured window.
