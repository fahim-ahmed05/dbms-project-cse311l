-- =====================================================================
-- pos_analytics_logs_db
-- Historical audit trails, security events and pre-calculated reports.
-- Import this file FIRST (the triggers in pos_store_db reference
-- stock_audit_logs below by fully-qualified name).
-- =====================================================================

CREATE DATABASE IF NOT EXISTS pos_analytics_logs_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE pos_analytics_logs_db;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS daily_sales_archival;
DROP TABLE IF EXISTS user_login_logs;
DROP TABLE IF EXISTS stock_audit_logs;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- Append-only log of every physical stock change.
-- product_id is intentionally NOT a cross-database foreign key: the two
-- databases are decoupled, so a snapshot of the name is stored as well.
-- ---------------------------------------------------------------------
CREATE TABLE stock_audit_logs (
  id                    INT AUTO_INCREMENT PRIMARY KEY,
  product_id            INT             NOT NULL,
  product_name_snapshot VARCHAR(150)    NOT NULL,
  change_type           ENUM('sale','void','restock','manual_adjustment','wastage') NOT NULL,
  quantity_change       INT             NOT NULL COMMENT 'signed: negative = stock out, positive = stock in',
  stock_before          INT             NOT NULL,
  stock_after           INT             NOT NULL,
  reference_type        VARCHAR(30)     DEFAULT NULL COMMENT 'sale, void, restock, manual, ...',
  reference_id          INT             DEFAULT NULL COMMENT 'transaction id or other source id',
  notes                 VARCHAR(255)    DEFAULT NULL,
  created_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_stock_audit_product (product_id),
  INDEX idx_stock_audit_created (created_at),
  INDEX idx_stock_audit_reference (reference_type, reference_id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Authentication / security events.
-- ---------------------------------------------------------------------
CREATE TABLE user_login_logs (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT          DEFAULT NULL,
  username     VARCHAR(50)  NOT NULL,
  event_type   ENUM('login','failed_login','logout') NOT NULL,
  ip_address   VARCHAR(45)  DEFAULT NULL,
  user_agent   VARCHAR(255) DEFAULT NULL,
  event_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_user (user_id),
  INDEX idx_login_event_at (event_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- End-of-day summary reports (populated by sp_archive_daily_sales).
-- ---------------------------------------------------------------------
CREATE TABLE daily_sales_archival (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  sales_date          DATE          NOT NULL UNIQUE,
  total_transactions  INT           NOT NULL DEFAULT 0,
  total_items_sold    INT           NOT NULL DEFAULT 0,
  gross_sales         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total_discount      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  net_sales           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  total_profit        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  archived_at         DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
