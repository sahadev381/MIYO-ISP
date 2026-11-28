USE radius;
DROP PROCEDURE IF EXISTS sp_notes_migrate;
DELIMITER //
CREATE PROCEDURE sp_notes_migrate()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='notes') THEN
        ALTER TABLE `customers` ADD COLUMN `notes` text DEFAULT NULL COMMENT 'Admin notes about this customer';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='portal_enabled') THEN
        ALTER TABLE `customers` ADD COLUMN `portal_enabled` tinyint(1) DEFAULT 1 COMMENT '1=can login to customer portal, 0=disabled';
    END IF;
END //
DELIMITER ;
CALL sp_notes_migrate();
DROP PROCEDURE IF EXISTS sp_notes_migrate;
SELECT 'Migration complete.' AS status;
