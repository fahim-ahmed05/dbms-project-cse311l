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
| Low stock | `Potato Chips 90g` (id 3, stock 7, min 10) is low; others are healthy |
| Seed sale | 1 completed transaction: 2 units mineral water + 1 chips (stock after seed: water 118, chips 7) |
| Seed audit rows | 2 `sale` rows in `stock_audit_logs` |
| Seed login logs | 1 `login` row for `cashier1` |
| Today's archive | 1 row in `daily_sales_archival` |

---

## 2. Authentication, roles & shared layout

| ID | Steps | Expected result |
| --- | --- | --- |
| AUTH-01 | Open `index.php` while signed out | Redirect to `login.php` with the "Please sign in to continue." message |
| AUTH-02 | Log in as `manager1` / `admin123` (Bashar Islam) | Redirect to dashboard; "Welcome back, Bashar Islam."; sidebar shows Inventory + Analytics |
| AUTH-03 | Log in as `cashier1` / `admin123` (Rakib Hossain) | Dashboard shows only the kiosk waiting count + today's sales; sidebar shows POS terminal and Kiosk queue |
| AUTH-04 | As cashier, open `inventory/products.php`, `reports/sales.php`, `logs/stock_audit.php`, `logs/login_logs.php` directly | The 403 page on every URL |
| AUTH-05 | Submit the login form with a wrong password | "Invalid username or password."; a new `failed_login` row in `user_login_logs` with IP and browser |
| AUTH-06 | Submit an unknown username | Same message; `failed_login` row with `user_id = NULL` |
| AUTH-07 | Click **Sign out** | `logout` row written; session cleared; back to login with "You have been signed out."; the dashboard cannot be reopened with the back button |
| AUTH-08 | Resize the browser below 960 px and tap the hamburger | Sidebar slides in with a backdrop; Escape or the backdrop closes it |
| AUTH-09 | Enter `<script>alert(1)</script>` as a product/supplier search term or name | Shown as plain text; no script runs (output goes through `e()`) |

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
| INV-01 | Products page loads with seed data | 15 products listed; search, category, supplier, status and stock filters all return the right subsets; the Reset link appears only with filters |
| INV-02 | Add a product with valid data and opening stock `15` | Success message; product appears in the list; `stock_qty = 15`; one new `restock` audit row for the product with before 0 → after 15 |
| INV-03 | Add a product with a duplicate SKU or barcode | Form shown again with "That SKU or barcode is already used…"; no row inserted |
| INV-04 | Add a product with selling price below cost price | Validation error on the price field; no insert |
| INV-05 | Add a product with an empty name / invalid category / negative price | Field errors; the values stay in the form |
| INV-06 | Edit a product's price/cost/description/active flag and save | Changes saved; `stock_qty` unchanged; no new stock audit row |
| INV-07 | Deactivate a product from the list | Badge changes to Inactive; the product disappears from the kiosk catalog; the "Inactive" filter finds it |
| INV-08 | Reactivate the product | Badge Active; visible in the kiosk catalog again if stock > 0 |
| INV-09 | Add a supplier with a valid company + phone | Supplier listed with 0 products, 0 low stock |
| INV-10 | Add a supplier with an invalid email or a missing phone | Validation error; no insert |
| INV-11 | Edit the supplier contact details | Updated in the list |
| INV-12 | Delete a supplier that still has products | Error message "Cannot delete this supplier: N product(s) still reference it"; supplier still exists |
| INV-13 | Delete a supplier with no products | Supplier removed |
| INV-14 | Filter products by `stock = out` or `low` | Only matching products shown; the paging count matches the filtered total |
| INV-15 | Create 16+ products and page through the list | 15 per page; page 2 shows the rest; filter values are kept in the page links |

SQL check:

```sql
-- Opening stock is written to the audit log once:
SELECT change_type, quantity_change, stock_before, stock_after, reference_type
FROM pos_analytics_logs_db.stock_audit_logs
WHERE product_id = <new_product_id>;
```

---

## 4. Restock, adjustments & low-stock alerts

| ID | Steps | Expected result |
| --- | --- | --- |
| STK-01 | `inventory/low_stock.php` after the seed import | Shows Potato Chips 90g with stock 7, min 10, suggested order 13 (2×10−7), supplier Metro Distributors with phone/email |
| STK-02 | Click "Restock 13 units" on the low-stock card | Opens Restock & adjust with the product preselected, mode Stock in, quantity 13 |
| STK-03 | Apply a restock of 13 for Potato Chips | "Restocked … +13 units. Stock is now 20."; the low-stock page no longer lists it; audit row `change_type='restock'`, `quantity_change=+13`, before 7 → after 20 |
| STK-04 | Stock out 3 units of a product with stock ≥ 3 | Success message; stock reduced by 3; audit row `change_type='manual_adjustment'`, `quantity_change=-3` |
| STK-05 | Stock out more units than available | Error "Cannot remove N units…"; stock unchanged; no audit row |
| STK-06 | Submit quantity `0`, `-5`, `abc` or `2.5` | Rejected with "Quantity must be a whole number greater than zero"; no change |
| STK-07 | Inspect `stock_audit_logs` after STK-03 and STK-04 | Exactly one row per movement |
| STK-08 | Low-stock page when every active product is above its threshold | Shows the "No low-stock alerts" empty state |
| STK-09 | Check the low-stock page query | A `JOIN` between `products` and `suppliers`; no `cost_price` shown anywhere |

