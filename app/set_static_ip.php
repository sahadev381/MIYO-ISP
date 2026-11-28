<?php
require 'config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
csrf_verify();
requireAction('static_ip');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_ip'])) {

    $username  = trim($_POST['username'] ?? '');
    $static_ip = trim($_POST['static_ip'] ?? '');
    $u_s       = $conn->real_escape_string($username);

    if (!$username) { header("Location: " . $_SERVER['HTTP_REFERER']); exit; }

    if (empty($static_ip)) {
        /* Clear IP — remove from radreply and customers */
        $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Framed-IP-Address'");
        $conn->query("UPDATE customers SET static_ip=NULL WHERE username='$u_s'");

    } elseif (filter_var($static_ip, FILTER_VALIDATE_IP)) {
        $ip_s = $conn->real_escape_string($static_ip);

        /* Get OLD IP before updating — needed to remove from MikroTik address-list */
        $cust    = $conn->query("SELECT connection_type, static_ip FROM customers WHERE username='$u_s' LIMIT 1")->fetch_assoc();
        $old_ip  = trim($cust['static_ip'] ?? '');
        $ct      = $cust['connection_type'] ?? 'pppoe';

        /* Update radreply */
        $conn->query("DELETE FROM radreply WHERE username='$u_s' AND attribute='Framed-IP-Address'");
        $conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES ('$u_s','Framed-IP-Address',':=','$ip_s')");

        /* Update customers.static_ip */
        $conn->query("UPDATE customers SET static_ip='$ip_s' WHERE username='$u_s'");

        /* Sync to MikroTik */
        if ($ct === 'static' && file_exists(__DIR__ . '/includes/mikrotik_static.php')) {
            require_once 'includes/mikrotik_static.php';

            /* Remove old IP from address-lists if changed */
            if ($old_ip && $old_ip !== $static_ip) {
                mikrotik_remove_all($conn, $username, $old_ip);
            }

            /* Add new IP to whitelist + update queue */
            mikrotik_whitelist_add($conn, $username, $static_ip);
        }
    }

    header("Location: " . $_SERVER['HTTP_REFERER']);
    exit;
}
