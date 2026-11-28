<?php

require('config.php');
//require('radius.php');
require('mikrotik_multi.php');

$routers = getAllRouters($conn);

$output = [];

foreach ($routers as $r) {
    $output[] = getRouterTraffic($r);
}

// Active users
//$users = getActiveUsers($conn);

echo json_encode([
    "routers" => $output,
//    "users" => $users
]);
