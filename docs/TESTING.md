# Test Plan & Verification — Jubaer Alam's Modules

**Scope:** shared layout, inventory products/suppliers, restock, low-stock
alerts, sales reports + archival, stock audit log, login activity log.

Run every test against a freshly imported database (see `sql/README.md`) using
XAMPP (Apache + MariaDB). Demo accounts use password `admin123`.

---

## 1. Test data baseline (after seed import)

| Fact | Expected value |
| --- | --- |
| Users | Imrul Kader (`admin`), Rakib Hossain (`cashier1`), Bashar Islam (`manager1`) |
| Products | 15 active products across 5 categories and 3 suppliers |
| Low-stock view | `Potato Chips 90g` (id 3, stock 7, min 10) is low; others healthy |
| Seed sale | 1 completed transaction: 2 units mineral water + 1 chips sold (stock after seed: water 118, chips 7) |
| Seed audit rows | 2 `sale` rows in `stock_audit_logs` |
| Seed login logs | 1 `login` row for `cashier1` |
| Today's archive | 1 row in `daily_sales_archival` from `CALL sp_archive_daily_sales(CURDATE())` |

---

## 2. Authentication, roles & shared layout

| ID | Steps | Expected result |
| --- | --- | --- |
| AUTH-01 | Open `index.php` while signed out | Redirect to `login.php` with "Please sign in to continue." flash |
| AUTH-02 | Log in as `manager1` / `admin123` (Bashar Islam) | Redirect to dashboard; flash "Welcome back, Bashar Islam."; sidebar shows Inventory + Analytics sections |
| AUTH-03 | Log in as `cashier1` / `admin123` (Rakib Hossain) | Dashboard shows only kiosk waiting count + completed sales today; sidebar shows POS terminal and Kiosk queue only |
| AUTH-04 | As cashier, open `inventory/products.php`, `reports/sales.php`, `logs/stock_audit.php`, `logs/login_logs.php` directly | Styled **403 Access denied** page on every URL |
| AUTH-05 | Submit login with wrong password | Generic "Invalid username or password."; new `failed_login` row in `user_login_logs` with IP and browser |
| AUTH-06 | Submit login with unknown username | Same generic message; `failed_login` row with `user_id = NULL` |
| AUTH-07 | Click **Sign out** | `logout` row written; session cleared; redirect to login with "You have been signed out."; back button cannot reopen dashboard |
| AUTH-08 | Submit a POST form after editing/removing `csrf_token` (e.g. via dev tools) | Request rejected with "Security token expired" and no data change |
| AUTH-09 | Resize browser to < 960 px and tap hamburger | Sidebar slides in with backdrop; Escape/backdrop closes it |
| AUTH-10 | Enter `<script>alert(1)</script>` as a product/supplier search term or name | Rendered literally as text; no script executes (escape via `e()`) |

SQL check after AUTH-05:

```sql
SELECT username, event_type, ip_address, user_agent
FROM pos_analytics_logs_db.user_login_logs
ORDER BY id DESC LIMIT 3;
```

---

## 3. Inventory — products & suppliers

| ID | Steps | Expected result |
| --- | --- | --- |
| INV-01 | Products page loads with seed data | 15 products listed; search, category, supplier, status, stock filters all return correct subsets; Reset link appears only with filters |
| INV-02 | Add product with valid data and opening stock `15` | Flash success; product appears in list; `stock_qty = 15`; a new `restock` audit row for the new product exists with before 0 → after 15 (written by trigger) |
| INV-03 | Add product with duplicate SKU or barcode | Form redisplays with error "That SKU or barcode is already used…"; no row inserted; transaction rolled back |
| INV-04 | Add product with selling price below cost price | Validation error on price field; no insert |
| INV-05 | Add product with empty name / invalid category / negative price | Field-level errors; values preserved in form |
| INV-06 | Edit product price/cost/description/active and save | Changes persisted; `stock_qty` unchanged; no new stock audit row (only stock changes are audited) |
| INV-07 | Deactivate a product via list button + confirm | Badge changes to Inactive; product disappears from `vw_kiosk_catalog`; search filter "Inactive" finds it |
| INV-08 | Reactivate the product | Badge Active; visible in `vw_kiosk_catalog` again if stock > 0 |
| INV-09 | Add supplier with valid company + phone | Supplier listed with 0 products, 0 low stock |
| INV-10 | Add supplier with invalid email or missing phone | Validation error; no insert |
| INV-11 | Edit supplier contact details | Updated in list |
| INV-12 | Delete a supplier with linked products | Error flash "Cannot delete this supplier: N product(s) still reference it"; supplier still exists |
| INV-13 | Delete a supplier with no linked products (confirm prompt) | Supplier removed |
| INV-14 | Filter products by `stock = out` or `low` | Only matching products shown; pagination count reflects filtered total |
| INV-15 | Create 16+ products and page through list | 15 per page; page 2 shows remainder; filter parameters preserved in pagination links |

