-- ================================================================
-- ROLE TEMPLATES MIGRATION (MySQL 5.7 / 8.0 compatible)
-- Run: mysql -u radius -p radius < role_migration.sql
-- ================================================================

USE radius;

-- ── Step 1: Create admin_roles table ──────────────────────────
CREATE TABLE IF NOT EXISTS `admin_roles` (
    `id`          INT          NOT NULL AUTO_INCREMENT,
    `name`        VARCHAR(80)  NOT NULL,
    `description` VARCHAR(255) DEFAULT '',
    `color`       VARCHAR(10)  DEFAULT '#3b82f6',
    `icon`        VARCHAR(50)  DEFAULT 'fa-user-gear',
    `permissions` TEXT         NOT NULL,
    `is_system`   TINYINT(1)   DEFAULT 0,
    `created_at`  DATETIME     DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_role_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Step 2: Add role_id to admins safely via stored procedure ──
DROP PROCEDURE IF EXISTS sp_add_role_id;

DELIMITER //
CREATE PROCEDURE sp_add_role_id()
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = 'admins'
          AND COLUMN_NAME  = 'role_id'
    ) THEN
        ALTER TABLE `admins`
            ADD COLUMN `role_id` INT DEFAULT NULL
            COMMENT 'FK to admin_roles.id — last applied template';
        SELECT 'Added column admins.role_id' AS result;
    ELSE
        SELECT 'Column admins.role_id already exists' AS result;
    END IF;
END //
DELIMITER ;

CALL sp_add_role_id();
DROP PROCEDURE IF EXISTS sp_add_role_id;

-- ── Step 3: Seed default role templates ───────────────────────
INSERT IGNORE INTO `admin_roles`
    (`name`, `description`, `color`, `icon`, `permissions`, `is_system`)
VALUES

('Super Admin',
 'Full access to everything — no restrictions.',
 '#6d28d9', 'fa-crown',
 '{"cashdesk":1,"modules":{"dashboard":{"view":1,"edit":1},"customers":{"view":1,"edit":1},"financial":{"view":1,"edit":1},"tickets":{"view":1,"edit":1},"online":{"view":1,"edit":1},"fup":{"view":1,"edit":1},"call_center":{"view":1,"edit":1},"network":{"view":1,"edit":1},"inventory":{"view":1,"edit":1},"reports":{"view":1,"edit":1},"logs":{"view":1,"edit":1},"plans":{"view":1,"edit":1},"settings":{"view":1,"edit":1},"admin_users":{"view":1,"edit":1},"import":{"view":1,"edit":1}}}',
 1),

('Branch Manager',
 'Manages all operations within their branch. Cannot access admin users or system settings.',
 '#0891b2', 'fa-user-tie',
 '{"cashdesk":1,"modules":{"dashboard":{"view":1,"edit":1},"customers":{"view":1,"edit":1},"financial":{"view":1,"edit":1},"tickets":{"view":1,"edit":1},"online":{"view":1,"edit":1},"fup":{"view":1,"edit":0},"call_center":{"view":1,"edit":1},"network":{"view":1,"edit":0},"inventory":{"view":1,"edit":1},"reports":{"view":1,"edit":0},"logs":{"view":1,"edit":0},"plans":{"view":1,"edit":0},"settings":{"view":0,"edit":0},"admin_users":{"view":0,"edit":0},"import":{"view":1,"edit":1}}}',
 1),

('Support Staff',
 'View customers and tickets. Can create and reply to tickets.',
 '#2563eb', 'fa-headset',
 '{"cashdesk":0,"modules":{"dashboard":{"view":1,"edit":0},"customers":{"view":1,"edit":0},"financial":{"view":0,"edit":0},"tickets":{"view":1,"edit":1},"online":{"view":1,"edit":0},"fup":{"view":0,"edit":0},"call_center":{"view":1,"edit":0},"network":{"view":0,"edit":0},"inventory":{"view":0,"edit":0},"reports":{"view":0,"edit":0},"logs":{"view":0,"edit":0},"plans":{"view":1,"edit":0},"settings":{"view":0,"edit":0},"admin_users":{"view":0,"edit":0},"import":{"view":0,"edit":0}}}',
 1),

('Billing Staff',
 'Handles payments, renewals and invoices. Cannot modify customer PPPoE settings.',
 '#16a34a', 'fa-credit-card',
 '{"cashdesk":1,"modules":{"dashboard":{"view":1,"edit":0},"customers":{"view":1,"edit":0},"financial":{"view":1,"edit":1},"tickets":{"view":1,"edit":0},"online":{"view":1,"edit":0},"fup":{"view":0,"edit":0},"call_center":{"view":0,"edit":0},"network":{"view":0,"edit":0},"inventory":{"view":0,"edit":0},"reports":{"view":1,"edit":0},"logs":{"view":0,"edit":0},"plans":{"view":1,"edit":0},"settings":{"view":0,"edit":0},"admin_users":{"view":0,"edit":0},"import":{"view":0,"edit":0}}}',
 1),

('Network Engineer',
 'Manages NAS, OLTs, splitters and fiber map. No access to financial or customer billing.',
 '#c2410c', 'fa-network-wired',
 '{"cashdesk":0,"modules":{"dashboard":{"view":1,"edit":0},"customers":{"view":1,"edit":0},"financial":{"view":0,"edit":0},"tickets":{"view":1,"edit":1},"online":{"view":1,"edit":1},"fup":{"view":1,"edit":1},"call_center":{"view":0,"edit":0},"network":{"view":1,"edit":1},"inventory":{"view":1,"edit":1},"reports":{"view":1,"edit":0},"logs":{"view":1,"edit":0},"plans":{"view":1,"edit":0},"settings":{"view":0,"edit":0},"admin_users":{"view":0,"edit":0},"import":{"view":0,"edit":0}}}',
 1),

('Read Only',
 'View-only access across all modules. Cannot add, edit or delete anything.',
 '#64748b', 'fa-eye',
 '{"cashdesk":0,"modules":{"dashboard":{"view":1,"edit":0},"customers":{"view":1,"edit":0},"financial":{"view":1,"edit":0},"tickets":{"view":1,"edit":0},"online":{"view":1,"edit":0},"fup":{"view":1,"edit":0},"call_center":{"view":1,"edit":0},"network":{"view":1,"edit":0},"inventory":{"view":1,"edit":0},"reports":{"view":1,"edit":0},"logs":{"view":1,"edit":0},"plans":{"view":1,"edit":0},"settings":{"view":0,"edit":0},"admin_users":{"view":0,"edit":0},"import":{"view":0,"edit":0}}}',
 1);

-- ── Step 4: Summary ───────────────────────────────────────────
SELECT
    id,
    name,
    IF(is_system, 'Yes', 'No') AS system_role,
    created_at
FROM admin_roles
ORDER BY id;

SELECT CONCAT('Migration complete. ', COUNT(*), ' role templates ready.') AS status
FROM admin_roles;
