<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

echo "=== notify settings ===\n";
$r = $conn->query("SELECT config_key, config_value FROM system_config
                   WHERE config_key LIKE 'notify%' ORDER BY config_key");
while ($x = $r->fetch_assoc()) {
    $v = (string)$x['config_value'];
    if (stripos($x['config_key'], 'pass') !== false && $v !== '') $v = str_repeat('*', min(8, strlen($v))) . " (len " . strlen($v) . ")";
    printf("  %-26s = %s\n", $x['config_key'], $v === '' ? '(empty)' : $v);
}

echo "\n=== customer pnt_test contact fields ===\n";
$r = $conn->query("SELECT username, full_name, phone, email, connection_type, expiry, status FROM customers WHERE username='pnt_test'");
$c = $r->fetch_assoc();
foreach ($c as $k => $v) printf("  %-16s %s\n", $k, $v === null || $v === '' ? '(empty)' : $v);

echo "\n=== customers with a usable email ===\n";
$n = $conn->query("SELECT COUNT(*) c FROM customers WHERE email IS NOT NULL AND email <> ''")->fetch_assoc()['c'];
$t = $conn->query("SELECT COUNT(*) c FROM customers")->fetch_assoc()['c'];
echo "  $n / $t\n";

echo "\n=== notification log tables ===\n";
foreach (['notification_log', 'notifications'] as $t) {
    $q = $conn->query("SHOW TABLES LIKE '$t'");
    if (!$q || !$q->num_rows) { echo "  $t: (missing)\n"; continue; }
    $cnt = $conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
    echo "  $t: $cnt rows\n";
    $rr = $conn->query("SELECT * FROM $t ORDER BY 1 DESC LIMIT 6");
    while ($x = $rr->fetch_assoc()) echo "    " . json_encode($x) . "\n";
}

echo "\n=== latest renewal invoice for pnt_test ===\n";
$rr = $conn->query("SELECT id, username, amount, months, status, created_at FROM invoices
                    WHERE username='pnt_test' ORDER BY id DESC LIMIT 3");
while ($x = $rr->fetch_assoc()) echo "  " . json_encode($x) . "\n";

echo "\n=== MikroTik: CoA / disconnect listener ===\n";
$nas = $conn->query("SELECT * FROM nas WHERE status=1 ORDER BY id LIMIT 1")->fetch_assoc();
echo "  nas ip={$nas['ip_address']} api_port={$nas['api_port']} secret=" . (strlen($nas['secret'] ?? '') ? 'set' : 'EMPTY') . "\n";
$API = new RouterosAPI();
$API->port = (int)$nas['api_port'];
if (@$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) {
    foreach ($API->comm('/radius/incoming/print') as $x) {
        if (empty($x['.id'])) continue;
        echo "  /radius/incoming " . json_encode($x) . "\n";
    }
    $act = $API->comm('/ppp/active/print', ['?name' => 'pnt_test']);
    foreach ($act as $a) {
        if (empty($a['.id'])) continue;
        echo "  active pnt_test addr={$a['address']} uptime={$a['uptime']}\n";
    }
    $API->disconnect();
} else {
    echo "  API connect failed\n";
}
