<?php
/**
 * mac_schema_probe.php — what does customers.mac_lock mean today, and how
 * does user_view.php / user_edit.php use it?
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

function rows($conn, $sql) {
    $r = $conn->query($sql);
    if ($r === false) return [['ERROR' => $conn->error]];
    return $r->fetch_all(MYSQLI_ASSOC);
}

echo "=== customers columns containing 'mac' ===\n";
foreach (rows($conn, "SHOW COLUMNS FROM customers") as $c) {
    if (stripos($c['Field'], 'mac') !== false) print_r($c);
}

echo "\n=== mac_lock distribution ===\n";
print_r(rows($conn, "SELECT mac_lock, COUNT(*) n,
                       SUM(mac_address IS NOT NULL AND mac_address<>'') with_mac
                     FROM customers GROUP BY mac_lock"));

echo "\n=== cross-tab: has mac x has radcheck lock (sample 20) ===\n";
print_r(rows($conn, "SELECT c.username, c.mac_address, c.mac_lock,
                            (SELECT COUNT(*) FROM radcheck r
                              WHERE r.username=c.username
                                AND r.attribute='Calling-Station-Id') AS rc
                     FROM customers c
                     WHERE c.mac_address IS NOT NULL AND c.mac_address<>''
                     ORDER BY c.id DESC LIMIT 20"));

echo "\n=== how many customers have a radcheck lock at all ===\n";
print_r(rows($conn, "SELECT COUNT(DISTINCT username) n FROM radcheck WHERE attribute='Calling-Station-Id'"));

echo "\n=== system_config keys (all) ===\n";
foreach (rows($conn, "SELECT config_key, LEFT(config_value,40) v FROM system_config ORDER BY config_key") as $r) {
    echo str_pad($r['config_key'], 34) . $r['v'] . "\n";
}
