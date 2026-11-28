-- Grace system migration
-- Run: mysql -u radius -p radius < /var/www/html/isp-system/grace_migration.sql

USE radius;

DROP PROCEDURE IF EXISTS sp_grace_cols;
DELIMITER //
CREATE PROCEDURE sp_grace_cols()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='grace_used') THEN
        ALTER TABLE customers ADD COLUMN grace_used TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=grace given this cycle';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='grace_days_given') THEN
        ALTER TABLE customers ADD COLUMN grace_days_given INT NOT NULL DEFAULT 0 COMMENT 'Days given — deducted on next renew';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='grace_given_at') THEN
        ALTER TABLE customers ADD COLUMN grace_given_at DATETIME DEFAULT NULL COMMENT 'When grace was given';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='grace_expiry_before') THEN
        ALTER TABLE customers ADD COLUMN grace_expiry_before DATE DEFAULT NULL COMMENT 'Expiry before grace was added';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='activity_logs' AND COLUMN_NAME='record_id') THEN
        ALTER TABLE activity_logs ADD COLUMN record_id VARCHAR(100) DEFAULT NULL;
    ELSE
        -- Change INT to VARCHAR if needed
        ALTER TABLE activity_logs MODIFY COLUMN record_id VARCHAR(100) DEFAULT NULL;
    END IF;
END //
DELIMITER ;
CALL sp_grace_cols();
DROP PROCEDURE IF EXISTS sp_grace_cols;

SELECT 'Migration done.' AS status;
SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers'
AND COLUMN_NAME IN ('grace_used','grace_days_given','grace_given_at','grace_expiry_before');
