<?php
/**
 * mt_pool_test.php — drive a real PPPoE reconnect to prove the EXPIRED pool.
 *
 * Usage:
 *   php deploy/mt_pool_test.php expire  <user>
 *   php deploy/mt_pool_test.php restore <user> <YYYY-MM-DD>
 *   php deploy/mt_pool_test.php kick    <user>
 *   php deploy/mt_pool_test.php watch   <user>
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../api/routeros_api.class.php';

$action = $argv[1] ?? '';
$user   = $argv[2] ?? 'pnt_test';

$nas = $conn->query("SELECT * FROM nas WHERE status=1 ORDER BY id LIMIT 1")->fetch_assoc();
$API = new RouterosAPI();
$API->port = (int)$nas['api_port'];
$connected = @$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass']);

switch ($action) {
    case 'expire':
        $st = $conn->prepare("UPDATE customers SET expiry = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE username = ?");
        $st->bind_param('s', $user);
        $st->execute();
        echo "expiry set to yesterday for $user\n";
        break;

    case 'restore':
        $date = $argv[3] ?? date('Y-m-d');
        $st = $conn->prepare("UPDATE customers SET expiry = ? WHERE username = ?");
        $st->bind_param('ss', $date, $user);
        $st->execute();
        echo "expiry restored to $date for $user\n";
        break;

    case 'kick':
        if (!$connected) { echo "NAS connect failed\n"; exit(1); }
        $n = 0;
        foreach ($API->comm('/ppp/active/print', ['?name' => $user]) as $a) {
            if (empty($a['.id'])) continue;
            $API->comm('/ppp/active/remove', ['.id' => $a['.id']]);
            echo "kicked session {$a['.id']} ({$a['address']})\n";
            $n++;
        }
        if (!$n) echo "no active session for $user\n";
        break;

    case 'watch':
        if (!$connected) { echo "NAS connect failed\n"; exit(1); }
        echo "--- /ppp/active ---\n";
        $found = false;
        foreach ($API->comm('/ppp/active/print') as $a) {
            if (empty($a['.id'])) continue;
            if (($a['name'] ?? '') !== $user) continue;
            $found = true;
            printf("  %s addr=%s uptime=%s caller=%s\n",
                $a['name'], $a['address'] ?? '-', $a['uptime'] ?? '-', $a['caller-id'] ?? '-');
        }
        if (!$found) echo "  (not connected)\n";

        echo "--- latest radacct ---\n";
        $st = $conn->prepare("SELECT radacctid, acctstarttime, acctstoptime, framedipaddress, callingstationid
                              FROM radacct WHERE username = ? ORDER BY radacctid DESC LIMIT 3");
        $st->bind_param('s', $user);
        $st->execute();
        $rs = $st->get_result();
        while ($x = $rs->fetch_assoc()) {
            printf("  #%d start=%s stop=%s ip=%s mac=%s\n",
                $x['radacctid'], $x['acctstarttime'], $x['acctstoptime'] ?? 'LIVE',
                $x['framedipaddress'], $x['callingstationid']);
        }

        echo "--- customers.expiry ---\n";
        $st = $conn->prepare("SELECT expiry, status, blocked FROM customers WHERE username = ?");
        $st->bind_param('s', $user);
        $st->execute();
        $c = $st->get_result()->fetch_assoc();
        printf("  expiry=%s status=%s blocked=%s\n", $c['expiry'], $c['status'], $c['blocked']);
        break;

    default:
        echo "usage: expire|restore|kick|watch <user> [date]\n";
}

if ($connected) $API->disconnect();
