<?php

include 'config.php';

/* =========================
   SETTINGS
========================= */
$cacheFile = __DIR__ . '/nas_cache.json';
$cacheTime = 10; // seconds

/* =========================
   USE CACHE (FAST)
========================= */
if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < $cacheTime) {
    header('Content-Type: application/json');
    echo file_get_contents($cacheFile);
    exit;
}

/* =========================
   SNMP SETTINGS
========================= */
snmp_set_valueretrieval(SNMP_VALUE_LIBRARY);

/* Safe SNMP GET */
function snmpGetSafe($ip, $community, $oid) {
    $result = @snmpget($ip, $community, $oid);
    return $result !== false ? $result : null;
}

/* Parse INTEGER: value */
function parseSnmpInteger($snmpRaw) {
    if (!$snmpRaw) return 0;

    if (preg_match('/INTEGER:\s*(-?\d+)/', $snmpRaw, $m)) {
        return (float)$m[1];
    }

    // fallback if already plain
    if (is_numeric($snmpRaw)) {
        return (float)$snmpRaw;
    }

    return 0;
}

/* =========================
   OIDS (MikroTik)
========================= */
$oids = [
    'cpu' => '1.3.6.1.2.1.25.3.3.1.2.1',
    'uptime' => '1.3.6.1.2.1.1.3.0',
    'temp' => '1.3.6.1.4.1.14988.1.1.3.4.0'
];

/* =========================
   ONLINE USERS (FAST)
========================= */
$onlineMap = [];

$res = $conn->query("
    SELECT nasipaddress, COUNT(*) as total
    FROM radacct
    WHERE acctstoptime IS NULL
    GROUP BY nasipaddress
");

if ($res) {
    while ($row = $res->fetch_assoc()) {
        $onlineMap[$row['nasipaddress']] = (int)$row['total'];
    }
}

/* =========================
   GET NAS DEVICES
========================= */
$nas_devices = $conn->query("SELECT * FROM nas");

$nas_status = [];

while ($nas = $nas_devices->fetch_assoc()) {

    $ip = $nas['nasname'];
    $community = $nas['snmp_community'] ?? 'public';

    $cpu = 0;
    $uptime_hours = 0;
    $temp = 0;

    /* =========================
       CHECK DEVICE ONLINE
    ========================= */
    $isAlive = @fsockopen($ip, 80, $errno, $errstr, 1);

    if ($isAlive) {
        fclose($isAlive);

        /* CPU */
        $cpu_raw = snmpGetClean($ip, $community, $oids['cpu']);
$cpu = is_numeric($cpu_raw) ? (float)$cpu_raw : 0;

$uptime_raw = snmpGetClean($ip, $community, $oids['uptime']);

$uptime_hours = 0;
if ($uptime_raw && preg_match('/\((\d+)\)/', $uptime_raw, $m)) {
    $ticks = $m[1];
    $uptime_hours = round($ticks / 100 / 3600, 2);
}

$temp_raw = snmpGetClean($ip, $community, $oids['temp']);
$temp = is_numeric($temp_raw) ? (float)$temp_raw : 0;
    }

    /* =========================
       ONLINE USERS
    ========================= */
    $online_users = $onlineMap[$ip] ?? 0;

    $nas_status[] = [
        'id' => $nas['id'],
        'name' => $nas['shortname'] ?: $ip,
        'cpu_usage' => $cpu,
        'uptime' => $uptime_hours,
        'temperature' => $temp,
        'online_subscribers' => $online_users
    ];
}

/* =========================
   SAVE CACHE
========================= */
$json = json_encode($nas_status);
file_put_contents($cacheFile, $json);

/* =========================
   OUTPUT
========================= */
header('Content-Type: application/json');
echo $json;
