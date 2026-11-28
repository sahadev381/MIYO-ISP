USE radius;
DROP PROCEDURE IF EXISTS sp_portal_migrate;
DELIMITER //
CREATE PROCEDURE sp_portal_migrate()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='portal_password') THEN
        ALTER TABLE `customers` ADD COLUMN `portal_password` varchar(255) DEFAULT NULL COMMENT 'Separate hashed password for customer portal login';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='portal_enabled') THEN
        ALTER TABLE `customers` ADD COLUMN `portal_enabled` tinyint(1) DEFAULT 1 COMMENT '1=portal login allowed 0=blocked';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='notes') THEN
        ALTER TABLE `customers` ADD COLUMN `notes` text DEFAULT NULL;
    END IF;
END //
DELIMITER ;
CALL sp_portal_migrate();
DROP PROCEDURE IF EXISTS sp_portal_migrate;
SELECT 'Portal migration complete.' AS status;
