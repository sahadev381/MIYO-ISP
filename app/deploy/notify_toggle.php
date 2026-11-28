<?php
/**
 * notify_toggle.php — read/set a system_config notify key (CLI only).
 *   php notify_toggle.php get notify_enabled
 *   php notify_toggle.php set notify_enabled 1
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/includes/notify.php';

$mode = $argv[1] ?? 'get';
$key  = $argv[2] ?? '';

if ($key === '' || strpos($key, 'notify_') !== 0) {
    echo "usage: php notify_toggle.php get|set <notify_key> [value]\n";
    exit(1);
}

if ($mode === 'set') {
    $val = (string)($argv[3] ?? '');
    $ok  = notify_set($key, $val);
    echo ($ok ? "OK" : "FAIL") . " $key = '$val'\n";
    exit($ok ? 0 : 1);
}

$cfg = notify_settings(true);
echo $key . ' = ' . var_export($cfg[$key] ?? null, true) . "\n";
