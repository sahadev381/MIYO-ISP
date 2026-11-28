<?php
// -----------------
// Database settings
// -----------------
include 'config.php';

// Fetch usage from RADIUS accounting, only after last reset
$sql = "
SELECT r.username,
       SUM(r.acctinputoctets + r.acctoutputoctets) AS total_bytes,
       u.last_reset
FROM radacct r
LEFT JOIN user_usage u ON r.username = u.username
WHERE (u.last_reset IS NULL OR r.acctstarttime >= u.last_reset)
AND (r.acctstoptime IS NULL OR r.acctstoptime >= NOW() - INTERVAL 30 DAY)
GROUP BY r.username
";

$result = $conn->query($sql);
if (!$result) {
    die("Query failed: " . $conn->error);
}

while ($row = $result->fetch_assoc()) {

    $username = $row['username'];
    $total_bytes = $row['total_bytes'] ?? 0;

    // Convert bytes to GB
    $usage_gb = round($total_bytes / 1073741824, 2);

     // Debug: show what will be updated
    echo "User: $username, Usage: $usage_gb GB, Last Reset: {$row['last_reset']}\n";

    // Insert or update user_usage table
    $sql_update = "
        INSERT INTO user_usage (username, usage_gb, current_speed, last_update)
        VALUES ('$username', '$usage_gb', NULL, NOW())
        ON DUPLICATE KEY UPDATE
        usage_gb = '$usage_gb',
        last_update = NOW()
    ";

    if ($conn->query($sql_update) === TRUE) {
        echo "Updated $username: $usage_gb GB\n";
    } else {
        echo "Error updating $username: " . $conn->error . "\n";
    }
}

$conn->close();

echo "Usage collection completed using RADIUS accounting.\n";
?>
