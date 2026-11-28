<?php
include 'config.php';
include 'includes/olt_detect.php';

$users = $conn->query("SELECT username, onu_serial FROM customers WHERE onu_serial IS NOT NULL");

while($u = $users->fetch_assoc()){

    $onu_loc = detectOnuPort($u['onu_serial']);

    if($onu_loc){
        $stmt = $conn->prepare("UPDATE customers SET detected_frame=?, detected_slot=?, detected_pon=? WHERE username=?");
        $stmt->bind_param("sssi", $onu_loc['frame'], $onu_loc['slot'], $onu_loc['pon'], $u['username']);
        $stmt->execute();
    }
}

echo "ONU detection complete.";
