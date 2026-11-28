<?php
include 'config.php';
require_once __DIR__ . '/includes/auth.php';

/* Was unauthenticated: anyone could zero every customer's usage. */
requireEdit('settings');

// Reset usage table
$conn->query("UPDATE user_usage SET usage_gb=0");
echo "Monthly usage reset.";
?>
