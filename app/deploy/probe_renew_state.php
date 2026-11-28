<?php
/**
 * probe_renew_state.php — one-shot view of everything the renewal fix touches.
 *
 *   php deploy/probe_renew_state.php [username]
 *
 * Shows: customer row, latest radacct session, NAS credentials, notify config,
 * last notification_log rows. Read-only.
 */
require_once __DIR__ . '/../config.php';

$user = $argv[1] ?? 'pnt_test';

echo "=== customer: $user ===\n";
$st = $conn->prepare("SELECT id, username, full_name, email, phone, status, blocked,
                             expiry, plan_id, static_ip, mac_address, router_nas_id, branch_id
                      FROM customers WHERE username = ? LIMIT 1");
$st->bind_param('s', $user);
$st->execute();
$c = $st->get_result()->fetch_assoc();
$st->close();
if (!$c) { echo "  (no such customer)\n"; exit(1); }
foreach ($c as $k => $v) printf("  %-14s = %s\n", $k, ($v === null || $v === '') ? '(null/empty)' : $v);
$cid = (int)$c['id'];

echo "\n=== latest radacct session ===\n";
$st = $conn->prepare("SELECT radacctid, acctstarttime, acctstoptime, framedipaddress,
                             nasipaddress, callingstationid, acctterminatecause
                      FROM radacct WHERE username = ? ORDER BY radacctid DESC LIMIT 3");
$st->bind_param('s', $user);
$st->execute();
$r = $st->get_result();
$st->close();
if (!$r->num_rows) echo "  (none)\n";
else while ($x = $r->fetch_assoc()) {
    printf("  #%s start=%s stop=%s ip=%s nas=%s mac=%s cause=%s\n",
        $x['radacctid'], $x['acctstarttime'], $x['acctstoptime'] ?: '-',
        $x['framedipaddress'] ?: '-', $x['nasipaddress'] ?: '-',
        $x['callingstationid'] ?: '-', $x['acctterminatecause'] ?: '-');
}

echo "\n=== nas ===\n";
$r = $conn->query("SELECT * FROM nas LIMIT 10");
if (!$r) { echo "  query failed: " . $conn->error . "\n"; }
else {
    while ($x = $r->fetch_assoc()) {
        $line = [];
        foreach ($x as $k => $v) {
            if (preg_match('/pass|secret/i', $k)) $v = $v === null || $v === '' ? '(empty)' : '(set,len=' . strlen($v) . ')';
            $line[] = "$k=$v";
        }
        echo "  " . implode(' | ', $line) . "\n";
    }
}

echo "\n=== notify config ===\n";
$r = $conn->query("SELECT config_key, config_value FROM system_config
                   WHERE config_key LIKE 'notify%' ORDER BY config_key");
while ($x = $r->fetch_assoc()) {
    $v = $x['config_value'];
    if (preg_match('/pass|token|key/i', $x['config_key'])) $v = ($v === null || $v === '') ? '(empty)' : '(set,len=' . strlen($v) . ')';
    printf("  %-26s = %s\n", $x['config_key'], $v);
}

echo "\n=== last notification_log rows ===\n";
$r = $conn->query("SELECT id, customer_id, username, event, channel, recipient, status,
                          LEFT(COALESCE(detail,''),60) det, created_at
                   FROM notification_log ORDER BY id DESC LIMIT 8");
if (!$r) echo "  query failed: " . $conn->error . "\n";
else while ($x = $r->fetch_assoc()) {
    printf("  #%s cust=%s ev=%-8s ch=%-6s to=%-28s %-8s %s %s\n",
        $x['id'], $x['customer_id'], $x['event'], $x['channel'],
        substr((string)$x['recipient'], 0, 28), $x['status'], $x['created_at'], $x['det']);
}

echo "\n=== recent RECONNECT activity ===\n";
$r = $conn->query("SELECT id, username, module, action, record_id, description, created_at
                   FROM activity_logs
                   WHERE action = 'RECONNECT' OR description LIKE '%session reset%'
                   ORDER BY id DESC LIMIT 5");
if ($r && $r->num_rows) while ($x = $r->fetch_assoc())
    printf("  #%s %s %s/%s %s :: %s\n", $x['id'], $x['created_at'], $x['module'],
           $x['action'], $x['record_id'], $x['description']);
else echo "  (none)\n";
