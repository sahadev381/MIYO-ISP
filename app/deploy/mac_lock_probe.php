<?php
/**
 * mac_lock_probe.php — inspect everything the auto MAC lock depends on.
 * Usage: php mac_lock_probe.php [username]
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once __DIR__ . '/../config.php';

$u = $argv[1] ?? 'pnt_test';

function row($conn, $sql) {
    $r = $conn->query($sql);
    if ($r === false) return ['ERROR' => $conn->error];
    return $r->fetch_assoc() ?: [];
}
function rows($conn, $sql) {
    $r = $conn->query($sql);
    if ($r === false) return ['ERROR' => $conn->error];
    return $r->fetch_all(MYSQLI_ASSOC);
}

$qu = $conn->real_escape_string($u);

echo "=== customers row ===\n";
print_r(rows($conn, "SELECT id, username, mac_address, status, expiry, branch_id
                     FROM customers WHERE username='$qu'"));

echo "\n=== radacct sessions (latest 6) ===\n";
printf("%-20s %-19s %-19s %-8s %-18s %s\n", 'start', 'stop', 'updatetime', 'interval', 'callingstationid', 'acctterminatecause');
foreach (rows($conn, "SELECT acctstarttime, acctstoptime, acctupdatetime, acctinterval,
                             callingstationid, acctterminatecause
                      FROM radacct WHERE username='$qu'
                      ORDER BY radacctid DESC LIMIT 6") as $r) {
    printf("%-20s %-19s %-19s %-8s %-18s %s\n",
        (string)($r['acctstarttime'] ?? '-'), (string)($r['acctstoptime'] ?? 'NULL'),
        (string)($r['acctupdatetime'] ?? '-'), (string)($r['acctinterval'] ?? '-'),
        "'" . ($r['callingstationid'] ?? '') . "'", (string)($r['acctterminatecause'] ?? '-'));
}

echo "\n=== open sessions with non-empty MAC (what the cron scans) ===\n";
print_r(rows($conn, "SELECT radacctid, username, callingstationid, acctstarttime, acctupdatetime
                     FROM radacct
                     WHERE acctstoptime IS NULL AND callingstationid != ''
                     ORDER BY radacctid DESC LIMIT 15"));

echo "\n=== open sessions with EMPTY MAC (invisible to the cron) ===\n";
$r = $conn->query("SELECT COUNT(*) n FROM radacct WHERE acctstoptime IS NULL AND (callingstationid IS NULL OR callingstationid='')");
echo ($r ? $r->fetch_assoc()['n'] : '?') . " row(s)\n";

echo "\n=== radcheck Calling-Station-Id for this user ===\n";
print_r(rows($conn, "SELECT id, username, attribute, op, value FROM radcheck
                     WHERE username='$qu' AND attribute='Calling-Station-Id'"));

echo "\n=== radcheck Calling-Station-Id across all users (count) ===\n";
$r = $conn->query("SELECT COUNT(*) n FROM radcheck WHERE attribute='Calling-Station-Id'");
echo ($r ? $r->fetch_assoc()['n'] : '?') . " row(s)\n";

echo "\n=== customers.mac_address population ===\n";
foreach (['total' => "SELECT COUNT(*) n FROM customers",
          'with_mac' => "SELECT COUNT(*) n FROM customers WHERE mac_address IS NOT NULL AND mac_address<>''"] as $k => $sql) {
    $r = $conn->query($sql);
    echo str_pad($k, 10) . ($r ? $r->fetch_assoc()['n'] : '?') . "\n";
}

echo "\n=== system_config mac-related keys ===\n";
print_r(rows($conn, "SELECT config_key, config_value FROM system_config
                     WHERE config_key LIKE '%mac%' OR config_key LIKE '%lock%'"));
