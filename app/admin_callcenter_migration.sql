-- ================================================================
-- ADMIN CALL-CENTER MIGRATION
--
-- The base schema (tables_structure.sql) does NOT contain the columns
-- admins.sip_ext and admins.call_center_enabled, and none of the other
-- migrations add them.
--
-- index.php runs, on every login POST:
--     SELECT id, username, password, role, branch_id,
--            sip_ext, call_center_enabled FROM admins WHERE username=?
--
-- Under PHP 8.1+ mysqli throws on an unknown column, so that prepare()
-- raises "Unknown column 'sip_ext' in 'field list'" and the login form
-- returns HTTP 500 instead of logging you in.
--
-- Safe to run repeatedly (checks information_schema first).
-- Run: mysql -u radius -p radius < admin_callcenter_migration.sql
-- ================================================================

USE radius;

DROP PROCEDURE IF EXISTS sp_admin_cc_migrate;

DELIMITER //
CREATE PROCEDURE sp_admin_cc_migrate()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = 'admins'
          AND COLUMN_NAME  = 'call_center_enabled'
    ) THEN
        ALTER TABLE `admins`
            ADD COLUMN `call_center_enabled` tinyint(1) NOT NULL DEFAULT 0
                COMMENT '1=this admin can use the call center / softphone';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = 'admins'
          AND COLUMN_NAME  = 'sip_ext'
    ) THEN
        ALTER TABLE `admins`
            ADD COLUMN `sip_ext` varchar(20) DEFAULT NULL
                COMMENT 'SIP extension assigned to this admin (call center)';
    END IF;

    -- The application also selects admins.role_id (role templates)
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = 'admins'
          AND COLUMN_NAME  = 'role_id'
    ) THEN
        ALTER TABLE `admins`
            ADD COLUMN `role_id` int DEFAULT NULL
                COMMENT 'FK to admin_roles.id';
    END IF;
END //
DELIMITER ;

CALL sp_admin_cc_migrate();
DROP PROCEDURE IF EXISTS sp_admin_cc_migrate;

SELECT 'Admin call-center migration complete.' AS status;
