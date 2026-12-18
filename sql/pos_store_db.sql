-- =====================================================================
-- pos_store_db
-- Operational database: users, products, kiosk orders and sales.
-- Import order: 1) pos_analytics_logs_db.sql  2) this file  3) seed_data.sql
-- =====================================================================

CREATE DATABASE IF NOT EXISTS pos_store_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pos_store_db;

SET FOREIGN_KEY_CHECKS = 0;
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
-- role is one of: cashier, manager, admin
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  full_name      VARCHAR(100)  NOT NULL,
  username       VARCHAR(50)   NOT NULL UNIQUE,
  password_hash  VARCHAR(255)  NOT NULL,
  role           VARCHAR(20)   NOT NULL DEFAULT 'cashier',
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
  sku             VARCHAR(50)   NOT NULL UNIQUE,
  barcode         VARCHAR(50)   DEFAULT NULL UNIQUE,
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
  updated_at      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (category_id) REFERENCES categories(id),
  FOREIGN KEY (supplier_id) REFERENCES suppliers(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5. kiosk_sessions  (kiosk customers do not log in)
-- ---------------------------------------------------------------------
CREATE TABLE kiosk_sessions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  session_token VARCHAR(64) NOT NULL UNIQUE,
  created_at    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at    DATETIME    DEFAULT NULL,
  status        VARCHAR(20) NOT NULL DEFAULT 'active'
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6. kiosk_orders
-- status is one of: building, submitted, confirmed, cancelled
-- ---------------------------------------------------------------------
CREATE TABLE kiosk_orders (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  session_id     INT           NOT NULL,
  order_no       VARCHAR(20)   NOT NULL UNIQUE,
  status         VARCHAR(20)   NOT NULL DEFAULT 'building',
  created_at     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at   DATETIME      DEFAULT NULL,
  confirmed_at   DATETIME      DEFAULT NULL,
  confirmed_by   INT           DEFAULT NULL,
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
  unit_price  DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (order_id)   REFERENCES kiosk_orders(id),
  FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 8. transactions
-- payment_method is one of: cash, card, mobile
-- status is one of: completed, voided
-- ---------------------------------------------------------------------
CREATE TABLE transactions (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  trans_no        VARCHAR(30)   NOT NULL UNIQUE,
  cashier_id      INT           NOT NULL,
  kiosk_order_id  INT           DEFAULT NULL,
  subtotal        DECIMAL(10,2) NOT NULL,
  discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  total_amount    DECIMAL(10,2) NOT NULL,
  payment_method  VARCHAR(20)   NOT NULL,
  trans_date      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status          VARCHAR(20)   NOT NULL DEFAULT 'completed',
  FOREIGN KEY (cashier_id)     REFERENCES users(id),
  FOREIGN KEY (kiosk_order_id) REFERENCES kiosk_orders(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 9. transaction_items
-- The line total is calculated in SQL: quantity * unit_price
-- ---------------------------------------------------------------------
CREATE TABLE transaction_items (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  transaction_id INT           NOT NULL,
  product_id     INT           NOT NULL,
  quantity       INT           NOT NULL,
  unit_price     DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (transaction_id) REFERENCES transactions(id),
  FOREIGN KEY (product_id)     REFERENCES products(id)
) ENGINE=InnoDB;
