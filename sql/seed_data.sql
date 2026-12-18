-- =====================================================================
-- Demo / sample data for CSE311.6L Group 6.
-- Import order:
--   1) pos_analytics_logs_db.sql
--   2) pos_store_db.sql
--   3) analytics_routines.sql
--   4) this file
-- All demo accounts use password:  admin123
-- =====================================================================

USE pos_store_db;

-- ---------------------------------------------------------------- users
INSERT INTO users (id, full_name, username, password_hash, role, email) VALUES
 (1, 'Imrul Kader',   'admin',    '$2y$10$O6HF5wrfZ0aMerVuGPaPJ.ChVfm4b7g1n5q2ZCN8oWdhQA0tpMhOu', 'admin',   'imrul@pos.demo'),
 (2, 'Rakib Hossain', 'cashier1', '$2y$10$O6HF5wrfZ0aMerVuGPaPJ.ChVfm4b7g1n5q2ZCN8oWdhQA0tpMhOu', 'cashier', 'rakib@pos.demo'),
 (3, 'Bashar Islam',  'manager1', '$2y$10$O6HF5wrfZ0aMerVuGPaPJ.ChVfm4b7g1n5q2ZCN8oWdhQA0tpMhOu', 'manager', 'bashar@pos.demo');

-- ------------------------------------------------------------ categories
INSERT INTO categories (id, name, description) VALUES
 (1, 'Beverages',     'Drinks and bottled water'),
 (2, 'Snacks',        'Chips, chocolate and confectionery'),
 (3, 'Stationery',    'Notebooks, pens and paper'),
 (4, 'Dairy',         'Milk, butter and dairy items'),
 (5, 'Personal Care', 'Toothpaste, soap and daily essentials');

-- ------------------------------------------------------------- suppliers
INSERT INTO suppliers (id, company_name, contact_person, phone, email) VALUES
 (1, 'Fresh Supply Co.',   'Mr. Rahim', '01711-000111', 'sales@freshsupply.demo'),
 (2, 'Metro Distributors', 'Ms. Karim', '01711-000222', 'orders@metro.demo'),
 (3, 'City Wholesale',     'Mr. Alam',  '01711-000333', 'info@citywholesale.demo');

-- --------------------------------------------------------------- products
-- Product 3 is intentionally below its reorder threshold for the alert demo.
INSERT INTO products
 (id, sku, barcode, name, category_id, supplier_id, price, cost_price,
  stock_qty, min_stock_alert) VALUES
 (1,  'SKU-1001', '1001001', 'Mineral Water 500ml', 1, 1,  20.00, 12.00, 120, 20),
 (2,  'SKU-1002', '1001002', 'Orange Juice 250ml',  1, 1,  35.00, 22.00,  40, 15),
 (3,  'SKU-2001', '2002001', 'Potato Chips 90g',    2, 2,  50.00, 30.00,   8, 10),
 (4,  'SKU-2002', '2002002', 'Chocolate Bar',       2, 2,  40.00, 25.00,  60, 15),
 (5,  'SKU-3001', '3003001', 'A4 Notebook',         3, 2, 120.00, 80.00,  25, 10),
 (6,  'SKU-1003', '1001003', 'Mango Nectar 200ml',  1, 1,  30.00, 18.00,  48, 12),
 (7,  'SKU-1004', '1001004', 'Cold Coffee 250ml',   1, 3,  60.00, 38.00,  30, 10),
 (8,  'SKU-2003', '2002003', 'Salted Peanuts 100g', 2, 2,  25.00, 14.00,  55, 15),
 (9,  'SKU-2004', '2002004', 'Cream Biscuits 120g', 2, 3,  30.00, 17.00,  44, 12),
 (10, 'SKU-3002', '3003002', 'Gel Pen (Blue)',      3, 2,  12.00,  6.00,  80, 20),
 (11, 'SKU-3003', '3003003', 'Sticky Notes 76mm',   3, 2,  55.00, 32.00,  22,  8),
 (12, 'SKU-4001', '4004001', 'Fresh Milk 500ml',    4, 3,  45.00, 33.00,  36, 12),
 (13, 'SKU-4002', '4004002', 'Butter 200g',         4, 3,  95.00, 70.00,  18,  6),
 (14, 'SKU-5001', '5005001', 'Toothpaste 100g',     5, 3,  65.00, 40.00,  42, 10),
 (15, 'SKU-5002', '5005002', 'Hand Wash 250ml',     5, 3,  85.00, 55.00,  26,  8);

-- --------------------------------------------------------- kiosk_sessions
INSERT INTO kiosk_sessions (id, session_token, expires_at) VALUES
 (1, 'demo-token-kiosk-01', DATE_ADD(NOW(), INTERVAL 2 HOUR)),
 (2, 'demo-token-kiosk-02', DATE_ADD(NOW(), INTERVAL 2 HOUR));

-- ----------------------------------------------------------- kiosk_orders
-- Order 1: still being built by a customer.
-- Order 2: submitted and waiting at the counter (use this for the demo).
INSERT INTO kiosk_orders
 (id, session_id, order_no, status, submitted_at, total_amount) VALUES
 (1, 1, 'K-000001', 'building',  NULL, 80.00),
 (2, 2, 'K-000002', 'submitted', NOW(), 225.00);

INSERT INTO kiosk_order_items (order_id, product_id, quantity, unit_price) VALUES
 (1, 1, 2, 20.00),
 (1, 4, 1, 40.00),
 (2, 2, 3, 35.00),
 (2, 5, 1,120.00);

-- ---------------------------------------------- completed counter sale
-- Inserting items fires the triggers: stock is deducted and an audit row
-- is written into pos_analytics_logs_db.stock_audit_logs automatically.
INSERT INTO transactions
 (id, trans_no, cashier_id, kiosk_order_id, subtotal, discount_amount,
  total_amount, payment_method, trans_date, status) VALUES
 (1, 'T-DEMO-0001', 2, NULL, 90.00, 0.00, 90.00, 'cash', NOW(), 'completed');

INSERT INTO transaction_items (transaction_id, product_id, quantity, unit_price) VALUES
 (1, 1, 2, 20.00),
 (1, 3, 1, 50.00);

-- ------------------------------------------- example login audit record
USE pos_analytics_logs_db;
INSERT INTO user_login_logs (user_id, username, event_type, ip_address) VALUES
 (2, 'cashier1', 'login', '127.0.0.1');

-- Build the first archival row from the demo sale above.
CALL sp_archive_daily_sales(CURDATE());
