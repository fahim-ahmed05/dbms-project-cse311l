-- =====================================================================
-- Analytics stored procedure.
-- Import LAST (after both schemas exist), because it reads from
-- pos_store_db tables.
-- =====================================================================

USE pos_analytics_logs_db;

DROP PROCEDURE IF EXISTS sp_archive_daily_sales;

DELIMITER //

-- End-of-day rollup: called by the manager's "Archive today's sales"
-- action (or by a scheduler). Re-running for the same date refreshes it.
-- Header totals and line-item totals are calculated in SEPARATE queries:
-- joining headers directly to line items would count each transaction's
-- subtotal/total once per line item.
CREATE PROCEDURE sp_archive_daily_sales(IN p_date DATE)
BEGIN
  DECLARE v_tx        INT           DEFAULT 0;
  DECLARE v_items     INT           DEFAULT 0;
  DECLARE v_gross     DECIMAL(12,2) DEFAULT 0.00;
  DECLARE v_discount  DECIMAL(12,2) DEFAULT 0.00;
  DECLARE v_net       DECIMAL(12,2) DEFAULT 0.00;
  DECLARE v_profit    DECIMAL(12,2) DEFAULT 0.00;

  SELECT COUNT(*),
         COALESCE(SUM(subtotal), 0.00),
         COALESCE(SUM(discount_amount), 0.00),
         COALESCE(SUM(total_amount), 0.00)
    INTO v_tx, v_gross, v_discount, v_net
    FROM pos_store_db.transactions
   WHERE status = 'completed' AND DATE(trans_date) = p_date;

  SELECT COALESCE(SUM(ti.quantity), 0),
         COALESCE(SUM((ti.unit_price - p.cost_price) * ti.quantity), 0.00)
    INTO v_items, v_profit
    FROM pos_store_db.transaction_items ti
    JOIN pos_store_db.transactions t ON t.id = ti.transaction_id
    JOIN pos_store_db.products p      ON p.id = ti.product_id
   WHERE t.status = 'completed' AND DATE(t.trans_date) = p_date;

  INSERT INTO daily_sales_archival
    (sales_date, total_transactions, total_items_sold,
     gross_sales, total_discount, net_sales, total_profit)
  VALUES
    (p_date, v_tx, v_items, v_gross, v_discount, v_net, v_profit)
  ON DUPLICATE KEY UPDATE
    total_transactions = VALUES(total_transactions),
    total_items_sold   = VALUES(total_items_sold),
    gross_sales        = VALUES(gross_sales),
    total_discount     = VALUES(total_discount),
    net_sales          = VALUES(net_sales),
    total_profit       = VALUES(total_profit),
    archived_at        = CURRENT_TIMESTAMP;
END //

DELIMITER ;
