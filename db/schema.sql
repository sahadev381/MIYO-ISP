-- ============================================================
-- ISP System — database schema (structure only, no customer data)
-- Generated: 2026-11-07 17:16:56 | Tables: 56
-- MySQL 8.0 / utf8mb4
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

-- --- activity_log ---
DROP TABLE IF EXISTS `activity_log`;
CREATE TABLE `activity_log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int DEFAULT NULL,
  `username` varchar(100) DEFAULT NULL,
  `action` varchar(255) DEFAULT NULL,
  `description` text,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- activity_logs ---
DROP TABLE IF EXISTS `activity_logs`;
CREATE TABLE `activity_logs` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `user_id` int DEFAULT NULL,
  `username` varchar(100) DEFAULT NULL,
  `module` varchar(100) DEFAULT NULL,
  `action` varchar(50) DEFAULT NULL,
  `record_id` varchar(100) DEFAULT NULL,
  `description` text,
  `old_data` json DEFAULT NULL,
  `new_data` json DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_activity_user` (`user_id`),
  KEY `idx_activity_module` (`module`),
  KEY `idx_activity_date` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- admin_balance_log ---
DROP TABLE IF EXISTS `admin_balance_log`;
CREATE TABLE `admin_balance_log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `admin_id` int NOT NULL,
  `admin_username` varchar(100) NOT NULL,
  `type` enum('deposit','cashback','renewal','adjustment') NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `balance_before` decimal(12,2) NOT NULL,
  `balance_after` decimal(12,2) NOT NULL,
  `ref_id` int DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_by` varchar(100) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin` (`admin_id`,`id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- admin_roles ---
DROP TABLE IF EXISTS `admin_roles`;
CREATE TABLE `admin_roles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(80) NOT NULL,
  `description` varchar(255) DEFAULT '',
  `color` varchar(10) DEFAULT '#3b82f6',
  `icon` varchar(50) DEFAULT 'fa-user-gear',
  `base_role` varchar(20) NOT NULL DEFAULT 'support',
  `permissions` text NOT NULL,
  `is_system` tinyint(1) DEFAULT '0',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- admins ---
DROP TABLE IF EXISTS `admins`;
CREATE TABLE `admins` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(50) DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL,
  `role` enum('superadmin','manager','support') DEFAULT 'support',
  `permissions` text,
  `branch_id` int DEFAULT NULL,
  `balance` bigint DEFAULT '0',
  `call_center_enabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=this admin can use the call center / softphone',
  `sip_ext` varchar(20) DEFAULT NULL COMMENT 'SIP extension assigned to this admin (call center)',
  `role_id` int DEFAULT NULL COMMENT 'FK to admin_roles.id',
  `column_settings` text,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- api_keys ---
