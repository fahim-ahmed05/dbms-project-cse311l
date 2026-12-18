-- =====================================================================
-- pos_analytics_logs_db
-- Log tables and saved daily reports. Import this file first.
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
-- Log of stock changes. product_id has no foreign key because the two
-- databases are separate. The product name is saved with each row.
-- change_type: sale, void, restock, manual_adjustment, wastage
-- ---------------------------------------------------------------------
CREATE TABLE stock_audit_logs (
  id                    INT AUTO_INCREMENT PRIMARY KEY,
  product_id            INT          NOT NULL,
  product_name_snapshot VARCHAR(150) NOT NULL,
  change_type           VARCHAR(30)  NOT NULL,
  quantity_change       INT          NOT NULL,
  stock_before          INT          NOT NULL,
  stock_after           INT          NOT NULL,
  reference_type        VARCHAR(30)  DEFAULT NULL,
  reference_id          INT          DEFAULT NULL,
  notes                 VARCHAR(255) DEFAULT NULL,
  created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Login events. event_type: login, failed_login, logout
-- ---------------------------------------------------------------------
CREATE TABLE user_login_logs (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  user_id      INT          DEFAULT NULL,
  username     VARCHAR(50)  NOT NULL,
  event_type   VARCHAR(30)  NOT NULL,
  ip_address   VARCHAR(45)  DEFAULT NULL,
  user_agent   VARCHAR(255) DEFAULT NULL,
  event_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- One saved summary row per day, written by reports/sales.php.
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
