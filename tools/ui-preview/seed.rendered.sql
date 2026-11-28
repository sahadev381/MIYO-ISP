-- ============================================================
-- ISP System — clean seed data (NO customers, NO credentials)
-- Placeholder tokens are SQL-escaped and substituted by install.sh
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Default superadmin (change the password after first login)
INSERT INTO `admins` (`id`,`username`,`password`,`role`,`permissions`,`branch_id`,`balance`,`call_center_enabled`,`sip_ext`,`role_id`,`column_settings`) VALUES
(1, 'admin', '$2y$12$s6X0uYkBZ3pToeEE2b6mG.PL8Epb6aNcIqE0du2q13YzRuCj2WcKO', 'superadmin', NULL, NULL, 0, 0, NULL, NULL, NULL);

-- Global settings
INSERT INTO `system_settings` (`setting_key`,`setting_value`) VALUES ('max_login_attempts','5');
INSERT INTO `system_settings` (`setting_key`,`setting_value`) VALUES ('lockout_duration','15');
INSERT INTO `system_settings` (`setting_key`,`setting_value`) VALUES ('site_name','Local Test ISP');
INSERT INTO `system_settings` (`setting_key`,`setting_value`) VALUES ('currency','Rs');
INSERT INTO `system_settings` (`setting_key`,`setting_value`) VALUES ('timezone','Asia/Kathmandu');

