<?php
/**
 * online_debug.php — why does the UI show 0 online when the NAS has a session?
 * CLI only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

function q(mysqli $c, string $label, string $sql): void
{
    echo "\n### $label\n";
    $r = $c->query($sql);
    if (!$r) { echo "  QUERY FAILED: " . $c->error . "\n"; return; }
    if ($r->num_rows === 0) { echo "  (no rows)\n"; $r->free(); return; }
    $first = true;
    while ($row = $r->fetch_assoc()) {
        if ($first) {
            echo '  ' . implode(' | ', array_keys($row)) . "\n";
            echo '  ' . str_repeat('-', 70) . "\n";
            $first = false;
        }
        $vals = [];
        foreach ($row as $v) { $vals[] = $v === null ? 'NULL' : (string)$v; }
        echo '  ' . implode(' | ', $vals) . "\n";
    }
    $r->free();
}

echo "=== TIME CONTEXT ===\n";
$r = $conn->query("SELECT NOW() db_now, @@global.time_zone gtz, @@session.time_zone stz, UNIX_TIMESTAMP() epoch");
print_r($r->fetch_assoc());
echo "PHP now: " . date('Y-m-d H:i:s') . " (tz=" . date_default_timezone_get() . ")\n";
echo "PHP epoch: " . time() . "\n";

q($conn, "online count exactly as the dashboard computes it",
  "SELECT COUNT(*) AS online FROM radacct WHERE acctstoptime IS NULL");

q($conn, "radacct total rows / oldest / newest",
  "SELECT COUNT(*) total, MIN(acctstarttime) oldest_start, MAX(acctstarttime) newest_start,
          MAX(acctupdatetime) newest_update, MAX(acctstoptime) newest_stop
     FROM radacct");

q($conn, "sessions started in the last 24h",
  "SELECT COUNT(*) c FROM radacct WHERE acctstarttime >= NOW() - INTERVAL 1 DAY");

q($conn, "last 15 accounting rows (any state)",
  "SELECT radacctid, username, nasipaddress, acctstarttime, acctupdatetime, acctstoptime,
          acctterminatecause, acctsessiontime, callingstationid
     FROM radacct ORDER BY radacctid DESC LIMIT 15");

q($conn, "usernames containing 'ncs' in customers",
  "SELECT username, status, expiry, plan_id FROM customers WHERE username LIKE '%ncs%' LIMIT 20");

q($conn, "usernames containing 'ncs' in radacct",
  "SELECT radacctid, username, nasipaddress, acctstarttime, acctupdatetime, acctstoptime
     FROM radacct WHERE username LIKE '%ncs%' ORDER BY radacctid DESC LIMIT 20");

q($conn, "usernames containing 'ncs' in radcheck",
  "SELECT username, attribute, op, value FROM radcheck WHERE username LIKE '%ncs%' LIMIT 20");

q($conn, "nas table",
  "SELECT id, nasname, shortname, ip_address, status FROM nas ORDER BY id LIMIT 20");

q($conn, "distinct NAS IPs seen in radacct",
  "SELECT nasipaddress, COUNT(*) c, MAX(acctstarttime) last_start
     FROM radacct GROUP BY nasipaddress ORDER BY c DESC LIMIT 10");

q($conn, "radpostauth last 10",
  "SELECT id, username, reply, authdate FROM radpostauth ORDER BY id DESC LIMIT 10");

q($conn, "open sessions with details",
  "SELECT radacctid, username, nasipaddress, acctstarttime, acctupdatetime,
          TIMESTAMPDIFF(MINUTE, acctupdatetime, NOW()) mins_since_update
     FROM radacct WHERE acctstoptime IS NULL ORDER BY radacctid DESC LIMIT 20");
