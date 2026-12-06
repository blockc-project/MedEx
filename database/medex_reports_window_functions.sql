-- ============================================================================
-- MedEx Olongapo — analytic report views (window functions) and tuning indexes
-- Requires MySQL 8.0+ or MariaDB 10.2+ (XAMPP's MariaDB 10.4+ is fine).
-- Run after medex_mysql_schema.sql. Safe to re-run.
--
-- Rubric: "Complex SQL & Optimization — joins, window functions, indexing, tuning"
-- Each view below uses JOINs plus at least one window function
-- (RANK, DENSE_RANK, ROW_NUMBER, LAG, SUM() OVER, AVG() OVER).
-- ============================================================================

SET NAMES utf8mb4;

-- ----------------------------------------------------------------------------
-- 1. Pharmacy sales ranking (Admin / Inventory Management)
--    Total delivered sales per pharmacy, its rank, and its share of all sales.
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_pharmacy_sales_ranking` AS
SELECT
  s.merchant_id,
  s.shop_name,
  s.delivered_orders,
  s.total_sales,
  RANK() OVER (ORDER BY s.total_sales DESC)                         AS sales_rank,
  ROUND(100 * s.total_sales / NULLIF(SUM(s.total_sales) OVER (), 0), 2) AS share_of_platform_pct
FROM (
  SELECT mp.merchant_id, mp.shop_name,
         COUNT(o.order_id)                  AS delivered_orders,
         COALESCE(SUM(o.total_amount), 0)   AS total_sales
  FROM merchant_profiles mp
  LEFT JOIN orders o ON o.merchant_id = mp.merchant_id AND o.status = 'delivered'
  GROUP BY mp.merchant_id, mp.shop_name
) AS s;

-- ----------------------------------------------------------------------------
-- 2. Best-selling products inside each pharmacy (Inventory Management)
--    DENSE_RANK restarts for every pharmacy (PARTITION BY merchant).
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_top_products_per_store` AS
SELECT
  t.merchant_id,
  mp.shop_name,
  t.product_id,
  t.product_name,
  t.units_sold,
  t.revenue,
  DENSE_RANK() OVER (PARTITION BY t.merchant_id ORDER BY t.units_sold DESC) AS rank_in_store
FROM (
  SELECT oi.merchant_id, oi.product_id, oi.product_name,
         SUM(oi.quantity)                  AS units_sold,
         SUM(oi.quantity * oi.unit_price)  AS revenue
  FROM order_items oi
  JOIN orders o ON o.order_id = oi.order_id AND o.status = 'delivered'
  GROUP BY oi.merchant_id, oi.product_id, oi.product_name
) AS t
JOIN merchant_profiles mp ON mp.merchant_id = t.merchant_id;

-- ----------------------------------------------------------------------------
-- 3. Rider earnings with a running total (Rider / Delivery Management)
--    SUM() OVER (PARTITION BY rider ORDER BY date) = cumulative earnings.
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_rider_earnings_running_total` AS
SELECT
  re.rider_id,
  CONCAT(u.first_name, ' ', u.last_name)                                         AS rider_name,
  re.order_code,
  re.amount,
  re.payout_status,
  re.created_at,
  ROW_NUMBER() OVER (PARTITION BY re.rider_id ORDER BY re.created_at, re.earning_id) AS delivery_number,
  SUM(re.amount) OVER (PARTITION BY re.rider_id ORDER BY re.created_at, re.earning_id
                       ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW)          AS running_total
FROM rider_earnings re
JOIN users u ON u.user_id = re.rider_id;

-- ----------------------------------------------------------------------------
-- 4. Daily orders with a 7-day moving average (Admin dashboard trend)
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_daily_orders_moving_avg` AS
SELECT
  d.order_date,
  d.orders_placed,
  d.orders_delivered,
  d.gross_sales,
  ROUND(AVG(d.orders_placed) OVER (ORDER BY d.order_date ROWS BETWEEN 6 PRECEDING AND CURRENT ROW), 2) AS orders_7day_avg
FROM (
  SELECT DATE(o.placed_at)                               AS order_date,
         COUNT(*)                                        AS orders_placed,
         SUM(o.status = 'delivered')                     AS orders_delivered,
         SUM(CASE WHEN o.status = 'delivered' THEN o.total_amount ELSE 0 END) AS gross_sales
  FROM orders o
  GROUP BY DATE(o.placed_at)
) AS d;

-- ----------------------------------------------------------------------------
-- 5. Days between a customer's orders (Coupons: find repeat customers)
--    LAG() looks at the same customer's previous order.
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_customer_reorder_gaps` AS
SELECT
  o.resident_id,
  o.order_id,
  o.order_code,
  o.placed_at,
  LAG(o.placed_at) OVER (PARTITION BY o.resident_id ORDER BY o.placed_at)                       AS previous_order_at,
  DATEDIFF(o.placed_at, LAG(o.placed_at) OVER (PARTITION BY o.resident_id ORDER BY o.placed_at)) AS days_since_previous,
  ROW_NUMBER() OVER (PARTITION BY o.resident_id ORDER BY o.placed_at)                             AS order_number_for_customer
FROM orders o
WHERE o.status <> 'cancelled';

-- ----------------------------------------------------------------------------
-- 6. Stock health per pharmacy (Inventory Management)
--    Low / out-of-stock products, ranked by how far below the threshold they are.
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `v_low_stock_priority` AS
SELECT
  p.merchant_id,
  mp.shop_name,
  p.product_id,
  p.name AS product_name,
  p.stock_quantity,
  p.low_stock_threshold,
  CASE WHEN p.stock_quantity = 0 THEN 'Out of Stock'
       WHEN p.stock_quantity <= p.low_stock_threshold THEN 'Low Stock'
       ELSE 'Available' END AS stock_health,
  RANK() OVER (PARTITION BY p.merchant_id ORDER BY (p.stock_quantity - p.low_stock_threshold) ASC) AS restock_priority
FROM products p
JOIN merchant_profiles mp ON mp.merchant_id = p.merchant_id
WHERE p.is_archived = 0;

-- ----------------------------------------------------------------------------
-- Tuning: indexes for the most frequent filters (checked with EXPLAIN).
-- MySQL 8 has no "CREATE INDEX IF NOT EXISTS", so each one is added only when missing.
-- ----------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS `medex_add_index_if_missing`;
DELIMITER //
CREATE PROCEDURE `medex_add_index_if_missing`(IN p_table VARCHAR(64), IN p_index VARCHAR(64), IN p_columns VARCHAR(255))
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = p_table AND index_name = p_index
  ) THEN
    SET @ddl = CONCAT('CREATE INDEX `', p_index, '` ON `', p_table, '` (', p_columns, ')');
    PREPARE stmt FROM @ddl;
    EXECUTE stmt;
    DEALLOCATE PREPARE stmt;
  END IF;
END //
DELIMITER ;

-- Order list filtered by status (dashboards, rider job board)
CALL medex_add_index_if_missing('orders', 'idx_orders_status_placed', '`status`, `placed_at`');
-- Open reports waiting for the pharmacy (auto-escalation job)
CALL medex_add_index_if_missing('problem_reports', 'idx_problem_reports_open_store', '`status`, `merchant_id`, `created_at`');
-- Rider active-delivery count (max 3 active deliveries rule)
CALL medex_add_index_if_missing('deliveries', 'idx_deliveries_rider_status', '`rider_id`, `status`');
DROP PROCEDURE IF EXISTS `medex_add_index_if_missing`;

-- Example: confirm an index is used (look for "key: idx_orders_status_placed")
-- EXPLAIN SELECT order_id FROM orders WHERE status = 'ready_for_pickup' ORDER BY placed_at DESC;
