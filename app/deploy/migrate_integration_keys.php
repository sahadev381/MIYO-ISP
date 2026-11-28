<?php
/**
 * deploy/migrate_integration_keys.php
 * Idempotent migration that creates the `api_keys` table used by the
 * Integration Keys vault (Settings -> Integration Keys).
 *
 * Run as www-data:
 *   sudo -u www-data php /var/www/html/isp-system/deploy/migrate_integration_keys.php
 */

require_once __DIR__ . '/../config.php';

$sql = "CREATE TABLE IF NOT EXISTS api_keys (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title        VARCHAR(120) NOT NULL,
    key_hash     CHAR(64)     NOT NULL,
    allowed_ips  TEXT         NOT NULL,
    hits         BIGINT UNSIGNED NOT NULL DEFAULT 0,
    remarks      VARCHAR(255) NOT NULL DEFAULT '',
    status       TINYINT      NOT NULL DEFAULT 1,
    created_by   VARCHAR(60)  NOT NULL DEFAULT '',
    created_at   DATETIME     NOT NULL,
    updated_at   DATETIME     NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_key_hash (key_hash),
    KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

if ($conn->query($sql)) {
    echo "OK: api_keys table is ready.\n";
} else {
    echo "ERROR: " . $conn->error . "\n";
    exit(1);
}