-- Master data: admin_roles
INSERT INTO `admin_roles` (`id`,`name`,`description`,`color`,`icon`,`base_role`,`permissions`,`is_system`) VALUES ('1','Super Admin','Full access to everything — no restrictions.','#6d28d9','fa-crown','superadmin','{\"cashdesk\":1,\"modules\":{\"dashboard\":{\"view\":1,\"edit\":1},\"customers\":{\"view\":1,\"edit\":1},\"financial\":{\"view\":1,\"edit\":1},\"tickets\":{\"view\":1,\"edit\":1},\"online\":{\"view\":1,\"edit\":1},\"fup\":{\"view\":1,\"edit\":1},\"call_center\":{\"view\":1,\"edit\":1},\"network\":{\"view\":1,\"edit\":1},\"inventory\":{\"view\":1,\"edit\":1},\"reports\":{\"view\":1,\"edit\":1},\"logs\":{\"view\":1,\"edit\":1},\"plans\":{\"view\":1,\"edit\":1},\"settings\":{\"view\":1,\"edit\":1},\"admin_users\":{\"view\":1,\"edit\":1},\"import\":{\"view\":1,\"edit\":1}}}','1');
INSERT INTO `admin_roles` (`id`,`name`,`description`,`color`,`icon`,`base_role`,`permissions`,`is_system`) VALUES ('2','Branch Manager','Manages all operations within their branch. Cannot access admin users or system settings.','#0891b2','fa-user-tie','manager','{\"cashdesk\":1,\"modules\":{\"dashboard\":{\"view\":1,\"edit\":1},\"customers\":{\"view\":1,\"edit\":1},\"financial\":{\"view\":1,\"edit\":1},\"tickets\":{\"view\":1,\"edit\":1},\"online\":{\"view\":1,\"edit\":1},\"fup\":{\"view\":1,\"edit\":0},\"call_center\":{\"view\":1,\"edit\":1},\"network\":{\"view\":1,\"edit\":0},\"inventory\":{\"view\":1,\"edit\":1},\"reports\":{\"view\":1,\"edit\":0},\"logs\":{\"view\":1,\"edit\":0},\"plans\":{\"view\":1,\"edit\":0},\"settings\":{\"view\":0,\"edit\":0},\"admin_users\":{\"view\":0,\"edit\":0},\"import\":{\"view\":1,\"edit\":1}}}','1');
INSERT INTO `admin_roles` (`id`,`name`,`description`,`color`,`icon`,`base_role`,`permissions`,`is_system`) VALUES ('3','Support Staff','View customers and tickets. Can create and reply to tickets.','#2563eb','fa-headset','support','{\"cashdesk\":0,\"modules\":{\"dashboard\":{\"view\":1,\"edit\":0},\"customers\":{\"view\":1,\"edit\":0},\"financial\":{\"view\":0,\"edit\":0},\"tickets\":{\"view\":1,\"edit\":1},\"online\":{\"view\":1,\"edit\":0},\"fup\":{\"view\":0,\"edit\":0},\"call_center\":{\"view\":1,\"edit\":0},\"network\":{\"view\":0,\"edit\":0},\"inventory\":{\"view\":0,\"edit\":0},\"reports\":{\"view\":0,\"edit\":0},\"logs\":{\"view\":0,\"edit\":0},\"plans\":{\"view\":1,\"edit\":0},\"settings\":{\"view\":0,\"edit\":0},\"admin_users\":{\"view\":0,\"edit\":0},\"import\":{\"view\":0,\"edit\":0}}}','1');
INSERT INTO `admin_roles` (`id`,`name`,`description`,`color`,`icon`,`base_role`,`permissions`,`is_system`) VALUES ('4','Billing Staff','Handles payments, renewals and invoices. Cannot modify customer PPPoE settings.','#16a34a','fa-credit-card','support','{\"cashdesk\":1,\"modules\":{\"dashboard\":{\"view\":1},\"customers\":{\"view\":1,\"add\":0,\"edit\":0,\"delete\":0,\"export\":0},\"customer_types\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"import\":{\"view\":0,\"add\":0},\"bulk_edit\":{\"view\":0,\"edit\":0},\"financial\":{\"view\":1},\"finance_invoices\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"finance_collection\":{\"view\":0,\"add\":0},\"finance_balances\":{\"view\":0,\"edit\":0},\"cashdesk\":{\"view\":1},\"tickets\":{\"view\":1,\"add\":0,\"edit\":0,\"delete\":0},\"online\":{\"view\":1,\"delete\":0},\"fup\":{\"view\":0,\"edit\":0},\"call_center\":{\"view\":0,\"add\":0,\"edit\":0},\"nas\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"olt\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"splitters\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"map\":{\"view\":0,\"add\":0,\"edit\":0},\"ip_management\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"tr069\":{\"view\":0,\"edit\":0},\"inventory\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"reports\":{\"view\":1,\"export\":0},\"logs\":{\"view\":0},\"plans\":{\"view\":1,\"add\":0,\"edit\":0,\"delete\":0},\"plan_items\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"admin_users\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"roles\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"settings\":{\"view\":0,\"edit\":0},\"modules\":{\"view\":0,\"edit\":0},\"notifications\":{\"view\":0,\"edit\":0},\"system_info\":{\"view\":0},\"branches\":{\"view\":0,\"add\":0,\"edit\":0,\"delete\":0},\"backup\":{\"view\":0,\"edit\":0},\"ai\":{\"view\":0,\"edit\":0}},\"tabs\":{\"overview\":1,\"renew\":1,\"invoice\":1,\"usage\":1,\"log\":1,\"live-graph\":1,\"graph-usage\":1,\"router\":1,\"ticket\":1,\"edit\":1,\"activity\":1},\"actions\":{\"change_plan\":0,\"change_password\":0,\"change_expiry\":0,\"grace\":0,\"hold\":0,\"activate\":0,\"disconnect\":0,\"conn_type\":0,\"static_ip\":0,\"mac_lock\":0,\"ip_pool\":0,\"delete_customer\":0,\"bulk_edit\":0}}','1');
INSERT INTO `admin_roles` (`id`,`name`,`description`,`color`,`icon`,`base_role`,`permissions`,`is_system`) VALUES ('5','Network Engineer','Manages NAS, OLTs, splitters and fiber map. No access to financial or customer billing.','#c2410c','fa-network-wired','manager','{\"cashdesk\":0,\"modules\":{\"dashboard\":{\"view\":1,\"edit\":0},\"customers\":{\"view\":1,\"edit\":0},\"financial\":{\"view\":0,\"edit\":0},\"tickets\":{\"view\":1,\"edit\":1},\"online\":{\"view\":1,\"edit\":1},\"fup\":{\"view\":1,\"edit\":1},\"call_center\":{\"view\":0,\"edit\":0},\"network\":{\"view\":1,\"edit\":1},\"inventory\":{\"view\":1,\"edit\":1},\"reports\":{\"view\":1,\"edit\":0},\"logs\":{\"view\":1,\"edit\":0},\"plans\":{\"view\":1,\"edit\":0},\"settings\":{\"view\":0,\"edit\":0},\"admin_users\":{\"view\":0,\"edit\":0},\"import\":{\"view\":0,\"edit\":0}}}','1');
INSERT INTO `admin_roles` (`id`,`name`,`description`,`color`,`icon`,`base_role`,`permissions`,`is_system`) VALUES ('6','Read Only','View-only access across all modules. Cannot add, edit or delete anything.','#64748b','fa-eye','support','{\"cashdesk\":0,\"modules\":{\"dashboard\":{\"view\":1,\"edit\":0},\"customers\":{\"view\":1,\"edit\":0},\"financial\":{\"view\":1,\"edit\":0},\"tickets\":{\"view\":1,\"edit\":0},\"online\":{\"view\":1,\"edit\":0},\"fup\":{\"view\":1,\"edit\":0},\"call_center\":{\"view\":1,\"edit\":0},\"network\":{\"view\":1,\"edit\":0},\"inventory\":{\"view\":1,\"edit\":0},\"reports\":{\"view\":1,\"edit\":0},\"logs\":{\"view\":1,\"edit\":0},\"plans\":{\"view\":1,\"edit\":0},\"settings\":{\"view\":0,\"edit\":0},\"admin_users\":{\"view\":0,\"edit\":0},\"import\":{\"view\":0,\"edit\":0}}}','1');

