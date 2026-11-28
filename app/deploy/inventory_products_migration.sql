-- inventory_products_migration.sql
-- Adds the product catalogue the Inventory → "Produce"/Products page manages,
-- and links each stock unit back to the product it was bought as.
--
-- Idempotent: safe to re-run. The table is created only if missing, and the
-- product_id column is added only if it is not already there.

CREATE TABLE IF NOT EXISTS inventory_products (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    category    VARCHAR(100) NOT NULL DEFAULT '',
    name        VARCHAR(150) NOT NULL,
    brand       VARCHAR(100) NOT NULL DEFAULT '',
    model       VARCHAR(100) NOT NULL DEFAULT '',
    cost_price  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    sale_price  DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    unit        VARCHAR(20)  NOT NULL DEFAULT 'pcs',
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Link each stock unit to the catalogue product it came from. NULL until the
-- stock is registered against a product (legacy / manual entries stay NULL).
SET @has_col = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = 'isp_system'
       AND TABLE_NAME   = 'inventory_items'
       AND COLUMN_NAME  = 'product_id'
);
SET @sql = IF(@has_col = 0,
    'ALTER TABLE inventory_items ADD COLUMN product_id INT NULL AFTER issued_to_staff',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
