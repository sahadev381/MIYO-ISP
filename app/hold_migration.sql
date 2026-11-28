USE radius;
DROP PROCEDURE IF EXISTS sp_hold_migrate;
DELIMITER //
CREATE PROCEDURE sp_hold_migrate()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='on_hold') THEN
        ALTER TABLE `customers` ADD COLUMN `on_hold` tinyint(1) DEFAULT 0 COMMENT '1=account on hold';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='hold_date') THEN
        ALTER TABLE `customers` ADD COLUMN `hold_date` date DEFAULT NULL COMMENT 'Date hold was applied';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='hold_expiry_snapshot') THEN
        ALTER TABLE `customers` ADD COLUMN `hold_expiry_snapshot` date DEFAULT NULL COMMENT 'Expiry date at time of hold';
    END IF;
END //
DELIMITER ;
CALL sp_hold_migrate();
DROP PROCEDURE IF EXISTS sp_hold_migrate;
SELECT 'Hold migration complete.' AS status;