-- Master data: customer_types
INSERT INTO `customer_types` (`id`,`name`,`description`,`color`,`status`,`sort_order`) VALUES ('1','Home','Residential connection','#16a34a','active','10');
INSERT INTO `customer_types` (`id`,`name`,`description`,`color`,`status`,`sort_order`) VALUES ('2','SOHO','Small office / home office','#0891b2','active','20');
INSERT INTO `customer_types` (`id`,`name`,`description`,`color`,`status`,`sort_order`) VALUES ('3','Corporate','Business / corporate account','#2563eb','active','30');
INSERT INTO `customer_types` (`id`,`name`,`description`,`color`,`status`,`sort_order`) VALUES ('4','Tender','Tender or project based connection','#f59e0b','active','40');
INSERT INTO `customer_types` (`id`,`name`,`description`,`color`,`status`,`sort_order`) VALUES ('5','Institution','School, bank, government office','#7c3aed','active','50');

-- Master data: plans
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('7','FTTH 100 5G (Rural)','100M/100M','1500.00','30','15','80M/80M','20','60M/60M','25','50M/50M',NULL,'0','1500.00','4300.00','8300.00','15000.00','daily');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('9','FTTH 60 Mbps','60M/60M','1150.00','30','15','50M/50M','20','40M/40M','25','30M/30M',NULL,'0','1150.00','3300.00','6400.00','11500.00','daily');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('10','FTTH 100 Mbps','100M/100M','1500.00','30','15','80M/80M','20','60M/60M','25','50M/50M',NULL,'0','1500.00','4300.00','8300.00','15000.00','daily');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('11','FTTH 60 Mbps (Rural)','60M/60M','1150.00','30','15','50M/50M','20','40M/40M','25','30M/30M',NULL,'0','1150.00','3450.00','6900.00','13800.00','daily');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('12','SOHO 10 Mbps','10M/10M','2260.00','30','0','','0','','0','',NULL,'0','2260.00','6780.00','13560.00','27120.00','monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('14','20 MBPS (TDR )','20M/20M','1380.00','30','0','','0','','0','',NULL,'0','1380.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('15','FOC users','10M/10M','1380.00','30','0','','0','','0','',NULL,'0','1380.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('17','SOHO 30 Mbps','30M/30M','5650.00','30','0','','0','','0','',NULL,'0','5650.00','16950.00','33900.00','67800.00','monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('20','FTTH 50 Mbps','50M/50M','1000.00','30','10','40M/40M','15','30M/30M','20','20M/20M',NULL,'0','1000.00','2940.00','5800.00','10500.00','daily');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('24','FTTH 80 Mbps','80M/80M','1320.00','30','15','60M/60M','20','50M/50M','25','40M/40M',NULL,'0','1320.00','3960.00','7920.00','13800.00','daily');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('34','Tender · Primary School','10M/10M','0.00','30','0',NULL,'0',NULL,'0',NULL,NULL,'0','0.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('43','Tender · Basic School','10M/10M','0.00','30','0',NULL,'0',NULL,'0',NULL,NULL,'0','0.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('50','Healthpost 80Mbps','80M/80M','0.00','30','0',NULL,'0',NULL,'0',NULL,NULL,'0','0.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('51','SOHO 40 Mbps','40M/40M','0.00','30','0',NULL,'0',NULL,'0',NULL,NULL,'0','0.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('55','Tender Secondary School','10M/10M','1380.00','30','0','','0','','0','',NULL,'0','1380.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('59','SOHO 20 Mbps','20M/20M','3390.00','30','0','','0','','0','',NULL,'0','3390.00','10170.00','20340.00','40680.00','monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('72','Dedicated 50 MBPS','50M/50M','1380.00','30','0','','0','','0','',NULL,'0','1380.00',NULL,NULL,NULL,'monthly');
INSERT INTO `plans` (`id`,`name`,`speed`,`price`,`validity`,`fup1_limit`,`fup1_speed`,`fup2_limit`,`fup2_speed`,`fup3_limit`,`fup3_speed`,`fup4_speed`,`data_limit`,`price_1m`,`price_3m`,`price_6m`,`price_12m`,`fup_reset`) VALUES ('73','Dedicated 30 MBPS','30M/30M','1380.00','30','0','','0','','0','',NULL,'0','1380.00',NULL,NULL,NULL,'monthly');

-- Default support-ticket subjects
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('1','No Internet / Connection Down','Customer cannot browse at all','High','1','10',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('3','Slow Speed / FUP Throttling','Speed is below plan or FUP has been reached','Medium','1','20',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('5','Intermittent Disconnection','Connection drops repeatedly','Medium','1','30',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('7','ONU / Router Light Issue','LOS, PON or red light on the customer device','High','1','40',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('9','Billing / Payment Question','Invoice, payment or balance question','Low','1','50',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('11','Plan Change / Upgrade','Customer wants a different package','Low','1','60',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('13','New Connection / Installation','New installation or relocation request','Medium','1','70',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('15','Password / Account Access','PPPoE password or portal access problem','Low','1','80',NULL);
INSERT INTO `ticket_subjects` (`id`,`name`,`description`,`default_priority`,`is_active`,`sort_order`,`branch_id`) VALUES ('17','Other Issue','Anything not covered by the list above','Medium','1','90',NULL);

-- Default branch
INSERT INTO `branches` (`id`,`name`,`status`,`code`,`phone`,`address`) VALUES
(1, 'Main Office', 'active', 'MAIN', '', '');

-- Localhost NAS client for radclient / health checks.
-- Add your real MikroTik NAS from Admin -> NAS after install.
INSERT INTO `nas` (`id`,`nasname`,`shortname`,`wan_interface`,`type`,`secret`,`server`,`ports`,`ip_address`,`api_user`,`api_pass`,`api_port`,`status`,`snmp_community`,`snmp_version`) VALUES
(1, '127.0.0.1', 'localhost', 'ether1', 'mikrotik', 'localverify', '', 1812, '127.0.0.1', '', '', 8728, 1, '', '2c');

-- Application configuration (sanitised; all secrets removed)
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('simultaneous_use','1');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('expire_block_time','08:00');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('company_name','Local Test ISP');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('support_email','');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('support_phone','');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('grace_default_days','3');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('ami_port','5038');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('module_customers','1');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('module_cashdesk','1');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('module_tr069','1');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('module_call_center','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_smtp_port','587');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_smtp_secure','tls');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_from_email','');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_from_name','Local Test ISP');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_http_method','GET');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_sms_prefix','977');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_expiry_days','3');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_email_mode','smtp');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_sms_provider','http');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_enabled','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_email_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_sms_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_sms_strip0','1');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_welcome_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_welcome_ch','email,sms');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_welcome_subject','Welcome to {company}');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_expiry_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_expiry_ch','');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_expiry_subject','{company}: your plan expires in {days} day(s)');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_expired_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_expired_ch','');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_expired_subject','{company}: your account has expired');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_ticket_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_ticket_ch','email');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_ticket_subject','{company}: ticket #{ticket_id} received');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_welcome_body','Hi {name}, welcome to {company}! Your account {username} is active. Plan: {plan}, valid until {expiry}. — {company}');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_expiry_body','Hi {name}, your {company} plan ({plan}) expires on {expiry} — {days} day(s) from now. Please renew to avoid interruption.');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_expired_body','Hi {name}, your account {username} expired on {expiry}. Renew to restore your connection.');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_ticket_body','Hi {name}, we have received your ticket #{ticket_id} \"{ticket_subject}\". Our team will contact you shortly.');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_renew_on','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_ev_renew_ch','email');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_renew_subject','{company}: payment received, subscription renewed');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('notify_tpl_renew_body','Hi {name}, thank you — we received Rs {amount} for {months} month(s) of {plan}. Your account {username} is active until {expiry}. — {company}');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('design_system','{\"light\":{\"brand\":\"#2563eb\",\"brand_hover\":\"#163a6b\",\"brand_ink\":\"#ffffff\",\"brand_soft\":\"#e8f0fa\",\"canvas\":\"#f3f6fa\",\"surface\":\"#ffffff\",\"line\":\"#dce3ec\",\"ink\":\"#16233a\",\"ink_2\":\"#48586e\",\"radius\":\"8\",\"font_size\":\"14\",\"font_family\":\"inter\",\"btn_bg\":\"#1e4e8c\",\"btn_ink\":\"#ffffff\",\"btn_hover\":\"#163a6b\",\"btn_radius\":\"6\",\"btn_style\":\"solid\",\"btn_weight\":\"700\",\"btn_size\":\"compact\",\"table_head_bg\":\"#2563eb\",\"table_head_ink\":\"#ffffff\",\"table_stripe\":\"#f7f9fc\",\"table_hover\":\"#f2f6fb\",\"table_border\":\"#dce3ec\",\"table_ink\":\"#16233a\",\"link\":\"#1e4e8c\",\"input_bg\":\"#ffffff\",\"input_border\":\"#c3cedd\",\"success\":\"#1e7a52\",\"success_soft\":\"#e7f4ed\",\"success_line\":\"#bcdcc9\",\"warning\":\"#a86412\",\"warning_soft\":\"#fbf1df\",\"warning_line\":\"#ecd6a4\",\"danger\":\"#b43535\",\"danger_soft\":\"#fbe9e9\",\"danger_line\":\"#ecc2c2\",\"shadow\":\"default\"},\"dark\":{\"brand\":\"#5b9bd5\",\"brand_hover\":\"#7bb0e0\",\"brand_ink\":\"#0b1220\",\"brand_soft\":\"#14243a\",\"canvas\":\"#0f1721\",\"surface\":\"#18232f\",\"line\":\"#2a3949\",\"ink\":\"#e9eff7\",\"ink_2\":\"#b3c0d0\",\"radius\":\"8\",\"font_size\":\"14\",\"font_family\":\"inter\",\"btn_bg\":\"#5b9bd5\",\"btn_ink\":\"#0f1721\",\"btn_hover\":\"#7bb0e0\",\"btn_radius\":\"6\",\"btn_style\":\"solid\",\"btn_weight\":\"700\",\"btn_size\":\"normal\",\"table_head_bg\":\"#1b2f4b\",\"table_head_ink\":\"#e5edf7\",\"table_stripe\":\"#1f2c3a\",\"table_hover\":\"#22303f\",\"table_border\":\"#2a3949\",\"table_ink\":\"#e9eff7\",\"link\":\"#7bb0e0\",\"input_bg\":\"#18232f\",\"input_border\":\"#3b4c5f\",\"success\":\"#6cc79a\",\"success_soft\":\"#17332a\",\"success_line\":\"#2b5643\",\"warning\":\"#e0b064\",\"warning_soft\":\"#382d18\",\"warning_line\":\"#5d4a24\",\"danger\":\"#ea8b8b\",\"danger_soft\":\"#3a2024\",\"danger_line\":\"#613438\",\"shadow\":\"default\"}}');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('timezone','Asia/Kathmandu');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('ai_enabled','0');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('ai_greeting','Hi! I am your Assistant. How can I help you?');
INSERT INTO `system_config` (`config_key`,`config_value`) VALUES ('ds_extra','{\"light\":[],\"dark\":[],\"all\":{\"sb_font_size\":\"14\",\"sb_sub_font_size\":\"14\",\"t_head_size\":\"14\"}}');

SET FOREIGN_KEY_CHECKS = 1;
