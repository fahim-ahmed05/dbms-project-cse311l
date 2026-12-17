# DBMS PROJECT PROPOSAL

## Group Number

`06`

## Group Members

1. `Fahim Ahmed (2031482642)`
2. `Ariful Anam Afridi (2222859043)`
3. `Jubaer Alam (2321267642)`

## Project Idea

`Inventory & Point of Sale (POS) System` with `Self-Service Kiosk Ordering & Counter Fulfillment`

## Brief Description

`This is a database-driven web application designed for retail stores. It streamlines in-store checkout and maintains central stock control. A cashier can scan and sell items directly at the counter, while customers can also use a self-service kiosk to browse the catalog, build their own cart, and send the order to the counter for payment. When a sale is confirmed, the database automatically deducts stock, records transaction details, and enforces transaction consistency through a single atomic operation.`

`Kiosk orders are held as pending orders and do not affect stock until a cashier reviews and confirms them at the counter. This prevents abandoned kiosk carts from changing inventory and allows the cashier to resolve short-stock situations before charging the customer.`

`Meanwhile, store managers use the inventory module to adjust stock levels upon restocking, monitor supplier details, and review dynamic reorder alerts for low-stock items.`

`The backend leverages two separate MySQL/MariaDB databases (pos_store_db and pos_analytics_logs_db) on the same database server to ensure transactional speed for counter sales while maintaining full audit logging and historical inventory analysis. Keeping both databases on one server with InnoDB tables lets a single transaction update operational data and audit records atomically.`

## Project Functionality

| # | Functionality Name | Who Will Use This | What Will It Do |
| --- | :---: | :---: | --- |
| 1 | Cashier Authentication & Session Management | Cashier, Admin / Manager | Authenticates store employees securely. Controls role-based access (limiting Cashiers to the POS counter and granting Managers access to inventory, pricing, and system logs). |
| 2 | Interactive POS Terminal & Dynamic Cart | Cashier | Allows quick search/scanning of products by SKU/barcode, builds dynamic shopping carts, calculates totals, and handles cash/card checkouts. |
| 3 | Automated Transaction & Stock Deduction | Cashier, System | Executes multi-item sales inside a database transaction. Uses MySQL `BEFORE INSERT` validation plus `AFTER INSERT` triggers to decrement product quantities in `pos_store_db` and write a stock audit record. |
| 4 | Inventory Management & Restocking | Admin / Manager | Allows managers to add new products, edit pricing/cost data, attach supplier info, and update stock quantities upon receiving new shipments. |
| 5 | Low-Stock Alert & Reorder Dashboard | Manager / Admin | Queries a pre-compiled database `VIEW` (`vw_low_stock`) to show all products below their threshold (`min_stock_alert`), displaying current counts alongside supplier contact numbers for reordering. |
| 6 | Audit Logging & Stock Movement Tracking | System | Records security events, stock adjustments, and completed transaction snapshots into the separate `pos_analytics_logs_db` for security auditing and historical tracking. |
| 7 | Sales Analytics & Revenue Reporting | Manager / Admin | Executes complex aggregate queries (`GROUP BY`, `SUM`, `JOIN`) and a `VIEW` to report daily sales totals, revenue trends, top 5 best-selling items, and net profit margins. An end-of-day routine archives the summary into `daily_sales_archival`. |
| 8 | **Self-Service Kiosk Ordering & Counter Fulfillment** | **Customer, Cashier** | **A public kiosk screen (`kiosk.php`) shows a restricted product catalog through a `VIEW`. Customers add items to a session-based cart and submit the order with a visible order number. The order is stored as `submitted` with no stock movement. A cashier sees it in a counter queue, verifies live stock, charges the customer, and a stored procedure converts it into a real sale — deducting stock and writing audit records atomically.** |

## Kiosk Order Flow (Client → Counter)

1. A kiosk session is created (`kiosk_sessions`) and identified by a random token stored in the browser cookie/localStorage — no customer login is required.
2. The kiosk reads products from `vw_kiosk_catalog` (active, in-stock items only; cost price and supplier data are hidden).
3. JavaScript sends only `product_id` and `quantity` to PHP via AJAX. PHP re-reads the price from the database, so a client cannot tamper with prices.
4. Items are stored in `kiosk_order_items` under a `kiosk_orders` row with status `building`.
5. The customer enters a short name or reference (e.g. `Rahim` or `blue shirt`) in the cart and presses **Send to Counter**. The reference is saved in `kiosk_orders.customer_name`; status becomes `submitted`, a human-readable order number (e.g. `K-1024`) is shown, and stock is still untouched.
6. `counter/queue.php` polls `vw_kiosk_pending_orders` and shows new submitted orders to cashiers, pairing the order number with the customer's name/reference so the right person can be called.
7. The cashier opens the order, sees current live stock for each item, adjusts if something is short, then chooses a payment method and confirms.
8. PHP calls `CALL sp_confirm_kiosk_order(order_id, cashier_id, payment_method)`. Inside one InnoDB transaction the procedure: locks the order row, creates the `transactions` and `transaction_items` rows, fires the stock trigger, marks the order `confirmed`, and commits. Any error triggers a `ROLLBACK`.
9. The kiosk can poll the order status and display `Confirmed — please collect your items.`

