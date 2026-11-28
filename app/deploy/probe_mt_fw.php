<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

$nas = $conn->query("SELECT * FROM nas WHERE status=1 ORDER BY id LIMIT 1")->fetch_assoc();
$API = new RouterosAPI();
$API->port = (int)$nas['api_port'];
if (!$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) { echo "connect failed\n"; exit(1); }

echo "=== filter rules whose JSON mentions 10.10.10 or EXPIRED ===\n";
foreach ($API->comm('/ip/firewall/filter/print') as $r) {
    if (empty($r['.id'])) continue;
    $b = json_encode($r);
    if (stripos($b, '10.10.10') !== false || stripos($b, 'EXPIRED') !== false) {
        echo "  " . $b . "\n";
    }
}

echo "\n=== total filter rules ===\n";
$n = 0;
foreach ($API->comm('/ip/firewall/filter/print') as $r) if (!empty($r['.id'])) $n++;
echo "  $n\n";

echo "\n=== PPPoE server default profile ===\n";
foreach ($API->comm('/interface/pppoe-server/server/print') as $s) {
    if (empty($s['.id'])) continue;
    echo "  " . json_encode($s) . "\n";
}

echo "\n=== interfaces with 10.x ===\n";
foreach ($API->comm('/interface/print') as $i) {
    if (empty($i['.id'])) continue;
    if (stripos(json_encode($i), '10.10.10') !== false) echo "  " . json_encode($i) . "\n";
}

echo "\n=== /ip/route for 10.10.10 ===\n";
foreach ($API->comm('/ip/route/print') as $r) {
    if (empty($r['.id'])) continue;
    if (stripos(json_encode($r), '10.10.10') !== false) echo "  " . json_encode($r) . "\n";
}

echo "\n=== nat: masquerade rules ===\n";
foreach ($API->comm('/ip/firewall/nat/print') as $r) {
    if (empty($r['.id'])) continue;
    if (($r['action'] ?? '') === 'masquerade') {
        printf("  chain=%-8s out=%-12s src=%-16s cmt=%s\n",
            $r['chain'] ?? '-', $r['out-interface'] ?? '-', $r['src-address'] ?? '-', $r['comment'] ?? '');
    }
}
$API->disconnect();