DROP TABLE IF EXISTS `api_keys`;
CREATE TABLE `api_keys` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `key_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `allowed_ips` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `hits` bigint unsigned NOT NULL DEFAULT '0',
  `remarks` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `status` tinyint NOT NULL DEFAULT '1',
  `created_by` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_key_hash` (`key_hash`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- auth_logs ---
DROP TABLE IF EXISTS `auth_logs`;
CREATE TABLE `auth_logs` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `user_id` int DEFAULT NULL,
  `username` varchar(100) DEFAULT NULL,
  `event` varchar(50) DEFAULT NULL,
  `status` varchar(20) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `device` text,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- branches ---
DROP TABLE IF EXISTS `branches`;
CREATE TABLE `branches` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `code` varchar(20) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `address` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- call_logs ---
DROP TABLE IF EXISTS `call_logs`;
CREATE TABLE `call_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `customer_username` varchar(64) NOT NULL,
  `agent` varchar(64) DEFAULT NULL,
  `call_time` datetime DEFAULT NULL,
  `call_status` varchar(32) DEFAULT NULL,
  `notes` text,
  `follow_up_date` date DEFAULT NULL,
  `call_reason` varchar(255) DEFAULT NULL,
  `resolution` text,
  `technician_required` tinyint(1) NOT NULL DEFAULT '0',
  `next_action` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_call_time` (`call_time`),
  KEY `idx_follow_up` (`follow_up_date`),
  KEY `idx_customer` (`customer_username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- cpe_devices ---
DROP TABLE IF EXISTS `cpe_devices`;
CREATE TABLE `cpe_devices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL,
  `serial_number` varchar(64) DEFAULT NULL,
  `product_class` varchar(64) DEFAULT NULL,
  `device_id` text NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- customer_types ---
DROP TABLE IF EXISTS `customer_types`;
CREATE TABLE `customer_types` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `color` varchar(7) COLLATE utf8mb4_unicode_ci DEFAULT '#2563eb',
  `status` enum('active','inactive') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'active',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_customer_type_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- customers ---
DROP TABLE IF EXISTS `customers`;
CREATE TABLE `customers` (
  `username` varchar(64) NOT NULL,
  `password` varchar(64) DEFAULT NULL,
  `plan_id` int DEFAULT NULL,
  `expiry` date DEFAULT NULL,
  `status` varchar(10) DEFAULT NULL,
  `wallet` decimal(10,2) DEFAULT '0.00',
  `full_name` varchar(100) DEFAULT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `address` text,
  `email` varchar(100) DEFAULT NULL,
  `id` int NOT NULL AUTO_INCREMENT,
  `user_code` bigint unsigned DEFAULT NULL,
  `branch_id` int NOT NULL,
  `customer_type_id` int DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `mac` varchar(17) DEFAULT NULL,
  `tr069_device_id` varchar(255) DEFAULT NULL,
  `onu_serial` varchar(100) DEFAULT NULL,
  `wifi_ssid` varchar(100) DEFAULT NULL,
  `wifi_password` varchar(100) DEFAULT NULL,
  `vlan` int DEFAULT '0',
  `blocked` tinyint(1) DEFAULT '0',
  `splitter_id` int DEFAULT NULL,
  `latitude` varchar(50) DEFAULT NULL,
  `longitude` varchar(50) DEFAULT NULL,
  `rx_power` float DEFAULT NULL,
  `tx_power` float DEFAULT NULL,
  `onu_status` enum('online','offline','alarm') DEFAULT 'offline',
  `last_seen` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `detected_frame` varchar(10) DEFAULT NULL,
  `detected_slot` varchar(10) DEFAULT NULL,
  `detected_pon` varchar(10) DEFAULT NULL,
  `optical_power` decimal(5,2) DEFAULT '0.00',
  `olt` varchar(100) DEFAULT NULL,
  `olt_port` int DEFAULT '0',
  `master_box` varchar(100) DEFAULT NULL,
  `db_box` varchar(100) DEFAULT NULL,
  `db_port` int DEFAULT '0',
  `mac_address` varchar(50) DEFAULT NULL,
  `mac_lock` tinyint(1) DEFAULT '1',
  `simultaneous_use` int DEFAULT '1',
  `onu_mac` varchar(50) DEFAULT NULL,
  `notes` text COMMENT 'Admin notes about this customer',
  `portal_enabled` tinyint(1) DEFAULT '1' COMMENT '1=can login to customer portal, 0=disabled',
  `portal_password` varchar(255) DEFAULT NULL COMMENT 'Separate hashed password for customer portal login',
  `grace_used` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=grace given this cycle',
  `grace_days_given` int NOT NULL DEFAULT '0' COMMENT 'Days given — deducted on next renew',
  `grace_given_at` datetime DEFAULT NULL COMMENT 'When grace was given',
  `grace_expiry_before` date DEFAULT NULL COMMENT 'Expiry before grace was added',
  `on_hold` tinyint(1) DEFAULT '0' COMMENT '1=account on hold',
  `hold_date` date DEFAULT NULL COMMENT 'Date hold was applied',
  `hold_expiry_snapshot` date DEFAULT NULL COMMENT 'Expiry date at time of hold',
  `connection_type` enum('pppoe','static') DEFAULT 'pppoe',
  `static_ip` varchar(45) DEFAULT NULL,
  `router_nas_id` int DEFAULT NULL,
  `mac_lock_rearm_id` bigint DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_customers_username` (`username`),
  KEY `idx_customers_user_code` (`user_code`),
  KEY `idx_customer_type` (`customer_type_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- data_usage ---
DROP TABLE IF EXISTS `data_usage`;
CREATE TABLE `data_usage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `used_quota` bigint DEFAULT '0',
  `fup_reset` tinyint(1) DEFAULT '0',
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- fiber_cables ---
DROP TABLE IF EXISTS `fiber_cables`;
CREATE TABLE `fiber_cables` (
  `id` int NOT NULL AUTO_INCREMENT,
  `from_type` varchar(20) DEFAULT NULL,
  `from_id` int DEFAULT NULL,
  `to_type` varchar(20) DEFAULT NULL,
  `to_id` int DEFAULT NULL,
  `path` text,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- fiber_lines ---
DROP TABLE IF EXISTS `fiber_lines`;
CREATE TABLE `fiber_lines` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(100) DEFAULT NULL,
  `coordinates` text,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- fiber_links ---
DROP TABLE IF EXISTS `fiber_links`;
CREATE TABLE `fiber_links` (
  `id` int NOT NULL AUTO_INCREMENT,
  `source_type` enum('OLT','Switch') NOT NULL,
  `source_id` int NOT NULL,
  `source_port` varchar(20) DEFAULT NULL,
  `dest_type` enum('OLT','Switch') NOT NULL,
  `dest_id` int NOT NULL,
  `dest_port` varchar(20) DEFAULT NULL,
  `coordinates` longtext,
  `status` enum('active','planned','faulty') DEFAULT 'planned',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- fiber_routes ---
DROP TABLE IF EXISTS `fiber_routes`;
CREATE TABLE `fiber_routes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(100) DEFAULT NULL,
  `route_type` enum('CORE','DISTRIBUTION','DROP') DEFAULT 'CORE',
  `path_data` longtext NOT NULL,
  `color` varchar(20) DEFAULT '#3b82f6',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `calculated_length_m` float DEFAULT NULL,
  `predicted_loss_db` float DEFAULT NULL,
  `total_cores` int DEFAULT '4',
  `used_cores` int DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- ftth_nodes ---
DROP TABLE IF EXISTS `ftth_nodes`;
CREATE TABLE `ftth_nodes` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `type` enum('OLT','POLE','MASTER_BOX','DB_BOX','ENCLOSURE','JOINT') NOT NULL,
  `lat` decimal(10,8) NOT NULL,
  `lng` decimal(11,8) NOT NULL,
  `parent_type` enum('OLT','MASTER_BOX') DEFAULT 'OLT',
  `parent_id` int DEFAULT NULL,
  `status` enum('active','inactive') DEFAULT 'active',
  `capacity` int DEFAULT NULL,
  `metadata` text,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- inbound_call_events ---
DROP TABLE IF EXISTS `inbound_call_events`;
CREATE TABLE `inbound_call_events` (
  `id` int NOT NULL AUTO_INCREMENT,
  `sip_ext` varchar(20) DEFAULT NULL,
  `caller_number` varchar(32) DEFAULT NULL,
  `customer_username` varchar(64) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'ringing',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status_id` (`status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- inventory_items ---
DROP TABLE IF EXISTS `inventory_items`;
CREATE TABLE `inventory_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `item_name` varchar(100) NOT NULL,
  `brand` varchar(50) DEFAULT NULL,
  `serial_number` varchar(100) DEFAULT NULL,
  `mac_address` varchar(50) DEFAULT NULL,
  `status` enum('in_stock','issued','faulty','retired') DEFAULT 'in_stock',
  `issued_to_user` varchar(64) DEFAULT NULL,
  `issued_to_staff` int DEFAULT NULL,
  `product_id` int DEFAULT NULL,
  `purchase_date` date DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `serial_number` (`serial_number`),
  UNIQUE KEY `mac_address` (`mac_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- inventory_products ---
DROP TABLE IF EXISTS `inventory_products`;
CREATE TABLE `inventory_products` (
  `id` int NOT NULL AUTO_INCREMENT,
  `category` varchar(100) NOT NULL DEFAULT '',
  `name` varchar(150) NOT NULL,
  `brand` varchar(100) NOT NULL DEFAULT '',
  `model` varchar(100) NOT NULL DEFAULT '',
  `cost_price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `sale_price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `unit` varchar(20) NOT NULL DEFAULT 'pcs',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- invoice_items ---
DROP TABLE IF EXISTS `invoice_items`;
CREATE TABLE `invoice_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `invoice_id` int NOT NULL,
  `item_id` int NOT NULL,
  `item_name` varchar(100) NOT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  KEY `invoice_id` (`invoice_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- invoices ---
DROP TABLE IF EXISTS `invoices`;
CREATE TABLE `invoices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) DEFAULT NULL,
  `plan_name` varchar(255) DEFAULT NULL,
  `plan_id` int NOT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `months` int DEFAULT '1',
  `expiry_date` date DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `status` enum('paid','unpaid','credit') NOT NULL DEFAULT 'paid',
  `admin` varchar(64) DEFAULT 'admin',
  `payment_method` varchar(20) DEFAULT 'cash',
  `discount_type` enum('none','fixed','percent') NOT NULL DEFAULT 'none',
  `discount_value` decimal(10,2) DEFAULT '0.00',
  `installation_charge` decimal(10,2) DEFAULT '0.00',
  `device_charge` decimal(10,2) DEFAULT '0.00',
  `final_amount` decimal(10,2) DEFAULT '0.00',
  `txn_id` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- ip_pools ---
DROP TABLE IF EXISTS `ip_pools`;
CREATE TABLE `ip_pools` (
  `id` int NOT NULL AUTO_INCREMENT,
  `pool_name` varchar(100) NOT NULL,
  `start_ip` varchar(45) NOT NULL,
  `end_ip` varchar(45) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pool_name` (`pool_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- login_attempts ---
DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(100) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `status` enum('success','failed','blocked') DEFAULT NULL,
  `attempt_time` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- nas ---
DROP TABLE IF EXISTS `nas`;
CREATE TABLE `nas` (
  `id` int NOT NULL AUTO_INCREMENT,
  `nasname` varchar(128) NOT NULL,
  `shortname` varchar(32) DEFAULT NULL,
  `wan_interface` varchar(64) DEFAULT NULL,
  `type` varchar(30) DEFAULT 'mikrotik',
  `secret` varchar(60) NOT NULL,
  `server` varchar(64) DEFAULT NULL,
  `ports` int DEFAULT '1812',
  `ip_address` varchar(50) DEFAULT NULL,
  `api_user` varchar(50) DEFAULT NULL,
  `api_pass` varchar(50) DEFAULT NULL,
  `api_port` int DEFAULT '8728',
  `status` tinyint DEFAULT '1',
  `snmp_community` varchar(100) DEFAULT NULL,
  `snmp_version` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- network_faults ---
DROP TABLE IF EXISTS `network_faults`;
CREATE TABLE `network_faults` (
  `id` int NOT NULL AUTO_INCREMENT,
  `fault_type` varchar(50) DEFAULT NULL,
  `predicted_lat` decimal(10,7) DEFAULT NULL,
  `predicted_lng` decimal(10,7) DEFAULT NULL,
  `severity` varchar(20) DEFAULT NULL,
  `description` text,
  `is_resolved` tinyint DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- notification_log ---
DROP TABLE IF EXISTS `notification_log`;
CREATE TABLE `notification_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int DEFAULT NULL,
  `username` varchar(64) DEFAULT NULL,
  `event` varchar(32) NOT NULL DEFAULT '',
  `channel` enum('email','sms') NOT NULL DEFAULT 'email',
  `recipient` varchar(190) NOT NULL DEFAULT '',
  `subject` varchar(255) DEFAULT NULL,
  `body` text,
  `status` enum('sent','failed','skipped','dry') NOT NULL DEFAULT 'sent',
  `detail` varchar(500) DEFAULT NULL,
  `period_key` varchar(64) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_once` (`username`,`event`,`channel`,`period_key`),
  KEY `idx_created` (`created_at`),
  KEY `idx_event` (`event`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- olt_ports ---
DROP TABLE IF EXISTS `olt_ports`;
CREATE TABLE `olt_ports` (
  `id` int NOT NULL AUTO_INCREMENT,
  `olt_id` int NOT NULL,
  `pon_port` varchar(20) DEFAULT NULL,
  `status` enum('active','inactive','faulty') DEFAULT 'inactive',
  PRIMARY KEY (`id`),
  KEY `olt_id` (`olt_id`),
  CONSTRAINT `olt_ports_ibfk_1` FOREIGN KEY (`olt_id`) REFERENCES `olts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- olts ---
DROP TABLE IF EXISTS `olts`;
CREATE TABLE `olts` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(50) DEFAULT NULL,
  `ip` varchar(20) DEFAULT NULL,
  `latitude` varchar(50) DEFAULT NULL,
  `longitude` varchar(50) DEFAULT NULL,
  `brand` enum('Huawei','VSOL','PhyHome','BDCOM','Other') DEFAULT 'Huawei',
  `snmp_community` varchar(50) DEFAULT 'public',
  `snmp_version` enum('v1','v2c','v3') DEFAULT 'v2c',
  `snmp_user` varchar(50) DEFAULT NULL,
  `snmp_auth_pass` varchar(50) DEFAULT NULL,
  `snmp_priv_pass` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- payments_log ---
DROP TABLE IF EXISTS `payments_log`;
CREATE TABLE `payments_log` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) DEFAULT NULL,
  `invoice_id` int DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `method` varchar(20) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `plan_id` int NOT NULL,
  `months` int NOT NULL,
  `admin_id` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- plan_item_prices ---
DROP TABLE IF EXISTS `plan_item_prices`;
CREATE TABLE `plan_item_prices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `item_id` int NOT NULL,
  `plan_id` int NOT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  UNIQUE KEY `item_plan` (`item_id`,`plan_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- plan_items ---
DROP TABLE IF EXISTS `plan_items`;
CREATE TABLE `plan_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `category` varchar(50) DEFAULT 'General',
  `status` enum('active','inactive') DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- plans ---
DROP TABLE IF EXISTS `plans`;
CREATE TABLE `plans` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(50) DEFAULT NULL,
  `speed` varchar(50) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT NULL,
  `validity` int DEFAULT NULL,
  `fup1_limit` int DEFAULT '0',
  `fup1_speed` varchar(20) DEFAULT NULL,
  `fup2_limit` int DEFAULT '0',
  `fup2_speed` varchar(20) DEFAULT NULL,
  `fup3_limit` int DEFAULT '0',
  `fup3_speed` varchar(20) DEFAULT NULL,
  `fup4_speed` varchar(20) DEFAULT NULL,
  `data_limit` bigint DEFAULT '0',
  `price_1m` decimal(10,2) DEFAULT NULL,
  `price_3m` decimal(10,2) DEFAULT NULL,
  `price_6m` decimal(10,2) DEFAULT NULL,
  `price_12m` decimal(10,2) DEFAULT NULL,
  `fup_reset` enum('daily','weekly','monthly') DEFAULT 'monthly',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- port_assignments ---
DROP TABLE IF EXISTS `port_assignments`;
CREATE TABLE `port_assignments` (
  `id` int NOT NULL AUTO_INCREMENT,
  `node_id` int NOT NULL,
  `port_number` int NOT NULL,
  `customer_username` varchar(64) DEFAULT NULL,
  `status` enum('empty','occupied','faulty') DEFAULT 'empty',
  `linked_node_id` int DEFAULT NULL,
  `in_color` varchar(20) DEFAULT NULL,
  `out_color` varchar(20) DEFAULT NULL,
  `port_name` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `node_id` (`node_id`),
  CONSTRAINT `port_assignments_ibfk_1` FOREIGN KEY (`node_id`) REFERENCES `ftth_nodes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radacct ---
DROP TABLE IF EXISTS `radacct`;
CREATE TABLE `radacct` (
  `radacctid` bigint NOT NULL AUTO_INCREMENT,
  `acctsessionid` varchar(64) NOT NULL DEFAULT '',
  `acctuniqueid` varchar(32) NOT NULL DEFAULT '',
  `username` varchar(64) NOT NULL DEFAULT '',
  `realm` varchar(64) DEFAULT '',
  `nasipaddress` varchar(15) NOT NULL DEFAULT '',
  `nasportid` varchar(32) DEFAULT NULL,
  `nasporttype` varchar(32) DEFAULT NULL,
  `acctstarttime` datetime DEFAULT NULL,
  `acctupdatetime` datetime DEFAULT NULL,
  `acctstoptime` datetime DEFAULT NULL,
  `acctinterval` int DEFAULT NULL,
  `acctsessiontime` int unsigned DEFAULT NULL,
  `acctauthentic` varchar(32) DEFAULT NULL,
  `connectinfo_start` varchar(128) DEFAULT NULL,
  `connectinfo_stop` varchar(128) DEFAULT NULL,
  `acctinputoctets` bigint DEFAULT NULL,
  `acctoutputoctets` bigint DEFAULT NULL,
  `calledstationid` varchar(50) NOT NULL DEFAULT '',
  `callingstationid` varchar(50) NOT NULL DEFAULT '',
  `acctterminatecause` varchar(32) NOT NULL DEFAULT '',
  `servicetype` varchar(32) DEFAULT NULL,
  `framedprotocol` varchar(32) DEFAULT NULL,
  `framedipaddress` varchar(15) NOT NULL DEFAULT '',
  `framedipv6address` varchar(45) NOT NULL DEFAULT '',
  `framedipv6prefix` varchar(45) NOT NULL DEFAULT '',
  `framedinterfaceid` varchar(44) NOT NULL DEFAULT '',
  `delegatedipv6prefix` varchar(45) NOT NULL DEFAULT '',
  `class` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`radacctid`),
  UNIQUE KEY `acctuniqueid` (`acctuniqueid`),
  KEY `username` (`username`),
  KEY `framedipaddress` (`framedipaddress`),
  KEY `framedipv6address` (`framedipv6address`),
  KEY `framedipv6prefix` (`framedipv6prefix`),
  KEY `framedinterfaceid` (`framedinterfaceid`),
  KEY `delegatedipv6prefix` (`delegatedipv6prefix`),
  KEY `acctsessionid` (`acctsessionid`),
  KEY `acctsessiontime` (`acctsessiontime`),
  KEY `acctstarttime` (`acctstarttime`),
  KEY `acctinterval` (`acctinterval`),
  KEY `acctstoptime` (`acctstoptime`),
  KEY `nasipaddress` (`nasipaddress`),
  KEY `class` (`class`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radcheck ---
DROP TABLE IF EXISTS `radcheck`;
CREATE TABLE `radcheck` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL DEFAULT '',
  `attribute` varchar(64) NOT NULL DEFAULT '',
  `op` char(2) NOT NULL DEFAULT '==',
  `value` varchar(253) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `username` (`username`(32))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radgroupcheck ---
DROP TABLE IF EXISTS `radgroupcheck`;
CREATE TABLE `radgroupcheck` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `groupname` varchar(64) NOT NULL DEFAULT '',
  `attribute` varchar(64) NOT NULL DEFAULT '',
  `op` char(2) NOT NULL DEFAULT '==',
  `value` varchar(253) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `groupname` (`groupname`(32))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radgroupreply ---
DROP TABLE IF EXISTS `radgroupreply`;
CREATE TABLE `radgroupreply` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `groupname` varchar(64) NOT NULL DEFAULT '',
  `attribute` varchar(64) NOT NULL DEFAULT '',
  `op` char(2) NOT NULL DEFAULT '=',
  `value` varchar(253) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `groupname` (`groupname`(32))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radpostauth ---
DROP TABLE IF EXISTS `radpostauth`;
CREATE TABLE `radpostauth` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL DEFAULT '',
  `pass` varchar(64) NOT NULL DEFAULT '',
  `reply` varchar(32) NOT NULL DEFAULT '',
  `authdate` timestamp(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `class` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `username` (`username`),
  KEY `class` (`class`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radreply ---
DROP TABLE IF EXISTS `radreply`;
CREATE TABLE `radreply` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL DEFAULT '',
  `attribute` varchar(64) NOT NULL DEFAULT '',
  `op` char(2) NOT NULL DEFAULT '=',
  `value` varchar(253) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `username` (`username`(32))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- radusergroup ---
DROP TABLE IF EXISTS `radusergroup`;
CREATE TABLE `radusergroup` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL DEFAULT '',
  `groupname` varchar(64) NOT NULL DEFAULT '',
  `priority` int NOT NULL DEFAULT '1',
  PRIMARY KEY (`id`),
  KEY `username` (`username`(32))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- recharge ---
DROP TABLE IF EXISTS `recharge`;
CREATE TABLE `recharge` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `months` int DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- snmp_oids ---
DROP TABLE IF EXISTS `snmp_oids`;
CREATE TABLE `snmp_oids` (
  `id` int NOT NULL AUTO_INCREMENT,
  `device_type` enum('OLT','Switch') NOT NULL,
  `brand` varchar(50) NOT NULL,
  `description` varchar(100) DEFAULT NULL,
  `oid` text NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- splitters ---
DROP TABLE IF EXISTS `splitters`;
CREATE TABLE `splitters` (
  `id` int NOT NULL AUTO_INCREMENT,
  `olt_id` int DEFAULT NULL,
  `name` varchar(50) DEFAULT NULL,
  `latitude` varchar(50) DEFAULT NULL,
  `longitude` varchar(50) DEFAULT NULL,
  `ratio` varchar(10) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_splitters_olt` (`olt_id`),
  CONSTRAINT `fk_splitters_olt` FOREIGN KEY (`olt_id`) REFERENCES `olts` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- static_online_cache ---
DROP TABLE IF EXISTS `static_online_cache`;
CREATE TABLE `static_online_cache` (
  `username` varchar(64) NOT NULL,
  `static_ip` varchar(45) DEFAULT NULL,
  `last_seen` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- switches ---
DROP TABLE IF EXISTS `switches`;
CREATE TABLE `switches` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(50) DEFAULT NULL,
  `ip` varchar(20) DEFAULT NULL,
  `latitude` decimal(10,6) DEFAULT NULL,
  `longitude` decimal(10,6) DEFAULT NULL,
  `brand` enum('Cisco','Huawei','VSOL','FiberHome','BDCOM') DEFAULT 'Cisco',
  `snmp_community` varchar(50) DEFAULT 'public',
  `snmp_version` enum('v1','v2c','v3') DEFAULT 'v2c',
  `snmp_user` varchar(50) DEFAULT NULL,
  `snmp_auth_pass` varchar(50) DEFAULT NULL,
  `snmp_priv_pass` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- system_config ---
DROP TABLE IF EXISTS `system_config`;
CREATE TABLE `system_config` (
  `id` int NOT NULL AUTO_INCREMENT,
  `logo` varchar(255) DEFAULT NULL,
  `icon` varchar(255) DEFAULT NULL,
  `theme` varchar(50) DEFAULT 'Theme 1',
  `login_timeout` int DEFAULT '30',
  `config_key` varchar(50) DEFAULT NULL,
  `config_value` text NOT NULL,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_config_key` (`config_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- system_logs ---
DROP TABLE IF EXISTS `system_logs`;
CREATE TABLE `system_logs` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `level` varchar(20) DEFAULT NULL,
  `service` varchar(100) DEFAULT NULL,
  `message` text,
  `context` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- system_settings ---
DROP TABLE IF EXISTS `system_settings`;
CREATE TABLE `system_settings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(100) DEFAULT NULL,
  `setting_value` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- ticket_replies ---
DROP TABLE IF EXISTS `ticket_replies`;
CREATE TABLE `ticket_replies` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ticket_id` int NOT NULL,
  `sender` enum('Customer','Admin') NOT NULL,
  `message` text NOT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- ticket_subjects ---
DROP TABLE IF EXISTS `ticket_subjects`;
CREATE TABLE `ticket_subjects` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `default_priority` enum('Low','Medium','High') NOT NULL DEFAULT 'Medium',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `sort_order` int NOT NULL DEFAULT '0',
  `branch_id` int DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `scope_key` int GENERATED ALWAYS AS (coalesce(`branch_id`,0)) STORED,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_tsub_scope_name` (`scope_key`,`name`),
  KEY `idx_tsub_scope` (`branch_id`,`is_active`,`sort_order`),
  KEY `idx_tsub_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- tickets ---
DROP TABLE IF EXISTS `tickets`;
CREATE TABLE `tickets` (
  `id` int NOT NULL AUTO_INCREMENT,
  `customer_id` int NOT NULL,
  `subject` varchar(255) NOT NULL,
  `message` text NOT NULL,
  `priority` enum('Low','Medium','High') DEFAULT 'Medium',
  `status` enum('Open','In Progress','Closed') DEFAULT 'Open',
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `branch_id` int NOT NULL,
  `subject_id` int DEFAULT NULL,
  `assigned_to` int DEFAULT NULL,
  `assigned_by` int DEFAULT NULL,
  `assigned_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_tickets_assigned_to` (`assigned_to`),
  KEY `idx_tickets_subject_id` (`subject_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- usage_logs ---
DROP TABLE IF EXISTS `usage_logs`;
CREATE TABLE `usage_logs` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) DEFAULT NULL,
  `date` datetime DEFAULT NULL,
  `usage_mb` float DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- user_usage ---
DROP TABLE IF EXISTS `user_usage`;
CREATE TABLE `user_usage` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(50) DEFAULT NULL,
  `usage_gb` float DEFAULT '0',
  `current_speed` varchar(20) DEFAULT NULL,
  `last_update` datetime DEFAULT NULL,
  `usage_bytes` bigint DEFAULT '0',
  `last_reset` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- --- wallet_transactions ---
DROP TABLE IF EXISTS `wallet_transactions`;
CREATE TABLE `wallet_transactions` (
  `id` int NOT NULL AUTO_INCREMENT,
  `username` varchar(64) DEFAULT NULL,
  `amount` decimal(10,2) DEFAULT NULL,
  `gateway` varchar(20) DEFAULT NULL,
  `status` varchar(20) DEFAULT NULL,
  `txn_id` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- Table structure for table password_reset_tokens (customer portal password reset)
CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id int NOT NULL AUTO_INCREMENT,
  customer_id int NOT NULL,
  	oken_hash varchar(64) NOT NULL,
  expires_at datetime NOT NULL,
  used tinyint(1) NOT NULL DEFAULT 0,
  created_at timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_token_hash (	oken_hash),
  KEY idx_customer (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;


-- 2FA columns (added for TOTP support)
ALTER TABLE dmins ADD COLUMN IF NOT EXISTS 	otp_secret VARCHAR(64) NULL, ADD COLUMN IF NOT EXISTS 	otp_enabled TINYINT(1) NOT NULL DEFAULT 0;

