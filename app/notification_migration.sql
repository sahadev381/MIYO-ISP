-- ─────────────────────────────────────────────────────────────────────────────
-- Notification log + default settings (Settings → Notifications)
--
-- notification_log is both an audit trail and the dedupe mechanism: the unique
-- key (username, event, period_key) means a cron that runs twice — or two cron
-- runs overlapping — cannot send the same reminder twice. period_key is NULL for
-- on-demand events (welcome, ticket), and MySQL allows many NULLs in a unique
-- index, so those are never blocked.
--
-- Settings themselves are notify_* rows in system_config. They are NOT seeded
-- here: includes/notify.php treats a missing key as its default, so the feature
-- stays inert until somebody configures it on the page. That also means
-- re-running this file never resurrects a channel you deliberately turned off.
-- ─────────────────────────────────────────────────────────────────────────────

USE radius;

DROP PROCEDURE IF EXISTS sp_notification_migrate;
DELIMITER //
CREATE PROCEDURE sp_notification_migrate()
BEGIN
    /* system_config.config_value was varchar(50) — fine for a company name,
       useless for a message template or a gateway URL. Every long notify_*
       setting was silently rejected by strict mode (Data too long), so the
       value never landed and the page kept showing the default. Widen it once. */
    IF EXISTS (SELECT 1 FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'system_config'
                  AND COLUMN_NAME = 'config_value'
                  AND CHARACTER_MAXIMUM_LENGTH < 1000) THEN
        ALTER TABLE `system_config` MODIFY COLUMN `config_value` TEXT NOT NULL;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_log') THEN
        CREATE TABLE `notification_log` (
            `id`          bigint unsigned NOT NULL AUTO_INCREMENT,
            `customer_id` int            DEFAULT NULL,
            `username`    varchar(64)    DEFAULT NULL,
            `event`       varchar(32)    NOT NULL DEFAULT '',
            `channel`     enum('email','sms') NOT NULL DEFAULT 'email',
            `recipient`   varchar(190)   NOT NULL DEFAULT '',
            `subject`     varchar(255)   DEFAULT NULL,
            `body`        text           DEFAULT NULL,
            `status`      enum('sent','failed','skipped','dry') NOT NULL DEFAULT 'sent',
            `detail`      varchar(500)   DEFAULT NULL,
            `period_key`  varchar(64)    DEFAULT NULL,
            `created_at`  timestamp      NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_once` (`username`, `event`, `period_key`),
            KEY `idx_created` (`created_at`),
            KEY `idx_event` (`event`),
            KEY `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
    END IF;
END //
DELIMITER ;

CALL sp_notification_migrate();
DROP PROCEDURE IF EXISTS sp_notification_migrate;

SELECT 'notification_log ready' AS status,
       (SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notification_log') AS columns_;

-- How many customers can actually be reached today? Shown on the settings page.
SELECT COUNT(*)                                             AS customers,
       SUM(email IS NOT NULL AND email <> '')                AS reachable_by_email,
       SUM(phone IS NOT NULL AND phone <> '')                AS reachable_by_sms
  FROM customers;
