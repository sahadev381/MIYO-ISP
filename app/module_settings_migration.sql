-- ─────────────────────────────────────────────────────────────────────────────
-- Module switches (Settings → Modules)
--
-- Seeds one system_config row per module: config_key = 'module_<key>',
-- config_value '1' = enabled, '0' = disabled.
--
-- Safe to run on an existing install: ON DUPLICATE KEY UPDATE config_key =
-- config_key is a deliberate no-op, so a module you have already switched off
-- stays off. Rows are also optional at runtime — modules.php treats a missing
-- row as enabled, so the app behaves correctly even if this migration is never
-- run. Seeding just makes the state explicit in the table.
-- ─────────────────────────────────────────────────────────────────────────────

USE radius;

DROP PROCEDURE IF EXISTS sp_modules_migrate;
DELIMITER //
CREATE PROCEDURE sp_modules_migrate()
BEGIN
    INSERT INTO system_config (config_key, config_value) VALUES ('module_customers',   '1')
        ON DUPLICATE KEY UPDATE config_key = config_key;
    INSERT INTO system_config (config_key, config_value) VALUES ('module_cashdesk',    '1')
        ON DUPLICATE KEY UPDATE config_key = config_key;
    INSERT INTO system_config (config_key, config_value) VALUES ('module_tr069',       '1')
        ON DUPLICATE KEY UPDATE config_key = config_key;
    INSERT INTO system_config (config_key, config_value) VALUES ('module_call_center', '1')
        ON DUPLICATE KEY UPDATE config_key = config_key;
END //
DELIMITER ;

CALL sp_modules_migrate();
DROP PROCEDURE IF EXISTS sp_modules_migrate;

SELECT config_key, config_value
  FROM system_config
 WHERE config_key LIKE 'module\_%'
 ORDER BY config_key;
