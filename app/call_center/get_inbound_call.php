<?php
include '../config.php';

$q = $conn->query("
    SELECT * FROM inbound_call_events
    WHERE status='ringing'
    ORDER BY id DESC
    LIMIT 1
");

if($q->num_rows > 0){
    $row = $q->fetch_assoc();

    echo json_encode([
        "status" => "ringing",
        "number" => $row['caller_number'],
        "username" => $row['customer_username']
    ]);

    // mark as handled
    $conn->query("UPDATE inbound_call_events SET status='seen' WHERE id=".$row['id']);
} else {
    echo json_encode(["status"=>"none"]);
}
?>
