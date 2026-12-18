# Relational Schema — CSE311.6L Group 6

**Notation:** `<u>attribute</u>` = primary key, `UQ` = unique, `FK → R(a)` = foreign
key referencing relation `R` attribute `a`. All relations are in **InnoDB**, `utf8mb4`.

Visual version: [`erd/schema-diagram.svg`](erd/schema-diagram.svg) (vector) or
[`erd/schema-diagram.png`](erd/schema-diagram.png).

---

## Database 1 — `pos_store_db` (operational)

```
USERS(<u>id</u>, full_name, username UQ, password_hash, role, email, phone,
      is_active, created_at, last_login_at)
      role is text: cashier, manager or admin

CATEGORIES(<u>id</u>, name UQ, description, created_at)

SUPPLIERS(<u>id</u>, company_name, contact_person, phone, email, address, created_at)

PRODUCTS(<u>id</u>, sku UQ, barcode UQ, name, description,
         category_id FK → CATEGORIES.id,
         supplier_id FK → SUPPLIERS.id,
         price, cost_price, stock_qty, min_stock_alert, is_active,
         created_at, updated_at)

KIOSK_SESSIONS(<u>id</u>, session_token UQ, created_at, expires_at, status)
               status: active or closed

KIOSK_ORDERS(<u>id</u>, session_id FK → KIOSK_SESSIONS.id, order_no UQ,
             status, created_at, submitted_at, confirmed_at,
             confirmed_by FK → USERS.id, total_amount)
             status: building, submitted, confirmed or cancelled

KIOSK_ORDER_ITEMS(<u>id</u>, order_id FK → KIOSK_ORDERS.id,
                  product_id FK → PRODUCTS.id, quantity, unit_price)

TRANSACTIONS(<u>id</u>, trans_no UQ, cashier_id FK → USERS.id,
             kiosk_order_id FK → KIOSK_ORDERS.id (nullable),
             subtotal, discount_amount, total_amount, payment_method,
             trans_date, status)
             payment_method: cash, card or mobile
             status: completed or voided

TRANSACTION_ITEMS(<u>id</u>, transaction_id FK → TRANSACTIONS.id,
                  product_id FK → PRODUCTS.id, quantity, unit_price)
```

`line_total` is not stored; reports calculate `quantity * unit_price` in the
`SELECT` statement.

### Foreign keys in `pos_store_db`

| Child attribute | References | Cardinality |
| --- | --- | --- |
| `PRODUCTS.category_id` | `CATEGORIES.id` | N : 1 |
| `PRODUCTS.supplier_id` | `SUPPLIERS.id` | N : 0..1 |
| `KIOSK_ORDERS.session_id` | `KIOSK_SESSIONS.id` | N : 1 |
| `KIOSK_ORDERS.confirmed_by` | `USERS.id` | N : 0..1 |
| `KIOSK_ORDER_ITEMS.order_id` | `KIOSK_ORDERS.id` | N : 1 |
| `KIOSK_ORDER_ITEMS.product_id` | `PRODUCTS.id` | N : 1 |
| `TRANSACTIONS.cashier_id` | `USERS.id` | N : 1 |
| `TRANSACTIONS.kiosk_order_id` | `KIOSK_ORDERS.id` | 0..1 : 0..1 |
| `TRANSACTION_ITEMS.transaction_id` | `TRANSACTIONS.id` | N : 1 |
| `TRANSACTION_ITEMS.product_id` | `PRODUCTS.id` | N : 1 |

---

## Database 2 — `pos_analytics_logs_db` (history / reports)

These relations are **decoupled**: no cross-database foreign keys. They store a
copy of the id/name plus `reference_type` / `reference_id`.

```
STOCK_AUDIT_LOGS(<u>id</u>, product_id, product_name_snapshot, change_type,
                 quantity_change, stock_before, stock_after,
                 reference_type, reference_id, notes, created_at)
                 change_type: sale, void, restock, manual_adjustment or wastage

USER_LOGIN_LOGS(<u>id</u>, user_id, username, event_type, ip_address,
                user_agent, event_at)
                event_type: login, failed_login or logout

DAILY_SALES_ARCHIVAL(<u>id</u>, sales_date UQ, total_transactions,
                     total_items_sold, gross_sales, total_discount,
                     net_sales, total_profit, archived_at)
```

---

## How the logic is implemented

All report/queue logic lives in PHP `SELECT` statements (see the `includes/` and
page files). Stock and audit rows are written by the page that performs the
sale or restock, one `INSERT`/`UPDATE` at a time.

## Design notes

1. **Kiosk orders are not sales.** Adding or submitting a `KIOSK_ORDER_ITEMS`
   row never changes `PRODUCTS.stock_qty`. Only the counter confirmation page
   (`counter/process.php`) and the POS page (`pos.php`) deduct stock, by
   updating `PRODUCTS.stock_qty` and inserting `TRANSACTION_ITEMS` rows in PHP.
2. **The audit tables keep no foreign keys** across databases, because MySQL
   foreign keys cannot cross databases cleanly in this project's setup. They
   use `reference_type` + `reference_id` as a logical link instead.
3. **Prices are authoritative in the database.** The kiosk sends only
   `product_id` and `quantity`; `unit_price` is read from `PRODUCTS` by the
   PHP code.
