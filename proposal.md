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

`This is a database-driven web application designed for retail stores. It streamlines in-store checkout and maintains central stock control. A cashier can scan and sell items directly at the counter, while customers can also use a self-service kiosk to browse the catalog, build their own cart, and send the order to the counter for payment. When a sale is confirmed, the PHP page inserts the sale lines, deducts stock from the products table and writes an audit row.`

`Kiosk orders are held as pending orders and do not affect stock until a cashier reviews and confirms them at the counter. This prevents abandoned kiosk carts from changing inventory and allows the cashier to resolve short-stock situations before charging the customer.`

`Meanwhile, store managers use the inventory module to adjust stock levels upon restocking, monitor supplier details, and review reorder alerts for low-stock items.`

`The backend uses two separate MySQL/MariaDB databases (pos_store_db and pos_analytics_logs_db) on the same database server: one for day-to-day store operations and one for audit logs and saved reports.`

## Project Functionality

| # | Functionality Name | Who Will Use This | What Will It Do |
| --- | :---: | :---: | --- |
| 1 | Cashier Authentication & Session Management | Cashier, Admin / Manager | Checks the employee username and password against the `users` table and keeps the signed-in user in the PHP session. Each page checks the role (cashiers get the POS counter and kiosk queue; managers and admins get inventory, reports and logs). |
| 2 | Interactive POS Terminal & Dynamic Cart | Cashier | Lets the cashier search products by SKU, barcode or name, build a cart in JavaScript, and check out with cash, card or mobile payment. |
| 3 | Sale Recording & Stock Deduction | Cashier | On checkout, PHP inserts the `transactions` row, inserts each `transaction_items` row, updates `products.stock_qty` and inserts a `stock_audit_logs` row for each line. |
| 4 | Inventory Management & Restocking | Admin / Manager | Lets managers add and edit products, categories and suppliers, and update stock quantities when new stock arrives. |
| 5 | Low-Stock Alert Dashboard | Manager / Admin | Uses a `SELECT ... JOIN` query over `products` and `suppliers` to list products whose `stock_qty` is at or below `min_stock_alert`, with supplier phone numbers for reordering. |
| 6 | Audit Logging & Stock Movement Tracking | System | Records stock changes in `stock_audit_logs` and login/logout events in `user_login_logs`, both in `pos_analytics_logs_db`. |
| 7 | Sales Analytics & Revenue Reporting | Manager / Admin | Uses aggregate SQL queries (`GROUP BY`, `SUM`, `JOIN`) to show daily sales totals, top-selling products and profit. An "Archive day" button saves the day's summary into `daily_sales_archival`. |
| 8 | **Self-Service Kiosk Ordering & Counter Fulfillment** | **Customer, Cashier** | **A public kiosk page shows the active, in-stock products. Customers add items to an anonymous session cart and send the order to the counter with an order number. The order is stored as `submitted` with no stock change. A cashier sees it in the counter queue, checks live stock, charges the customer, and PHP converts the order into a sale.** |

## Kiosk Order Flow (Client → Counter)

1. A kiosk session is created in `kiosk_sessions` and identified by a random token stored in the browser cookie — no customer login is required.
2. The kiosk lists active products that have stock, using a `SELECT ... JOIN` query over `products` and `categories`. Cost price and supplier data are not selected.
3. JavaScript sends only `product_id` and `quantity` to PHP via AJAX. PHP reads the price from `products`, so the price cannot be edited in the browser.
4. Items are stored in `kiosk_order_items` under a `kiosk_orders` row with status `building`.
5. **Send to Counter** sets the status to `submitted`, creates an order number such as `K-000007`, and shows it to the customer to tell the cashier. Stock is still untouched.
6. `counter/queue.php` refreshes every few seconds and lists submitted orders from a `SELECT ... GROUP BY` query.
7. The cashier opens the order, sees the live stock for each item, adjusts the quantity if something is short, chooses a payment method and confirms.
8. PHP saves the sale in `transactions` and `transaction_items`, deducts the quantity from `products.stock_qty`, inserts a row in `stock_audit_logs` for each line and sets the kiosk order to `confirmed`.
9. The kiosk does not poll order status. After submission it only shows the order number and tells the customer to give it to the cashier; **Start a new order** opens a fresh cart for the next customer.

## Technical Specifications & Database Architecture

**Frontend:** `HTML, CSS, JavaScript (AJAX for the kiosk cart and queue refresh)`  
**Backend:** `PHP with the MySQLi extension (mysqli_connect, mysqli_query, mysqli_real_escape_string)`  
**Databases:** `MySQL / MariaDB (InnoDB), both on the same XAMPP server instance`

### 1. pos_store_db

`Day-to-day store operations for the sales counter, the kiosks and the stockroom.`

| Table | Purpose |
| --- | --- |
| `users` | Employee accounts with roles (`cashier`, `manager`, `admin`). |
| `categories` | Product categories used to organise the catalog. |
| `suppliers` | Supplier company contact information. |
| `products` | Product list: SKU, barcode, prices, stock quantity, reorder threshold, active flag. |
| `kiosk_sessions` | Anonymous kiosk sessions (session token + expiry). |
| `kiosk_orders` | Customer-built orders with status `building → submitted → confirmed / cancelled`. |
| `kiosk_order_items` | Line items of a kiosk order. |
| `transactions` | Completed sales at the counter (cashier, payment method, totals, kiosk origin). |
| `transaction_items` | Products and quantities sold in each transaction. |

### 2. pos_analytics_logs_db

`Stores the audit trails, login history and saved daily reports separately from live sales data.`

| Table | Purpose |
| --- | --- |
| `stock_audit_logs` | History of every stock change (sales, restocks, opening stock, adjustments). |
| `user_login_logs` | Record of logins, failed logins and logouts. |
| `daily_sales_archival` | Saved end-of-day summary rows (one per date). |

## Database Design Notes

- All tables use **InnoDB** on the same MySQL/MariaDB server.
- Foreign keys are kept **inside** `pos_store_db`. The two databases are deliberately decoupled: `stock_audit_logs` stores a `product_id` value without a cross-database foreign key.
- Stock is deducted **only** by PHP when a sale is saved — never when a kiosk cart is created or submitted.
- Before confirming, `counter/process.php` checks that the kiosk order is still `submitted` and that each product has enough stock, so the same order cannot be checked out twice.
- The kiosk query never selects `cost_price` or supplier or employee columns.

## Implementation Plan & Responsibilities

| Member | Responsibility |
| --- | --- |
| Fahim Ahmed | Database schema, two-database connection layer, authentication and role-based access (login, session/auth helpers) |
| Ariful Anam Afridi | Kiosk UI (HTML/CSS/JS), cart interactions, cart AJAX endpoints, counter queue, cashier checkout / order confirmation flow |
| Jubaer Alam | Inventory module, audit logging, sales reports, shared layout/styling, testing and documentation |

## Deliverables

- Revised proposal (this document)
- `sql/pos_analytics_logs_db.sql` — analytics/logging schema
- `sql/pos_store_db.sql` — operational schema
- `sql/seed_data.sql` — sample data for demonstration
- `SCHEMA.md` — relational schema in textbook notation
- `erd/ERD.md` — figure index, legend, relationship notes and regeneration steps
- `erd/erd-chen-classical.dot` / `.svg` / `.png` — **classical Chen ER diagram** (primary report figure: rectangles, diamonds, ovals, 1/N cardinality, double lines for total participation)
- `erd/schema-diagram.svg` / `.png` — relational schema diagram grouped by database
