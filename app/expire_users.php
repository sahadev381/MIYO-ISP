<?php
/* Legacy maintenance helper. It is referenced by no cron entry and no page in
   the app, but it used to be reachable over HTTP with no authentication: one
   GET after the configured block time closed every open radacct session and
   set every User-Status check item to 'disabled' (a mass-disconnect DoS).
   Keep it usable for an operator on the server, but never from the web. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

include 'config.php';

// Get block time
$cfg = $conn->query("
    SELECT config_value 
    FROM system_config 
    WHERE config_key='expire_block_time'
")->fetch_assoc();

$block_time = $cfg['config_value'] ?? '08:00';

$current_time = date('H:i');

// Run only after time
if ($current_time >= $block_time) {

    // STEP 1: Close all RADIUS sessions
    $conn->query("
        UPDATE radacct 
        SET acctstoptime = NOW(),
            acctterminatecause='Daily-Expire'
        WHERE acctstoptime IS NULL
    ");

    // STEP 2: Optional (prevent immediate reconnect loop)
    $conn->query("
        UPDATE radcheck 
        SET value='disabled'
        WHERE attribute='User-Status'
    ");

}

echo "Done";
?>