SQL checks:

```sql
-- Opening stock is audit-logged once (no duplicate):
SELECT change_type, quantity_change, stock_before, stock_after, reference_type
FROM pos_analytics_logs_db.stock_audit_logs
WHERE product_id = <new_product_id>;
```

---

## 4. Restock, adjustments & low-stock alerts

| ID | Steps | Expected result |
| --- | --- | --- |
| STK-01 | `inventory/low_stock.php` after seed | Shows Potato Chips 90g with stock 7, min 10, suggested order 13 (2×10−7), supplier Metro Distributors with phone/email |
| STK-02 | Click "Restock 13 units" on the low-stock card | Opens Restock & adjust with product preselected, mode Stock in, quantity 13 |
| STK-03 | Apply restock of 13 for Potato Chips | Flash "Restocked … +13 units. Stock is now 20."; low-stock view no longer lists it; audit row `change_type='restock'`, `quantity_change=+13`, before 7 → after 20, `reference_type='manual'` |
| STK-04 | Stock out 3 units of a product with stock ≥ 3 | Flash success; stock reduced by 3; audit row `change_type='manual_adjustment'`, `quantity_change=-3` |
| STK-05 | Stock out more units than available | Error flash "Cannot remove N units…"; stock unchanged; no audit row |
| STK-06 | Submit quantity `0`, `-5`, `abc` or decimal `2.5` | Rejected with "Quantity must be a whole number greater than zero"; no change |
| STK-07 | Inspect `stock_audit_logs` after STK-03 and STK-04 | Exactly one row per movement — PHP does not insert a second audit row |
| STK-08 | Low-stock page when every active product is above threshold | Shows "No low-stock alerts" empty state |
| STK-09 | Check low-stock page source/query | Uses `vw_low_stock`; no `cost_price` shown anywhere |

```sql
SELECT id, product_id, change_type, quantity_change, stock_before, stock_after, reference_type
FROM pos_analytics_logs_db.stock_audit_logs
ORDER BY id DESC LIMIT 5;

-- No duplicate audit writes per restock (count must be 1):
SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs
WHERE product_id = <id> AND change_type = 'restock' AND created_at >= <timestamp>;
```

---

## 5. Sales reports & archival

Default seed state has one completed sale today: subtotal 90, discount 0, net 90.

| ID | Steps | Expected result |
| --- | --- | --- |
| REP-01 | Open `reports/sales.php` with default range (this month) | Net sales ৳90.00; gross ৳90.00; 1 transaction; 2 items sold; profit = (20−12)×2 + (50−30)×1 = ৳36.00; margin 40.0% |
| REP-02 | Daily table row for today | Transactions 1, items 2, gross 90, discount 0, net 90, profit 36, margin 40.0%; footer matches KPI cards |
| REP-03 | Revenue chart | One bar for today with value 90 |
| REP-04 | Top 5 table | Mineral Water 500ml (2 units, ৳40.00) and Potato Chips 90g (1 unit, ৳50.00) from `vw_top_selling_products` |
| REP-05 | Change range to a past date with no sales | KPIs zero; empty states in chart and table; top sellers still all-time |
| REP-06 | Enter `from > to` in URL/query | Dates swap automatically to a valid range |
| REP-07 | Archive today via form | Flash "Daily sales summary for YYYY-MM-DD archived (or refreshed)…"; `daily_sales_archival` row reflects current totals and updated `archived_at` |
| REP-08 | Archive the same date again after another sale | Row count for that date stays 1; totals/gross/net/profit increase; upsert worked |
| REP-09 | Attempt archive with future date | Error "Cannot archive a future date."; no change |
| REP-10 | Confirm cashier cannot open report | 403 page |
| REP-11 | Check PHP source: `CALL pos_analytics_logs_db.sp_archive_daily_sales(?)` is not inside `beginTransaction()` | Direct prepared call with `closeCursor()` after execute; procedure name is database-qualified because the PDO connection defaults to `pos_store_db` |