## Technical Specifications & Database Architecture

**Frontend:** `HTML, CSS, JavaScript (AJAX for dynamic carts and queue polling)`  
**Backend:** `PHP (PDO/MySQLi with prepared statements)`  
**Databases:** `MySQL / MariaDB (InnoDB), both on the same XAMPP server instance`

### 1. pos_store_db

`Real-time day-to-day store operations: everything happening live on the sales floor, at the kiosks, and behind the stockroom counter.`

| Table | Purpose |
| --- | --- |
| `users` | Employee and management accounts with roles (`cashier`, `manager`, `admin`). |
| `categories` | Product classification groups used to organize inventory and the kiosk catalog. |
| `suppliers` | Vendor and supplier company contact information. |
| `products` | Master item list: SKU/barcode, prices, stock quantity, reorder threshold, active flag. |
| `kiosk_sessions` | Anonymous kiosk sessions (kiosk code + token + lifetime). |
| `kiosk_orders` | Customer-built orders with a `customer_name` counter reference and lifecycle `building → submitted → confirmed / cancelled`. |
| `kiosk_order_items` | Line items of a kiosk order with a price snapshot for display. |
| `transactions` | High-level receipts at the counter (cashier, payment method, totals, kiosk origin). |
| `transaction_items` | Individual products and quantities tied to each completed transaction. |

**Views:** `vw_low_stock`, `vw_kiosk_catalog`, `vw_kiosk_pending_orders`, `vw_daily_sales`, `vw_top_selling_products`  
**Triggers:** `trg_transaction_items_bi` (stock check), `trg_transaction_items_ai` (deduct stock), `trg_transaction_items_ad` (restock on void), `trg_products_au` (audit manual stock changes)  
**Stored procedures:** `sp_submit_kiosk_order`, `sp_confirm_kiosk_order`

### 2. pos_analytics_logs_db

`Keeps operational data clean by storing historical audit trails, security events, and pre-calculated reports separately from live store sales.`

| Table | Purpose |
| --- | --- |
| `stock_audit_logs` | Append-only history of every physical inventory change (sales, voids, restocks, adjustments, wastage). |
| `user_login_logs` | Security tracking of who logged in/out (and failed attempts) and when. |
| `daily_sales_archival` | End-of-day summary reports that speed up business analytics. |

**Stored procedure:** `sp_archive_daily_sales` (populates `daily_sales_archival` from `pos_store_db`)

## Database Design Notes

- All tables use **InnoDB** so one transaction can safely span both databases on the same server.
- Foreign keys are kept **inside** `pos_store_db`. The two databases are deliberately decoupled: the audit tables store a `product_id` value without a cross-database foreign key, so the operational database can remain independent.
- Stock is deducted **only** when a real `transaction_items` row is inserted — never when a kiosk cart is created or submitted.
- The confirmation stored procedure locks the order with `SELECT ... FOR UPDATE` so the same kiosk order cannot be checked out twice.
- The kiosk never receives supplier, cost-price, or employee data; it only queries the restricted `vw_kiosk_catalog` view.

## Implementation Plan & Responsibilities

| Member | Responsibility |
| --- | --- |
| Fahim Ahmed | Database schema, triggers, views, stored procedures, two-database connection layer, authentication and role-based access (login, session/auth helpers) |
| Ariful Anam Afridi | Kiosk UI (HTML/CSS/JS), cart interactions, cart AJAX endpoints, counter queue, cashier checkout / order confirmation flow |
| Jubaer Alam | Inventory module, audit logging, sales reports, shared layout/styling, testing and documentation |

## Deliverables

- Revised proposal (this document)
- `sql/pos_analytics_logs_db.sql` — analytics/logging schema
- `sql/pos_store_db.sql` — operational schema, views, triggers, procedures
- `sql/analytics_routines.sql` — end-of-day archival procedure
- `sql/seed_data.sql` — sample data for demonstration
- `SCHEMA.md` — relational schema in textbook notation (relations, keys, foreign keys, views, triggers, procedures)
- `erd/ERD.md` — figure index, legend, relationship notes and regeneration steps
- `erd/erd-chen-classical.dot` / `.svg` / `.png` — **classical Chen ER diagram** (primary report figure: rectangles, diamonds, ovals, 1/N cardinality, double lines for total participation)
- `erd/schema-diagram.svg` / `.png` — relational schema diagram grouped by database
