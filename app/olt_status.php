<?php
include 'config.php';
include 'includes/auth.php';
requireView('olt');

header('Content-Type: application/json');

// Function to get SNMP status of OLT
function getOltStatus($ip, $community='public', $timeout=1000000){
    $status = 'offline';
    $oid = ".1.3.6.1.2.1.1.3.0"; // sysUpTime OID
    try {
        $uptime = @snmpget($ip, $community, $oid, $timeout);
        if($uptime !== false && !empty($uptime)){
            $status = 'online';
        }
    } catch (Exception $e){
        $status = 'offline';
    }
    return $status;
}

$olts = [];
$result = $conn->query("SELECT * FROM olts ORDER BY name");

while($row = $result->fetch_assoc()){
    // Use the SNMP community from DB if set, default to 'public'
    $community = $row['snmp_community'] ?? 'public';
    $status = getOltStatus($row['ip'], $community);

    $olts[] = [
        'id' => $row['id'],
        'name' => $row['name'],
        'ip' => $row['ip'],
        'latitude' => $row['latitude'],
        'longitude' => $row['longitude'],
        'brand' => $row['brand'] ?? '',
        'snmp_version' => $row['snmp_version'] ?? 'v2c',
        'status' => $status
    ];
}

echo json_encode($olts);
?>