SQL verification:

```sql
CALL pos_analytics_logs_db.sp_archive_daily_sales(CURDATE());
SELECT * FROM pos_analytics_logs_db.daily_sales_archival ORDER BY sales_date DESC;
SELECT * FROM pos_store_db.vw_daily_sales ORDER BY sales_date DESC;
SELECT * FROM pos_store_db.vw_top_selling_products;
```

---

## 6. Audit & login log viewers

| ID | Steps | Expected result |
| --- | --- | --- |
| LOG-01 | Open `logs/stock_audit.php` | Seed `sale` rows visible newest first; each shows product snapshot, `sale` badge, negative change, before → after, reference `sale #<txn>` |
| LOG-02 | Filter change type = `restock` | Only restock rows listed; summary cards update ("Matching events", units added) |
| LOG-03 | Filter source = `sale`, date range = today | Only today's sale rows; invalid date params ignored safely |
| LOG-04 | Search product name fragment (e.g. `Water`) | Matching snapshot rows shown |
| LOG-05 | Create > 20 audit rows and page | 20 per page; pagination keeps filters; page numbers and Prev/Next correct |
| LOG-06 | Open `logs/login_logs.php` | Seed `login` row for cashier1 plus events generated during AUTH tests |
| LOG-07 | Filter event type = `failed_login` | Only failed attempts; summary counts match |
| LOG-08 | Search username/IP and date range | Correct subset returned; summary counts reflect filter |
| LOG-09 | Check no PHP code updates/deletes rows in audit tables | Only `INSERT` (login/logout) and `SELECT` exist for `user_login_logs`; `stock_audit_logs` is read-only in PHP |

```sql
SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs WHERE change_type = 'sale';
SELECT event_type, COUNT(*) FROM pos_analytics_logs_db.user_login_logs GROUP BY event_type;
```

---

## 7. Responsive & visual checks

| ID | Check | Expected |
| --- | --- | --- |
| UI-01 | Desktop ≥ 1280 px | Fixed 264 px dark sidebar; sticky top bar; max-width content; tables scroll horizontally if wide |
| UI-02 | Tablet 768–960 px | Sidebar becomes off-canvas; hamburger toggles overlay; grids collapse to 2 columns |
| UI-03 | Mobile ≤ 700 px | Single-column stat cards and forms; user meta hidden; action buttons wrap; login card stacks |
| UI-04 | Login page | Split hero/form card, centered on dark gradient background, readable on mobile |
| UI-05 | Keyboard focus on buttons/inputs | Visible teal focus ring; forms usable with Tab/Enter |
| UI-06 | Flash messages & confirm prompts | Alerts can be dismissed; destructive actions ask for confirmation before submit |

---

## 8. Known limitations / notes for the report

1. **Profit uses current `cost_price`** (schema has no historical cost snapshot),
   so past-period profit changes if a product's cost price is edited later.
2. **Audit `notes` are never populated** by the trigger; the viewer supports the
   column for future use but the restock form intentionally does not write to the
   audit table directly (avoids duplicate / non-triggered audit rows).
3. **Categories** are read-only in the product form; the seed data provides
   Beverages, Snacks and Stationery. A category manager can be added later using
   the same pattern as suppliers.
4. **Role/session baseline** (`includes/db.php`, `includes/auth.php`) was added
   by Jubaer so these modules run standalone; Fahim's final connection/auth
   layer should keep the documented helper names stable.

---

## 9. Pre-submission smoke checklist

- [ ] Import all four SQL files on a clean database.
- [ ] Sign in as `manager1`; all sidebar links open without PHP notices/warnings.
- [ ] Add a product with opening stock → verify one `restock` audit row.
- [ ] Restock low-stock product → alert disappears, audit row added.
- [ ] Record an out-adjustment → `manual_adjustment` audit row, stock correct.
- [ ] Open report → KPIs match SQL; archive today twice → single archival row.
- [ ] Filter both audit logs by type and date → results and stats accurate.
- [ ] Sign in as `cashier1`; verify inventory/report/log URLs return 403.
- [ ] Sign out → logout event recorded.
- [ ] Resize to mobile width; navigation and tables remain usable.
