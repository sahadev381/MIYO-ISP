<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

$nas = $conn->query("SELECT * FROM nas WHERE status=1 ORDER BY id LIMIT 1")->fetch_assoc();
$API = new RouterosAPI();
$API->port = (int)$nas['api_port'];
if (!$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) { echo "connect failed\n"; exit(1); }

echo "=== ALL filter rules ===\n";
$i = 0;
foreach ($API->comm('/ip/firewall/filter/print') as $r) {
    if (empty($r['.id'])) continue;
    $i++;
    printf("  %2d chain=%-10s action=%-9s src=%-18s dst=%-18s in=%-12s out=%-10s srcList=%-12s cmt=%s dis=%s\n",
        $i, $r['chain'] ?? '-', $r['action'] ?? '-', $r['src-address'] ?? '-', $r['dst-address'] ?? '-',
        $r['in-interface'] ?? '-', $r['out-interface'] ?? '-', $r['src-address-list'] ?? '-',
        $r['comment'] ?? '', $r['disabled'] ?? 'false');
}

echo "\n=== address-list summary ===\n";
$c = [];
foreach ($API->comm('/ip/firewall/address-list/print') as $r) {
    if (empty($r['.id'])) continue;
    $c[$r['list'] ?? '?'] = ($c[$r['list'] ?? '?'] ?? 0) + 1;
}
ksort($c);
foreach ($c as $l => $n) printf("  %-22s %d\n", $l, $n);
if (!$c) echo "  (empty)\n";

echo "\n=== NAT summary (all rules) ===\n";
foreach ($API->comm('/ip/firewall/nat/print') as $r) {
    if (empty($r['.id'])) continue;
    printf("  chain=%-8s action=%-10s out=%-12s src=%-18s to=%s cmt=%s\n",
        $r['chain'] ?? '-', $r['action'] ?? '-', $r['out-interface'] ?? '-',
        $r['src-address'] ?? '-', $r['to-addresses'] ?? '-', $r['comment'] ?? '');
}

$API->disconnect();
