<?php
include 'config.php'; // your DB connection

// Get all usernames from radacct for today
$sql = "SELECT username, acctstarttime, acctstoptime, acctinputoctets, acctoutputoctets 
        FROM radacct 
        WHERE acctstoptime IS NOT NULL 
        ORDER BY acctstarttime ASC";

$result = $conn->query($sql);

if(!$result) {
    die("Query failed: " . $conn->error);
}

foreach($result as $row) {
    $username = $conn->real_escape_string($row['username']);
    $date = $row['acctstarttime'];
    $usage_mb = ($row['acctinputoctets'] + $row['acctoutputoctets']) / 1048576; // bytes to MB

    // Optional: Avoid duplicates
    $check = $conn->query("SELECT id FROM usage_logs WHERE username='$username' AND date='$date'");
    if($check->num_rows == 0) {
        $conn->query("INSERT INTO usage_logs (username, date, usage_mb) 
                      VALUES ('$username', '$date', '$usage_mb')");
    }
}

echo "Usage logs updated from radacct!";
