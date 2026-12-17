# Relational Schema — CSE311.6L Group 6

**Notation:** `<u>attribute</u>` = primary key, `UQ` = unique, `FK → R(a)` = foreign
key referencing relation `R` attribute `a`, `GEN` = generated column. All relations
are in **InnoDB**, `utf8mb4`.

Visual version: [`erd/schema-diagram.svg`](erd/schema-diagram.svg) (vector) or
[`erd/schema-diagram.png`](erd/schema-diagram.png).

---

## Database 1 — `pos_store_db` (operational)

```
USERS(<u>id</u>, full_name, username UQ, password_hash, role, email, phone,
      is_active, created_at, last_login_at)
      role ∈ {cashier, manager, admin}

CATEGORIES(<u>id</u>, name UQ, description, created_at)

SUPPLIERS(<u>id</u>, company_name, contact_person, phone, email, address, created_at)

PRODUCTS(<u>id</u>, sku UQ, barcode UQ, name, description,
         category_id FK → CATEGORIES.id,
         supplier_id FK → SUPPLIERS.id,
         price, cost_price, stock_qty, min_stock_alert, is_active,
         created_at, updated_at)
         CHECK (price >= 0), CHECK (cost_price >= 0),
         CHECK (stock_qty >= 0), CHECK (min_stock_alert >= 0)

KIOSK_SESSIONS(<u>id</u>, kiosk_code, session_token UQ,
               created_at, expires_at, status)
               status ∈ {active, closed}

KIOSK_ORDERS(<u>id</u>, session_id FK → KIOSK_SESSIONS.id, order_no UQ,
             customer_name, status, created_at, submitted_at, confirmed_at,
             confirmed_by FK → USERS.id, total_amount)
             status ∈ {building, submitted, confirmed, cancelled}

KIOSK_ORDER_ITEMS(<u>id</u>, order_id FK → KIOSK_ORDERS.id,
                  product_id FK → PRODUCTS.id, quantity, unit_price)
                  CHECK (quantity > 0)

TRANSACTIONS(<u>id</u>, trans_no UQ, cashier_id FK → USERS.id,
             kiosk_order_id FK → KIOSK_ORDERS.id (nullable),
             subtotal, discount_amount, total_amount, payment_method,
             trans_date, status)
             payment_method ∈ {cash, card, mobile}
             status ∈ {completed, voided}

TRANSACTION_ITEMS(<u>id</u>, transaction_id FK → TRANSACTIONS.id,
                  product_id FK → PRODUCTS.id, quantity, unit_price,
                  line_total GEN = quantity × unit_price)
                  CHECK (quantity > 0)
```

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
copy of the id/name plus `reference_type` / `reference_id`, and are append-only.

```
STOCK_AUDIT_LOGS(<u>id</u>, product_id, product_name_snapshot, change_type,
                 quantity_change, stock_before, stock_after,
                 reference_type, reference_id, notes, created_at)
                 change_type ∈ {sale, void, restock, manual_adjustment, wastage}

USER_LOGIN_LOGS(<u>id</u>, user_id, username, event_type, ip_address,
                user_agent, event_at)
                event_type ∈ {login, failed_login, logout}

DAILY_SALES_ARCHIVAL(<u>id</u>, sales_date UQ, total_transactions,
                     total_items_sold, gross_sales, total_discount,
                     net_sales, total_profit, archived_at)
```

---

## Views

| View | Definition summary |
| --- | --- |
| `vw_low_stock` | `PRODUCTS ⋈ SUPPLIERS` where `is_active = 1 AND stock_qty <= min_stock_alert` |
| `vw_kiosk_catalog` | `PRODUCTS ⋈ CATEGORIES` where `is_active = 1 AND stock_qty > 0`; projects only `id, sku, name, description, price, category_name` |
| `vw_kiosk_pending_orders` | `KIOSK_ORDERS ⋈ KIOSK_SESSIONS ⋈ KIOSK_ORDER_ITEMS` where `status = 'submitted'`, grouped by order; includes `customer_name` for the counter |
| `vw_daily_sales` | `TRANSACTIONS` grouped by `DATE(trans_date)` where `status = 'completed'` |
| `vw_top_selling_products` | `TRANSACTION_ITEMS ⋈ PRODUCTS ⋈ TRANSACTIONS` grouped by product, top 5 by units sold |

---

## Triggers

| Trigger | Event | Action |
| --- | --- | --- |
| `trg_transaction_items_bi` | BEFORE INSERT ON `TRANSACTION_ITEMS` | Reject non-positive quantity or insufficient `PRODUCTS.stock_qty` |
| `trg_transaction_items_ai` | AFTER INSERT ON `TRANSACTION_ITEMS` | `stock_qty -= quantity`; set `@pos_ctx_type='sale'` so the audit trigger labels it correctly |
| `trg_transaction_items_ad` | AFTER DELETE ON `TRANSACTION_ITEMS` | `stock_qty += quantity` (void); context `void` |
| `trg_products_au` | AFTER UPDATE ON `PRODUCTS` | If `stock_qty` changed, insert a row into `pos_analytics_logs_db.STOCK_AUDIT_LOGS` with before/after values and change type |

---

## Stored procedures

| Procedure | Parameters | Purpose |
| --- | --- | --- |
| `sp_submit_kiosk_order` | `order_id` | Reject empty cart, assign `order_no`, set status `submitted` |
| `sp_confirm_kiosk_order` | `order_id, cashier_id, payment_method` | Lock order with `SELECT … FOR UPDATE`, create `TRANSACTIONS` + `TRANSACTION_ITEMS`, mark order `confirmed`; single transaction, `ROLLBACK` on error |
| `sp_archive_daily_sales` | `date` | Aggregate completed sales into `DAILY_SALES_ARCHIVAL` (upsert) |

---

## Design notes

1. **Kiosk orders are not sales.** `KIOSK_ORDER_ITEMS` never changes stock. Only
   `TRANSACTION_ITEMS` inserts/deletes move stock, through triggers.
2. **Atomicity across databases** is guaranteed because both databases are on
   the same server and all tables are InnoDB. The trigger writes into the second
   database inside the same transaction as the sale.
3. **The audit tables keep no foreign keys** so history is never broken by
   operational changes; they use `reference_type` + `reference_id` as a logical
   link instead.
4. **Prices are authoritative in the database.** The kiosk sends only
   `product_id` and `quantity`; `unit_price` is read from `PRODUCTS`/view.
