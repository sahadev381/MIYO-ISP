-- ================================================================
-- CALL CENTER MIGRATION
--
-- tables_structure.sql does not contain the call-center tables, and no other
-- migration creates them. Without these, call_center/index.php dies with:
--   mysqli::query(): (42S02/1146): Table 'radius.call_logs' doesn't exist
--   PHP Fatal error: Call to a member function fetch_assoc() on false
--
-- Columns derived from the queries in:
--   call_center/index.php        (COUNT by call_time / follow_up_date)
--   call_center/profile.php      (INSERT/DELETE/SELECT)
--   call_center/get_inbound_call.php  (SELECT ... status='ringing')
--   call_center/ami_listener.php (INSERT sip_ext, caller_number, status)
--
-- Idempotent: uses CREATE TABLE IF NOT EXISTS.
-- Run: mysql -u radius -p radius < call_center_migration.sql
-- ================================================================

USE radius;

/* Outbound / manual call log */
CREATE TABLE IF NOT EXISTS `call_logs` (
    `id`                  int NOT NULL AUTO_INCREMENT,
    `customer_username`   varchar(64) NOT NULL,
    `agent`               varchar(64) DEFAULT NULL,
    `call_time`           datetime DEFAULT NULL,
    `call_status`         varchar(32) DEFAULT NULL,
    `notes`               text,
    `follow_up_date`      date DEFAULT NULL,
    `call_reason`         varchar(255) DEFAULT NULL,
    `resolution`          text,
    `technician_required` tinyint(1) NOT NULL DEFAULT 0,
    `next_action`         varchar(255) DEFAULT NULL,
    `created_at`          timestamp NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_call_time` (`call_time`),
    KEY `idx_follow_up` (`follow_up_date`),
    KEY `idx_customer` (`customer_username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

/* Inbound ring events pushed by the Asterisk AMI listener */
CREATE TABLE IF NOT EXISTS `inbound_call_events` (
    `id`                int NOT NULL AUTO_INCREMENT,
    `sip_ext`           varchar(20) DEFAULT NULL,
    `caller_number`     varchar(32) DEFAULT NULL,
    `customer_username` varchar(64) DEFAULT NULL,
    `status`            varchar(16) NOT NULL DEFAULT 'ringing',
    `created_at`        timestamp NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_status_id` (`status`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SELECT 'Call center migration complete.' AS status;
