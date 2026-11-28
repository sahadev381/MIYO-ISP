<?php
require 'config.php';

/* =========================
   CREATE IP POOL
========================= */
if (isset($_POST['create_pool'])) {

    $pool = $_POST['pool_name'];
    $start = $_POST['start_ip'];
    $end = $_POST['end_ip'];

    // Save pool in radippool table (if using FreeRADIUS pool system)
    $stmt = $conn->prepare("INSERT INTO radippool (pool_name, start_ip, end_ip) VALUES (?, ?, ?)");
    $stmt->bind_param("sss", $pool, $start, $end);
    $stmt->execute();
}

/* =========================
   ASSIGN STATIC IP
========================= */
if (isset($_POST['assign_static'])) {

    $username = $_POST['username'];
    $ip = $_POST['static_ip'];

    if (filter_var($ip, FILTER_VALIDATE_IP)) {

        $stmt = $conn->prepare("SELECT * FROM radreply WHERE username=? AND attribute='Framed-IP-Address'");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;

        if ($exists) {
            $stmt = $conn->prepare("UPDATE radreply SET value=? WHERE username=? AND attribute='Framed-IP-Address'");
            $stmt->bind_param("ss", $ip, $username);
            $stmt->execute();
        } else {
            $stmt = $conn->prepare("INSERT INTO radreply (username, attribute, op, value)
                                    VALUES (?, 'Framed-IP-Address', ':=', ?)");
            $stmt->bind_param("ss", $username, $ip);
            $stmt->execute();
        }
    }
}

/* =========================
   AUTO BACK
========================= */
header("Location: ip_management.php");
exit;
?>
