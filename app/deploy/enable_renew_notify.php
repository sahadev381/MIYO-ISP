<?php
/**
 * enable_renew_notify.php — turn the "renewal / payment received" notification on.
 *
 * Root cause of "mail not sent when payment received":
 *   notify_ev_renew_on = 0  →  notify_event('renew', …) returned early with
 *   "event 'renew' is switched off", so nothing was ever queued or sent.
 *
 * The channel list is set to email only: the SMS gateway has no token/sender
 * configured, so leaving 'sms' in would make every renewal report a failure.
 * Add SMS back in Settings → Notifications once the gateway is live.
 *
 * Usage: php deploy/enable_renew_notify.php [--dry-run]
 */
require_once __DIR__ . '/../config.php';

$dry = in_array('--dry-run', $argv, true);

function kv_set(mysqli $conn, string $key, string $val): void
{
    $st = $conn->prepare("INSERT INTO system_config (config_key, config_value) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)");
    $st->bind_param('ss', $key, $val);
    $st->execute();
    $st->close();
}

echo "=== before ===\n";
$r = $conn->query("SELECT config_key, config_value FROM system_config
                   WHERE config_key IN ('notify_enabled','notify_email_on','notify_ev_renew_on','notify_ev_renew_ch')");
while ($x = $r->fetch_assoc()) printf("  %-22s = %s\n", $x['config_key'], $x['config_value']);

$want = [
    'notify_ev_renew_on' => '1',
    'notify_ev_renew_ch' => 'email',
];

echo "\n=== " . ($dry ? 'would set' : 'setting') . " ===\n";
foreach ($want as $k => $v) {
    printf("  %-22s -> %s\n", $k, $v);
    if (!$dry) kv_set($conn, $k, $v);
}

if ($dry) { echo "\n(dry run — nothing written)\n"; exit; }

echo "\n=== after ===\n";
$r = $conn->query("SELECT config_key, config_value FROM system_config
                   WHERE config_key IN ('notify_enabled','notify_email_on','notify_ev_renew_on','notify_ev_renew_ch')");
while ($x = $r->fetch_assoc()) printf("  %-22s = %s\n", $x['config_key'], $x['config_value']);
