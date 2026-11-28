USE radius;
DROP PROCEDURE IF EXISTS sp_static_migrate;
DELIMITER //
CREATE PROCEDURE sp_static_migrate()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='connection_type') THEN
        ALTER TABLE `customers`
            ADD COLUMN `connection_type` enum('pppoe','static') DEFAULT 'pppoe',
            ADD COLUMN `static_ip` varchar(45) DEFAULT NULL,
            ADD COLUMN `router_nas_id` int DEFAULT NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='static_online_cache') THEN
        CREATE TABLE `static_online_cache` (
            `username` varchar(64) NOT NULL PRIMARY KEY,
            `static_ip` varchar(45) DEFAULT NULL,
            `last_seen` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    END IF;
END //
DELIMITER ;
CALL sp_static_migrate();
DROP PROCEDURE IF EXISTS sp_static_migrate;
SELECT 'Static migration complete.' AS status;
