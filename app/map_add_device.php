<?php
include "config.php";
include "includes/auth.php";

/* JSON endpoint — must not be reachable anonymously. */
if (!canAdd('map')) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'Forbidden: missing Add permission for the Fiber Map.']);
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);
if (!is_array($data)) { $data = []; }

$type = $data['type'] ?? '';
$name = $data['name'] ?? '';
$lat  = $data['lat'] ?? 0;
$lng  = $data['lng'] ?? 0;

if($type=="olt"){

$sql="INSERT INTO olts (name, latitude, longitude) VALUES (?,?,?)";

$stmt=$conn->prepare($sql);
$stmt->bind_param("sdd",$name,$lat,$lng);

if($stmt->execute()){
echo "OLT added";
}else{
echo "SQL ERROR";
}

}

if($type=="splitter"){

$sql="INSERT INTO splitters (name, latitude, longitude) VALUES (?,?,?)";

$stmt=$conn->prepare($sql);
$stmt->bind_param("sdd",$name,$lat,$lng);

if($stmt->execute()){
echo "Splitter added";
}else{
echo "SQL ERROR";
}

}

?>
