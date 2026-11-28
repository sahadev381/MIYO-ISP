-- ============================================================
-- Plan pricing & items migration
-- Run: mysql -u radius -p radius < /var/www/html/isp-system/plan_migration.sql
-- ============================================================
USE radius;

-- Add columns safely using procedure
DROP PROCEDURE IF EXISTS sp_plan_migrate;
DELIMITER //
CREATE PROCEDURE sp_plan_migrate()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plans' AND COLUMN_NAME='price_1m') THEN
        ALTER TABLE `plans` ADD COLUMN `price_1m` decimal(10,2) DEFAULT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plans' AND COLUMN_NAME='price_3m') THEN
        ALTER TABLE `plans` ADD COLUMN `price_3m` decimal(10,2) DEFAULT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plans' AND COLUMN_NAME='price_6m') THEN
        ALTER TABLE `plans` ADD COLUMN `price_6m` decimal(10,2) DEFAULT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plans' AND COLUMN_NAME='price_12m') THEN
        ALTER TABLE `plans` ADD COLUMN `price_12m` decimal(10,2) DEFAULT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='plans' AND COLUMN_NAME='fup_reset') THEN
        ALTER TABLE `plans` ADD COLUMN `fup_reset` enum('daily','weekly','monthly') DEFAULT 'monthly';
    END IF;
END //
DELIMITER ;
CALL sp_plan_migrate();
DROP PROCEDURE IF EXISTS sp_plan_migrate;

-- Copy existing price to price_1m where not set
UPDATE `plans` SET price_1m = price WHERE price_1m IS NULL AND price > 0;

-- One-time cost items
CREATE TABLE IF NOT EXISTS `plan_items` (
    `id`          int NOT NULL AUTO_INCREMENT,
    `name`        varchar(100) NOT NULL,
    `description` varchar(255) DEFAULT NULL,
    `price`       decimal(10,2) NOT NULL DEFAULT '0.00',
    `category`    varchar(50)   DEFAULT 'General',
    `status`      enum('active','inactive') DEFAULT 'active',
    `created_at`  timestamp DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Items per invoice
CREATE TABLE IF NOT EXISTS `invoice_items` (
    `id`         int NOT NULL AUTO_INCREMENT,
    `invoice_id` int NOT NULL,
    `item_id`    int NOT NULL,
    `item_name`  varchar(100) NOT NULL,
    `price`      decimal(10,2) NOT NULL DEFAULT '0.00',
    PRIMARY KEY (`id`),
    KEY `invoice_id` (`invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Per-plan item price overrides
CREATE TABLE IF NOT EXISTS `plan_item_prices` (
    `id`       int NOT NULL AUTO_INCREMENT,
    `item_id`  int NOT NULL,
    `plan_id`  int NOT NULL,
    `price`    decimal(10,2) NOT NULL DEFAULT '0.00',
    PRIMARY KEY (`id`),
    UNIQUE KEY `item_plan` (`item_id`,`plan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SELECT 'Migration complete.' AS status;
