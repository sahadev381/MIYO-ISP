<?php
/**
 * deploy/pool_gateway_check.php — read-only: what can a customer parked in the
 * EXPIRED pool (10.10.10.0/24) actually reach on the MikroTik NAS?
 *
 * Checks: addresses on the router, the pool definition, and whether any
 * NAT / firewall rule mentions 10.10.10.0/24.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

$nas = $conn->query("SELECT id, nasname, ip_address, api_user, api_pass, api_port
                     FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);
if (!$nas) { echo "no active NAS\n"; exit(1); }

foreach ($nas as $n) {
    $host = $n['ip_address'] ?: $n['nasname'];
    echo "=== NAS {$n['id']} {$n['nasname']} ($host) ===\n";
    $API = new RouterosAPI();
    $API->port = (int)($n['api_port'] ?: 8728);
    $API->debug = false;
    if (!@$API->connect($host, $n['api_user'], $n['api_pass'])) {
        echo "  API connect failed\n\n";
        continue;
    }

    echo "  -- ip addresses --\n";
    foreach ((array)$API->comm('/ip/address/print') as $a)
        printf("     %-22s iface=%-12s disabled=%s\n",
            $a['address'] ?? '?', $a['interface'] ?? '?', $a['disabled'] ?? 'no');

    echo "  -- ip pools --\n";
    foreach ((array)$API->comm('/ip/pool/print') as $p)
        printf("     %-16s %s\n", $p['name'] ?? '?', $p['ranges'] ?? '?');

    echo "  -- ppp profiles (remote-address) --\n";
    foreach ((array)$API->comm('/ppp/profile/print') as $p)
        printf("     %-20s remote-address=%s\n", $p['name'] ?? '?', $p['remote-address'] ?? '(none)');

    echo "  -- NAT rules mentioning 10.10.10 --\n";
    $hit = 0;
    foreach ((array)$API->comm('/ip/firewall/nat/print') as $r) {
        $blob = json_encode($r);
        if (strpos($blob, '10.10.10') !== false) {
            $hit++;
            printf("     chain=%s src=%s action=%s to=%s disabled=%s\n",
                $r['chain'] ?? '?', $r['src-address'] ?? '-', $r['action'] ?? '?',
                $r['to-addresses'] ?? '-', $r['disabled'] ?? 'no');
        }
    }
    if (!$hit) echo "     (none)\n";

    echo "  -- filter rules mentioning 10.10.10 --\n";
    $hit = 0;
    foreach ((array)$API->comm('/ip/firewall/filter/print') as $r) {
        $blob = json_encode($r);
        if (strpos($blob, '10.10.10') !== false) {
            $hit++;
            printf("     chain=%s src=%s dst=%s action=%s disabled=%s\n",
                $r['chain'] ?? '?', $r['src-address'] ?? '-', $r['dst-address'] ?? '-',
                $r['action'] ?? '?', $r['disabled'] ?? 'no');
        }
    }
    if (!$hit) echo "     (none)\n";

    echo "  -- live ppp sessions --\n";
    $s = (array)$API->comm('/ppp/active/print');
    printf("     %d session(s)\n", count($s));
    foreach ($s as $x) {
        if (strpos((string)($x['address'] ?? ''), '10.10.10') === 0)
            printf("     EXPIRED-pool: %-24s %s\n", $x['name'] ?? '?', $x['address'] ?? '?');
    }

    $API->disconnect();
    echo "\n";
}
