<?php
require('api/routeros_api.class.php');

function getAllRouters($conn) {
    $res = $conn->query("SELECT * FROM nas");
    return $res->fetch_all(MYSQLI_ASSOC);
}

function getRouterTraffic($router) {

    $API = new RouterosAPI();
    $API->timeout = 2;


try {
    if ($API->connect($router['nasname'], $router['api_user'], $router['api_pass'])) {

        $data = $API->comm("/interface/monitor-traffic", [
      //      "interface" => "ether1", // or dynamic later
	    "interface" => $router['wan_interface'],
	    "once" => ""
        ]);

        $API->disconnect();

        return [
            "name" => $router['shortname'],
          //  "ip" => $router['nasname'],
            "rx" => $data[0]['rx-bits-per-second'],
            "tx" => $data[0]['tx-bits-per-second'],
            "status" => "UP"
        ];
    } else {

    return [
        "name" => $router['shortname'],
      //  "ip" => $router['nasname'],
        "rx" => 0,
        "tx" => 0,
        "status" => "DOWN"
    ];
    }
    } catch (Exception $e) {
        // Catch any exception (like timeout)
        return [
            "name" => $router['shortname'],
    //        "ip" => $router['nasname'],
            "rx" => 0,
            "tx" => 0,
            "status" => "DOWN"
        ];
    }
}
?>
