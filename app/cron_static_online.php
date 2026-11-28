<?php
/*
 * cron_static_online.php
 * Run every minute: * * * * * php /var/www/html/isp-system/cron_static_online.php
 *
 * Detects static IP users online via:
 * 1. RouterOS API ARP table — IP has a MAC = online
 * 2. ICMP ping fallback if API unavailable
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/api/routeros_api.class.php';

@mkdir(__DIR__.'/logs', 0755, true);

/* Ensure cache table exists */
$conn->query("CREATE TABLE IF NOT EXISTS `static_online_cache` (
    `username` varchar(64) NOT NULL PRIMARY KEY,
    `static_ip` varchar(45) DEFAULT NULL,
    `last_seen` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

/* Check columns exist */
if (!$conn->query("SHOW COLUMNS FROM customers LIKE 'connection_type'")->num_rows) {
    echo date('Y-m-d H:i:s')." — Run static_migration.sql first.\n"; exit;
}

/* Get all active static customers */
$statics = $conn->query("
    SELECT c.username, c.static_ip, c.router_nas_id,
           n.ip_address nas_ip, n.api_user, n.api_pass, n.api_port
    FROM customers c
    LEFT JOIN nas n ON c.router_nas_id = n.id
    WHERE c.connection_type = 'static'
      AND c.status = 'active'
      AND c.static_ip IS NOT NULL
      AND c.static_ip != ''
")->fetch_all(MYSQLI_ASSOC);

if (empty($statics)) {
    echo date('Y-m-d H:i:s')." — No static users found.\n"; exit;
}

/* Build ARP tables per NAS — connect once per NAS */
$arp_by_nas = []; $connected_nas = [];

/* Also fetch ALL NAS for users with no specific NAS assigned */
$all_nas = $conn->query("SELECT ip_address, api_user, api_pass, api_port FROM nas WHERE status=1")->fetch_all(MYSQLI_ASSOC);

function getArp($nas_ip, $api_user, $api_pass, $api_port) {
    try {
        $API = new RouterosAPI();
        $API->port = (int)($api_port ?? 8728);
        if (!@$API->connect($nas_ip, $api_user, $api_pass)) return null;
        $arp = $API->comm('/ip/arp/print');
        $API->disconnect();
        $map = [];
        foreach ($arp as $e) {
            $ip  = trim($e['address']     ?? '');
            $mac = trim($e['mac-address'] ?? '');
            /* Has a real MAC = device responded to ARP recently */
            if ($ip && $mac && $mac !== '00:00:00:00:00:00')
                $map[$ip] = true;
        }
        return $map;
    } catch (Exception $e) { return null; }
}

/* Pre-fetch ARP for all active NAS */
foreach ($all_nas as $n) {
    $nip = $n['ip_address'];
    if (!$nip || isset($arp_by_nas[$nip])) continue;
    $arp = getArp($nip, $n['api_user'], $n['api_pass'], $n['api_port']);
    if ($arp !== null) $arp_by_nas[$nip] = $arp;
}

$online = 0; $offline = 0;

foreach ($statics as $u) {
    $username  = $u['username'];
    $check_ip  = trim($u['static_ip']);
    $nas_ip    = trim($u['nas_ip'] ?? '');
    $u_s       = $conn->real_escape_string($username);
    $ip_s      = $conn->real_escape_string($check_ip);

    $is_online = false;

    /* Check specific NAS first if assigned */
    if ($nas_ip && isset($arp_by_nas[$nas_ip])) {
        $is_online = isset($arp_by_nas[$nas_ip][$check_ip]);
    }

    /* If no specific NAS or not found, check all NAS ARP tables */
    if (!$is_online) {
        foreach ($arp_by_nas as $nip => $arp_map) {
            if ($nip === $nas_ip) continue; /* already checked */
            if (isset($arp_map[$check_ip])) { $is_online = true; break; }
        }
    }

    /* Final fallback: ICMP ping */
    if (!$is_online) {
        $ret = 1;
        @exec("ping -c 1 -W 1 ".escapeshellarg($check_ip)." > /dev/null 2>&1", $o, $ret);
        $is_online = ($ret === 0);
    }

    if ($is_online) {
        $conn->query("INSERT INTO static_online_cache (username, static_ip, last_seen)
            VALUES ('$u_s','$ip_s',NOW())
            ON DUPLICATE KEY UPDATE static_ip='$ip_s', last_seen=NOW()");
        $online++;
    } else {
        $conn->query("DELETE FROM static_online_cache WHERE username='$u_s'");
        $offline++;
    }
}

/* Clean entries older than 5 minutes */
$conn->query("DELETE FROM static_online_cache WHERE last_seen < DATE_SUB(NOW(), INTERVAL 5 MINUTE)");

$ts  = date('Y-m-d H:i:s');
$log = "$ts — Static: online=$online offline=$offline\n";
@file_put_contents(__DIR__.'/logs/static_online.log', $log, FILE_APPEND);
echo $log;