```sql
SELECT id, product_id, change_type, quantity_change, stock_before, stock_after, reference_type
FROM pos_analytics_logs_db.stock_audit_logs
ORDER BY id DESC LIMIT 5;
```

---

## 5. Sales reports & archival

The seed state has one completed sale today: subtotal 90, discount 0, net 90.

| ID | Steps | Expected result |
| --- | --- | --- |
| REP-01 | Open `reports/sales.php` with the default range (this month) | Net sales ৳90.00; gross ৳90.00; 1 transaction; 2 items sold; profit = (20−12)×2 + (50−30)×1 = ৳36.00; margin 40.0% |
| REP-02 | Daily table row for today | Transactions 1, items 2, gross 90, discount 0, net 90, profit 36, margin 40.0%; the footer matches the KPI cards |
| REP-03 | Revenue chart | One bar for today with the value 90 |
| REP-04 | Top 5 table | Mineral Water 500ml (2 units, ৳40.00) and Potato Chips 90g (1 unit, ৳50.00) |
| REP-05 | Change the range to a past date with no sales | KPIs zero; empty chart and table |
| REP-06 | Enter `from > to` in the URL | The dates swap automatically |
| REP-07 | Archive today via the form | Message "Daily sales summary for YYYY-MM-DD archived (or refreshed)…"; the `daily_sales_archival` row matches the current totals |
| REP-08 | Archive the same date again after another sale | Still one row for that date; totals increase (the page updates the existing row) |
| REP-09 | Try to archive a future date | Error "Cannot archive a future date."; no change |
| REP-10 | Confirm a cashier cannot open the report | 403 page |

SQL check:

```sql
SELECT * FROM pos_analytics_logs_db.daily_sales_archival ORDER BY sales_date DESC;
```

---

## 6. Audit & login log viewers

| ID | Steps | Expected result |
| --- | --- | --- |
| LOG-01 | Open `logs/stock_audit.php` | Seed `sale` rows newest first; each shows the product snapshot, a `sale` badge, the negative change, before → after and the reference `sale #<txn>` |
| LOG-02 | Filter change type = `restock` | Only restock rows; the summary cards update ("Matching events", units added) |
| LOG-03 | Filter source = `sale`, date range = today | Only today's sale rows; invalid date parameters are ignored safely |
| LOG-04 | Search a product name fragment (e.g. `Water`) | Matching rows shown |
| LOG-05 | Create more than 20 audit rows and page | 20 per page; the filters are kept in the page links |
| LOG-06 | Open `logs/login_logs.php` | The seed `login` row for cashier1 plus the events from the AUTH tests |
| LOG-07 | Filter event type = `failed_login` | Only failed attempts; the summary counts match |
| LOG-08 | Search username/IP and a date range | Correct subset; the summary counts match the filter |
| LOG-09 | Check that PHP never updates or deletes rows in the log tables | Only `INSERT` (login/logout/stock changes) and `SELECT` |

```sql
SELECT COUNT(*) FROM pos_analytics_logs_db.stock_audit_logs WHERE change_type = 'sale';
SELECT event_type, COUNT(*) FROM pos_analytics_logs_db.user_login_logs GROUP BY event_type;
```

---

## 7. Responsive & visual checks

| ID | Check | Expected |
| --- | --- | --- |
| UI-01 | Desktop ≥ 1280 px | Fixed 264 px sidebar; sticky top bar; max-width content; wide tables scroll horizontally |
| UI-02 | Tablet 768–960 px | Sidebar becomes off-canvas; the hamburger toggles the overlay; grids collapse to 2 columns |
| UI-03 | Mobile ≤ 700 px | Single-column stat cards and forms; action buttons wrap; the login card stacks |
| UI-04 | Login page | Split hero/form card, readable on mobile |
| UI-05 | Keyboard focus on buttons/inputs | Visible focus ring; forms usable with Tab/Enter |
| UI-06 | Flash messages & confirm prompts | Alerts can be dismissed; destructive actions ask for confirmation |

---

## 8. Known limitations / notes for the report

1. **Profit uses the current `cost_price`** (the schema has no cost history), so
   past-period profit changes if a product's cost price is edited later.
2. **No database triggers or procedures.** Every stock change is written by the
   page that performs it, one `UPDATE` plus one audit `INSERT` at a time.
3. **Categories** are read-only in the product form; the seed data provides
   Beverages, Snacks and Stationery. A category page can be added later using the
   same pattern as suppliers.
4. **The sale is not wrapped in a transaction.** If the browser loses the
   connection in the middle of a checkout, the sale may be saved without all of
   its stock updates. This is a deliberate simplification for the lab version.

---

## 9. Pre-submission checklist

- [ ] Import the three SQL files on a clean database.
- [ ] Sign in as `manager1`; every sidebar link opens without PHP warnings.
- [ ] Add a product with opening stock → verify one `restock` audit row.
- [ ] Restock the low-stock product → alert disappears, audit row added.
- [ ] Record an out-adjustment → `manual_adjustment` audit row, stock correct.
- [ ] Open the report → KPIs match SQL; archive today twice → a single archival row.
- [ ] Filter both audit logs by type and date → results and stats correct.
- [ ] Sign in as `cashier1`; inventory/report/log URLs return 403.
- [ ] Sign out → logout event recorded.
- [ ] Resize to mobile width; navigation and tables stay usable.
