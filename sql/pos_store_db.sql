-- =====================================================================
-- pos_store_db
-- Operational schema: users, catalog, kiosk orders, sales.
-- Import AFTER pos_analytics_logs_db.sql (a trigger writes to its log table).
-- Re-running this file resets the operational data.
-- =====================================================================

CREATE DATABASE IF NOT EXISTS pos_store_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pos_store_db;

SET FOREIGN_KEY_CHECKS = 0;
DROP TRIGGER IF EXISTS trg_transaction_items_bi;
DROP TRIGGER IF EXISTS trg_transaction_items_ai;
DROP TRIGGER IF EXISTS trg_transaction_items_ad;
DROP TRIGGER IF EXISTS trg_products_au;
DROP VIEW IF EXISTS vw_top_selling_products;
DROP VIEW IF EXISTS vw_daily_sales;
DROP VIEW IF EXISTS vw_kiosk_pending_orders;
DROP VIEW IF EXISTS vw_kiosk_catalog;
DROP VIEW IF EXISTS vw_low_stock;
DROP PROCEDURE IF EXISTS sp_confirm_kiosk_order;
DROP PROCEDURE IF EXISTS sp_submit_kiosk_order;
DROP TABLE IF EXISTS kiosk_order_items;
DROP TABLE IF EXISTS kiosk_orders;
DROP TABLE IF EXISTS kiosk_sessions;
DROP TABLE IF EXISTS transaction_items;
DROP TABLE IF EXISTS transactions;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS suppliers;
DROP TABLE IF EXISTS categories;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- 1. users
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(100)  NOT NULL,
  username       VARCHAR(50)   NOT NULL UNIQUE,
  password_hash  VARCHAR(255)  NOT NULL COMMENT 'password_hash() output from PHP',
  role           ENUM('cashier','manager','admin') NOT NULL DEFAULT 'cashier',
  email          VARCHAR(120)  DEFAULT NULL,
  phone          VARCHAR(20)   DEFAULT NULL,
  is_active      TINYINT(1)    NOT NULL DEFAULT 1,
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at  DATETIME      DEFAULT NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2. categories
-- ---------------------------------------------------------------------
CREATE TABLE categories (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(100) NOT NULL UNIQUE,
  description  VARCHAR(255) DEFAULT NULL,
  created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3. suppliers
-- ---------------------------------------------------------------------
CREATE TABLE suppliers (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  company_name   VARCHAR(150) NOT NULL,
  contact_person VARCHAR(100) DEFAULT NULL,
  phone          VARCHAR(30)  NOT NULL,
  email          VARCHAR(120) DEFAULT NULL,
  address        VARCHAR(255) DEFAULT NULL,
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 4. products
-- ---------------------------------------------------------------------
CREATE TABLE products (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  sku             VARCHAR(50)   NOT NULL UNIQUE COMMENT 'serial code / barcode',
  barcode         VARCHAR(50)   UNIQUE DEFAULT NULL,
  name            VARCHAR(150)  NOT NULL,
  description     VARCHAR(255)  DEFAULT NULL,
  category_id     INT           NOT NULL,
  supplier_id     INT           DEFAULT NULL,
  price           DECIMAL(10,2) NOT NULL,
  cost_price      DECIMAL(10,2) NOT NULL,
  stock_qty       INT           NOT NULL DEFAULT 0,
  min_stock_alert INT           NOT NULL DEFAULT 5,
  is_active       TINYINT(1)    NOT NULL DEFAULT 1,
  created_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
                                ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (category_id) REFERENCES categories(id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
  CHECK (price >= 0),
  CHECK (cost_price >= 0),
  CHECK (stock_qty >= 0),
  CHECK (min_stock_alert >= 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5. kiosk_sessions  (public kiosks have no customer login)
-- ---------------------------------------------------------------------
CREATE TABLE kiosk_sessions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  kiosk_code    VARCHAR(20)  NOT NULL COMMENT 'e.g. KIOSK-01',
  session_token VARCHAR(64)  NOT NULL UNIQUE COMMENT 'random token kept in browser cookie/localStorage',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME     DEFAULT NULL,
  status        ENUM('active','closed') NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6. kiosk_orders
-- ---------------------------------------------------------------------
CREATE TABLE kiosk_orders (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  session_id     INT          NOT NULL,
  order_no       VARCHAR(20)  NOT NULL UNIQUE COMMENT 'human-readable number shown to customer, e.g. K-000007',
  customer_name  VARCHAR(60)  NOT NULL DEFAULT '' COMMENT 'name or short reference the customer gives the cashier',
  status         ENUM('building','submitted','confirmed','cancelled') NOT NULL DEFAULT 'building',
  created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at   DATETIME     DEFAULT NULL,
  confirmed_at   DATETIME     DEFAULT NULL,
  confirmed_by   INT          DEFAULT NULL,
  total_amount   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  FOREIGN KEY (session_id)   REFERENCES kiosk_sessions(id),
  FOREIGN KEY (confirmed_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 7. kiosk_order_items
-- ---------------------------------------------------------------------
CREATE TABLE kiosk_order_items (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  order_id    INT           NOT NULL,
  product_id  INT           NOT NULL,
  quantity    INT           NOT NULL,
  unit_price  DECIMAL(10,2) NOT NULL COMMENT 'snapshot for display; PHP re-checks DB price at checkout',
  FOREIGN KEY (order_id)   REFERENCES kiosk_orders(id),
  FOREIGN KEY (product_id) REFERENCES products(id),
  CHECK (quantity > 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 8. transactions
-- ---------------------------------------------------------------------
CREATE TABLE transactions (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  trans_no        VARCHAR(30)  NOT NULL UNIQUE COMMENT 'receipt number',
  cashier_id      INT          NOT NULL,
  kiosk_order_id  INT          DEFAULT NULL COMMENT 'NULL for direct counter sales',
  subtotal        DECIMAL(10,2) NOT NULL,
  discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  total_amount    DECIMAL(10,2) NOT NULL COMMENT 'subtotal - discount',
  payment_method  ENUM('cash','card','mobile') NOT NULL,
  trans_date      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status          ENUM('completed','voided') NOT NULL DEFAULT 'completed',
  FOREIGN KEY (cashier_id)     REFERENCES users(id),
  FOREIGN KEY (kiosk_order_id) REFERENCES kiosk_orders(id),
  CHECK (subtotal >= 0),
  CHECK (discount_amount >= 0),
  CHECK (total_amount >= 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 9. transaction_items
-- ---------------------------------------------------------------------
CREATE TABLE transaction_items (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  transaction_id INT           NOT NULL,
  product_id     INT           NOT NULL,
  quantity       INT           NOT NULL,
  unit_price     DECIMAL(10,2) NOT NULL,
  line_total     DECIMAL(10,2) AS (quantity * unit_price) STORED,
  FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  FOREIGN KEY (product_id)     REFERENCES products(id),
  CHECK (quantity > 0)
) ENGINE=InnoDB;

-- =====================================================================
-- VIEWS
-- =====================================================================

-- Manager reorder dashboard.
CREATE VIEW vw_low_stock AS
SELECT p.id, p.sku, p.name, p.stock_qty, p.min_stock_alert,
       s.company_name AS supplier_name,
       s.phone        AS supplier_phone,
       s.email        AS supplier_email
FROM products p
LEFT JOIN suppliers s ON s.id = p.supplier_id
WHERE p.is_active = 1 AND p.stock_qty <= p.min_stock_alert
ORDER BY p.stock_qty ASC;

-- Restricted catalog for the public kiosk: no cost price and no supplier data.
CREATE VIEW vw_kiosk_catalog AS
SELECT p.id, p.sku, p.name, p.description, p.price, c.name AS category_name
FROM products p
JOIN categories c ON c.id = p.category_id
WHERE p.is_active = 1 AND p.stock_qty > 0;

-- Counter queue of kiosk orders waiting for checkout.
CREATE VIEW vw_kiosk_pending_orders AS
SELECT ko.id, ko.order_no, ko.customer_name, ko.session_id, ks.kiosk_code,
       ko.submitted_at, ko.total_amount,
       COUNT(koi.id)   AS item_count,
       SUM(koi.quantity) AS total_units
FROM kiosk_orders ko
JOIN kiosk_sessions ks  ON ks.id  = ko.session_id
JOIN kiosk_order_items koi ON koi.order_id = ko.id
WHERE ko.status = 'submitted'
GROUP BY ko.id, ko.order_no, ko.customer_name, ko.session_id, ks.kiosk_code,
         ko.submitted_at, ko.total_amount;

-- Revenue overview for the reports page.
CREATE VIEW vw_daily_sales AS
SELECT DATE(t.trans_date)  AS sales_date,
       COUNT(*)            AS total_transactions,
       SUM(t.subtotal)     AS gross_sales,
       SUM(t.discount_amount) AS total_discount,
       SUM(t.total_amount) AS net_sales
FROM transactions t
WHERE t.status = 'completed'
GROUP BY DATE(t.trans_date);

CREATE VIEW vw_top_selling_products AS
SELECT p.id, p.sku, p.name,
       SUM(ti.quantity)   AS units_sold,
       SUM(ti.line_total) AS revenue
FROM transaction_items ti
JOIN products p     ON p.id = ti.product_id
JOIN transactions t ON t.id = ti.transaction_id
WHERE t.status = 'completed'
GROUP BY p.id, p.sku, p.name
ORDER BY units_sold DESC
LIMIT 5;

-- =====================================================================
-- TRIGGERS
-- @pos_ctx_type / @pos_ctx_id pass context from the sale triggers to the
-- shared product-audit trigger so a sale is not logged as a manual edit.
-- =====================================================================

DELIMITER //

CREATE TRIGGER trg_transaction_items_bi
BEFORE INSERT ON transaction_items
FOR EACH ROW
BEGIN
  DECLARE v_stock INT DEFAULT 0;

  IF NEW.quantity <= 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Quantity must be positive.';
  END IF;

  SELECT stock_qty INTO v_stock FROM products WHERE id = NEW.product_id;

  IF v_stock IS NULL THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Product does not exist.';
  END IF;
  IF v_stock < NEW.quantity THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Insufficient stock for this item.';
  END IF;
END //

CREATE TRIGGER trg_transaction_items_ai
AFTER INSERT ON transaction_items
FOR EACH ROW
BEGIN
  SET @pos_ctx_type = 'sale';
  SET @pos_ctx_id   = NEW.transaction_id;
  UPDATE products SET stock_qty = stock_qty - NEW.quantity WHERE id = NEW.product_id;
  SET @pos_ctx_type = NULL;
  SET @pos_ctx_id   = NULL;
END //

CREATE TRIGGER trg_transaction_items_ad
AFTER DELETE ON transaction_items
FOR EACH ROW
BEGIN
  SET @pos_ctx_type = 'void';
  SET @pos_ctx_id   = OLD.transaction_id;
  UPDATE products SET stock_qty = stock_qty + OLD.quantity WHERE id = OLD.product_id;
  SET @pos_ctx_type = NULL;
  SET @pos_ctx_id   = NULL;
END //

CREATE TRIGGER trg_products_au
AFTER UPDATE ON products
FOR EACH ROW
BEGIN
  DECLARE v_change_type VARCHAR(20);

  IF NEW.stock_qty <> OLD.stock_qty THEN
    SET v_change_type = CASE
      WHEN @pos_ctx_type = 'sale' THEN 'sale'
      WHEN @pos_ctx_type = 'void' THEN 'void'
      WHEN NEW.stock_qty > OLD.stock_qty THEN 'restock'
      ELSE 'manual_adjustment'
    END;

    INSERT INTO pos_analytics_logs_db.stock_audit_logs
      (product_id, product_name_snapshot, change_type, quantity_change,
       stock_before, stock_after, reference_type, reference_id)
    VALUES
      (NEW.id, NEW.name, v_change_type, NEW.stock_qty - OLD.stock_qty,
       OLD.stock_qty, NEW.stock_qty,
       CASE WHEN @pos_ctx_type IS NULL THEN 'manual' ELSE @pos_ctx_type END,
       @pos_ctx_id);
  END IF;
END //

-- =====================================================================
-- STORED PROCEDURES
-- =====================================================================

-- Customer presses "Send to Counter". Rejects empty carts and assigns a
-- receipt-style order number if PHP did not provide one.
CREATE PROCEDURE sp_submit_kiosk_order(IN p_order_id INT)
BEGIN
  DECLARE v_count INT DEFAULT 0;

  SELECT COUNT(*) INTO v_count FROM kiosk_order_items WHERE order_id = p_order_id;

  IF v_count = 0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Cannot submit an empty kiosk order.';
  END IF;

  UPDATE kiosk_orders
     SET order_no = CASE WHEN order_no IS NULL OR order_no = ''
                         THEN CONCAT('K-', LPAD(id, 6, '0')) ELSE order_no END
   WHERE id = p_order_id;

  UPDATE kiosk_orders
     SET status = 'submitted', submitted_at = NOW()
   WHERE id = p_order_id AND status = 'building';
END //

-- Cashier confirms payment. The whole conversion happens in ONE InnoDB
-- transaction; the stock triggers and the cross-database audit write are
-- therefore committed or rolled back together.
CREATE PROCEDURE sp_confirm_kiosk_order(
  IN p_order_id        INT,
  IN p_cashier_id      INT,
  IN p_payment_method  VARCHAR(20)
)
BEGIN
  DECLARE v_status   VARCHAR(20);
  DECLARE v_total    DECIMAL(10,2) DEFAULT 0.00;
  DECLARE v_trans_id INT;

  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    ROLLBACK;
    RESIGNAL;
  END;

  START TRANSACTION;

    -- Lock the order so two cashiers cannot check out the same kiosk order.
    SELECT status INTO v_status
      FROM kiosk_orders WHERE id = p_order_id FOR UPDATE;

    IF v_status IS NULL THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Kiosk order not found.';
    END IF;
    IF v_status <> 'submitted' THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Kiosk order is not waiting at the counter.';
    END IF;

    SELECT COALESCE(SUM(unit_price * quantity), 0.00) INTO v_total
      FROM kiosk_order_items WHERE order_id = p_order_id;

    INSERT INTO transactions
      (trans_no, cashier_id, kiosk_order_id, subtotal, discount_amount,
       total_amount, payment_method, trans_date, status)
    VALUES
      (CONCAT('T-', DATE_FORMAT(NOW(), '%Y%m%d'), '-', LPAD(p_order_id, 6, '0')),
       p_cashier_id, p_order_id, v_total, 0.00, v_total,
       p_payment_method, NOW(), 'completed');

    SET v_trans_id = LAST_INSERT_ID();

    -- Fires trg_transaction_items_bi / _ai (stock check + deduction + audit).
    INSERT INTO transaction_items (transaction_id, product_id, quantity, unit_price)
    SELECT v_trans_id, product_id, quantity, unit_price
      FROM kiosk_order_items WHERE order_id = p_order_id;

    UPDATE kiosk_orders
       SET status = 'confirmed', confirmed_at = NOW(), confirmed_by = p_cashier_id
     WHERE id = p_order_id;

  COMMIT;
END //

DELIMITER ;
