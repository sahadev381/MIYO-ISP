<?php
/**
 * probe_nas.php — read-only: nas table + MikroTik pools/profiles via RouterOS API.
 * Usage: php deploy/probe_nas.php
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

echo "=== nas table ===\n";
$r = $conn->query("SHOW COLUMNS FROM nas");
$cols = [];
while ($c = $r->fetch_assoc()) $cols[] = $c['Field'];
echo "  columns: " . implode(', ', $cols) . "\n";
$rs = $conn->query("SELECT * FROM nas ORDER BY id");
$n = 0;
while ($x = $rs->fetch_assoc()) {
    $n++;
    echo "  #{$x['id']} " . json_encode($x) . "\n";
}
if (!$n) echo "  (no rows)\n";

echo "\n=== radcheck Expiration attribute ===\n";
$rs = $conn->query("SELECT COUNT(*) c FROM radcheck WHERE attribute='Expiration'");
echo "  rows with Expiration: " . $rs->fetch_assoc()['c'] . "\n";

echo "\n=== customers total / expired / blocked ===\n";
foreach ([
    'total'          => "SELECT COUNT(*) c FROM customers",
    'expired today'  => "SELECT COUNT(*) c FROM customers WHERE expiry < CURDATE()",
    'expired+unblk'  => "SELECT COUNT(*) c FROM customers WHERE expiry < CURDATE() AND blocked=0",
    'blocked'        => "SELECT COUNT(*) c FROM customers WHERE blocked=1",
] as $lbl => $sql) {
    printf("  %-14s %d\n", $lbl, $conn->query($sql)->fetch_assoc()['c']);
}

echo "\n=== MikroTik probe ===\n";
$rs = $conn->query("SELECT * FROM nas ORDER BY id");
while ($nas = $rs->fetch_assoc()) {
    $ip   = $nas['ip_address'] ?? ($nas['nasname'] ?? '');
    $user = $nas['api_user'] ?? ($nas['username'] ?? '');
    $pass = $nas['api_pass'] ?? ($nas['password'] ?? '');
    $port = (int)($nas['api_port'] ?? 8728);
    if (!$ip) continue;
    echo "\n  --- NAS {$ip} (user={$user}) ---\n";
    $API = new RouterosAPI();
    $API->port = $port;
    if (!@$API->connect($ip, $user, $pass)) { echo "    connect FAILED\n"; continue; }
    echo "    connected\n";

    $pools = $API->comm('/ip/pool/print');
    echo "    IP POOLS:\n";
    foreach ($pools as $p) {
        if (!empty($p['.id']))
            printf("      %-16s %s  (%s)\n", $p['name'] ?? '?', $p['ranges'] ?? '?', $p['comment'] ?? '');
    }

    $profs = $API->comm('/ppp/profile/print');
    echo "    PPP PROFILES:\n";
    foreach ($profs as $p) {
        if (empty($p['.id'])) continue;
        printf("      %-22s local=%s remote=%s\n",
            $p['name'] ?? '?', $p['local-address'] ?? '-', $p['remote-address'] ?? '-');
    }

    $sec = $API->comm('/ppp/secret/print', ['?name' => 'pnt_test']);
    echo "    pnt_test secret:\n";
    foreach ($sec as $s) {
        if (empty($s['.id'])) continue;
        echo "      " . json_encode($s) . "\n";
    }

    $act = $API->comm('/ppp/active/print');
    echo "    ACTIVE PPPoE (" . count(array_filter($act, fn($a) => !empty($a['.id']))) . "):\n";
    foreach ($act as $a) {
        if (empty($a['.id'])) continue;
        printf("      %-18s addr=%-15s caller=%-18s\n", $a['name'] ?? '?', $a['address'] ?? '-', $a['caller-id'] ?? '-');
    }

    $rad = $API->comm('/radius/print');
    echo "    RADIUS SERVERS:\n";
    foreach ($rad as $x) {
        if (empty($x['.id'])) continue;
        printf("      %-18s %-16s profile=%s\n", $x['service'] ?? '?', $x['address'] ?? '?', $x['authentication-port'] ?? '');
    }

    $API->disconnect();
}
