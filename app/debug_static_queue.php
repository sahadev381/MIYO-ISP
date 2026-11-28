<?php
require_once 'config.php';
require_once 'includes/auth.php';
require_once 'api/routeros_api.class.php';
if (!isSuperAdmin()) { die('No access'); }

header('Content-Type: text/plain');

$username  = trim($_GET['user'] ?? 'bsd_maccos');
$u_s       = $conn->real_escape_string($username);
$cust      = $conn->query("SELECT static_ip, router_nas_id FROM customers WHERE username='$u_s' LIMIT 1")->fetch_assoc();
$static_ip = $cust['static_ip'] ?? '';
$nas_id    = $cust['router_nas_id'] ?? null;

echo "Username  : $username\n";
echo "Static IP : $static_ip\n";
echo "NAS ID    : $nas_id\n\n";

$nas_list = $nas_id
    ? $conn->query("SELECT * FROM nas WHERE id=$nas_id AND status=1")->fetch_all(MYSQLI_ASSOC)
    : $conn->query("SELECT * FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);

foreach ($nas_list as $nas) {
    $nas_ip   = $nas['ip_address'];
    $api_user = $nas['api_user'];
    $api_pass = $nas['api_pass'];
    $api_port = (int)($nas['api_port'] ?? 8728);

    echo "=== NAS: $nas_ip (port $api_port) ===\n";

    $API = new RouterosAPI();
    $API->port = $api_port;
    if (!@$API->connect($nas_ip, $api_user, $api_pass)) {
        echo "CONNECT FAILED\n\n"; continue;
    }
    echo "Connected OK\n";

    /* List ALL queues */
    $queues = $API->comm('/queue/simple/print');
    echo "Total queues: " . count($queues) . "\n";
    foreach ($queues as $q) {
        echo "  Queue: name={$q['name']} target={$q['target']}\n";
    }

    /* Try add a test queue */
    echo "\nTrying to add queue '$username' target '$static_ip/32'...\n";
    $result = $API->comm('/queue/simple/add', [
        'name'      => $username,
        'target'    => $static_ip . '/32',
        'max-limit' => '100M/100M',
        'comment'   => 'ISP-test',
    ]);
    echo "Add result: ";
    print_r($result);

    /* Check errors */
    $err = $API->getError();
    echo "Error: " . ($err ?: 'none') . "\n";

    $API->disconnect();
}
echo "\nDone.\n";
