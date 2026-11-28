<?php
/**
 * backfill_auth_logs.php
 *
 * The Logs > Auth Logs page reads `auth_logs`, but nothing ever wrote LOGIN
 * rows there — only logout.php called Logger::auth(). Historical logins do
 * exist in `login_attempts`, so import them.
 *
 * Idempotent: a row is only inserted when no auth_logs row already exists for
 * the same (username, event, created_at).
 *
 * Usage:
 *   php deploy/backfill_auth_logs.php            # apply
 *   php deploy/backfill_auth_logs.php --dry-run  # report only
 *   php deploy/backfill_auth_logs.php --all      # include test accounts
 */
require_once __DIR__ . '/../config.php';

$dryRun   = in_array('--dry-run', $argv, true);
$includeTest = in_array('--all', $argv, true);

/* Accounts created purely for automated testing — keep them out of the
   operator-facing audit trail unless explicitly requested. */
$testUsers = ['e2echeck', 'smokecheck'];

echo "=== backfill auth_logs from login_attempts ===\n";
printf("  mode: %s%s\n", $dryRun ? 'DRY RUN' : 'APPLY',
    $includeTest ? ' (including test accounts)' : ' (excluding test accounts)');

$before = (int)$conn->query("SELECT COUNT(*) c FROM auth_logs")->fetch_assoc()['c'];
printf("  auth_logs rows before: %d\n\n", $before);

/* username -> admin id (0 when the username is not an admin, e.g. a typo) */
$adminIds = [];
$r = $conn->query("SELECT id, username FROM admins");
while ($a = $r->fetch_assoc()) $adminIds[strtolower($a['username'])] = (int)$a['id'];

$sel = "SELECT username, ip_address, user_agent, status, attempt_time
        FROM login_attempts ORDER BY id ASC";
$rows = $conn->query($sel)->fetch_all(MYSQLI_ASSOC);

$ins = $conn->prepare("INSERT INTO auth_logs (user_id, username, event, status, ip_address, device, created_at)
                       VALUES (?, ?, 'LOGIN', ?, ?, ?, ?)");
$chk = $conn->prepare("SELECT id FROM auth_logs WHERE username=? AND event='LOGIN' AND created_at=? LIMIT 1");

$inserted = 0; $skipped = 0; $testSkipped = 0; $failed = 0;

foreach ($rows as $r2) {
    $u = $r2['username'];
    if (!$includeTest && in_array(strtolower($u), $testUsers, true)) { $testSkipped++; continue; }

    $status = strtoupper($r2['status']);
    if ($status === 'BLOCKED') $status = 'FAILED';

    $chk->bind_param('ss', $u, $r2['attempt_time']);
    $chk->execute();
    if ($chk->get_result()->fetch_assoc()) { $skipped++; continue; }

    $uid    = $adminIds[strtolower($u)] ?? 0;
    $ip     = (string)$r2['ip_address'];
    $device = (string)$r2['user_agent'];
    $when   = (string)$r2['attempt_time'];

    if ($dryRun) { $inserted++; continue; }

    $ins->bind_param('isssss', $uid, $u, $status, $ip, $device, $when);
    if ($ins->execute()) $inserted++; else $failed++;
}

printf("  would insert / inserted : %d\n", $inserted);
printf("  already present (skipped): %d\n", $skipped);
printf("  test accounts skipped    : %d\n", $testSkipped);
printf("  insert failures          : %d\n", $failed);

$after = $dryRun ? $before : (int)$conn->query("SELECT COUNT(*) c FROM auth_logs")->fetch_assoc()['c'];
printf("\n  auth_logs rows after : %d\n", $after);

echo "\n=== distribution ===\n";
$r = $conn->query("SELECT event, status, COUNT(*) c FROM auth_logs GROUP BY event, status ORDER BY event, status");
while ($x = $r->fetch_assoc()) printf("  %-8s %-8s %d\n", $x['event'], $x['status'], $x['c']);
