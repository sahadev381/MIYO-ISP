<?php
/** notify_state.php — show notification/SMS settings from system_config (CLI only) */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/notify.php';

$cfg = notify_settings(true);

echo "=== EFFECTIVE NOTIFY SETTINGS (defaults + system_config) ===\n";
foreach ($cfg as $k => $v) {
    $show = (strpos($k, 'key') !== false || strpos($k, 'secret') !== false || strpos($k, 'token') !== false)
          ? ($v !== '' ? substr((string)$v, 0, 4) . '****' : '(empty)')
          : (string)$v;
    printf("  %-28s %s\n", $k, $show);
}

echo "\n=== RAW system_config rows (notify_*) ===\n";
$r = $conn->query("SELECT config_key, LEFT(COALESCE(config_value,''),60) v FROM system_config WHERE config_key LIKE 'notify%' OR config_key LIKE 'sms%' ORDER BY config_key");
if ($r) {
    if ($r->num_rows === 0) echo "  (no rows — all values come from defaults)\n";
    while ($x = $r->fetch_assoc()) printf("  %-30s %s\n", $x['config_key'], $x['v']);
    $r->free();
}

echo "\n=== system_config table total rows ===\n";
$r = $conn->query("SELECT COUNT(*) FROM system_config");
if ($r) { $v = $r->fetch_row(); echo '  ' . $v[0] . " rows\n"; $r->free(); }
