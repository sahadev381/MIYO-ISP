<?php
/**
 * probe_mt.php — read-only MikroTik detail: profiles, pools, walled-garden hints.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

$nas = $conn->query("SELECT * FROM nas WHERE status=1 ORDER BY id LIMIT 1")->fetch_assoc();
if (!$nas) { echo "no active NAS\n"; exit(1); }

$API = new RouterosAPI();
$API->port = (int)$nas['api_port'];
if (!$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) {
    echo "connect failed\n"; exit(1);
}

echo "=== /ppp/profile detail ===\n";
foreach ($API->comm('/ppp/profile/print') as $p) {
    if (empty($p['.id'])) continue;
    printf("  name=%-18s remote-address=%-12s local-address=%-14s rate-limit=%s\n",
        $p['name'] ?? '?', $p['remote-address'] ?? '-', $p['local-address'] ?? '-', $p['rate-limit'] ?? '-');
}

echo "\n=== /ip/pool detail ===\n";
foreach ($API->comm('/ip/pool/print') as $p) {
    if (empty($p['.id'])) continue;
    printf("  %-14s %-30s\n", $p['name'] ?? '?', $p['ranges'] ?? '?');
}

echo "\n=== /ip/address (looking for 10.10.10.x gateway) ===\n";
foreach ($API->comm('/ip/address/print') as $a) {
    if (empty($a['.id'])) continue;
    printf("  %-22s iface=%s\n", $a['address'] ?? '?', $a['interface'] ?? '?');
}

echo "\n=== /ip/firewall/nat rules mentioning EXPIRED / 10.10.10 ===\n";
foreach ($API->comm('/ip/firewall/nat/print') as $r) {
    if (empty($r['.id'])) continue;
    $blob = json_encode($r);
    if (stripos($blob, '10.10.10') !== false || stripos($blob, 'EXPIRED') !== false || stripos($blob, 'dst-nat') !== false) {
        printf("  chain=%-10s src=%-16s dst=%-16s to=%s act=%s cmt=%s\n",
            $r['chain'] ?? '-', $r['src-address'] ?? '-', $r['dst-address'] ?? '-',
            $r['to-addresses'] ?? '-', $r['action'] ?? '-', $r['comment'] ?? '');
    }
}

echo "\n=== /ip/firewall/filter rules mentioning 10.10.10 / EXPIRED ===\n";
foreach ($API->comm('/ip/firewall/filter/print') as $r) {
    if (empty($r['.id'])) continue;
    $blob = json_encode($r);
    if (stripos($blob, '10.10.10') !== false || stripos($blob, 'EXPIRED') !== false) {
        printf("  chain=%-12s src=%-16s act=%-10s cmt=%s\n",
            $r['chain'] ?? '-', $r['src-address'] ?? '-', $r['action'] ?? '-', $r['comment'] ?? '');
    }
}

echo "\n=== /ip/firewall/address-list: EXPIRED-ish entries ===\n";
$al = $API->comm('/ip/firewall/address-list/print');
$seen = [];
foreach ($al as $r) {
    if (empty($r['.id'])) continue;
    $l = $r['list'] ?? '';
    if (stripos($l, 'expired') !== false || stripos($l, 'wall') !== false || stripos($l, 'garden') !== false) {
        $seen[$l] = ($seen[$l] ?? 0) + 1;
    }
}
if (!$seen) echo "  (none)\n";
foreach ($seen as $l => $c) printf("  list=%-20s entries=%d\n", $l, $c);

echo "\n=== /ppp/active detail for pnt_test ===\n";
foreach ($API->comm('/ppp/active/print') as $a) {
    if (empty($a['.id'])) continue;
    printf("  name=%-16s addr=%-15s uptime=%-10s caller=%s\n",
        $a['name'] ?? '?', $a['address'] ?? '-', $a['uptime'] ?? '-', $a['caller-id'] ?? '-');
}

echo "\n=== /radius incoming / ppp aaa ===\n";
foreach ($API->comm('/ppp/aaa/print') as $x) {
    if (empty($x['.id'])) continue;
    echo "  " . json_encode($x) . "\n";
}

$API->disconnect();
