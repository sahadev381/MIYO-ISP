<?php
include "config.php";

$data = json_decode(file_get_contents("php://input"), true);

if(!$data || !isset($data['path'])){
    die("Invalid data");
}

// Convert path array to JSON for storage
$path_json = json_encode($data['path']);
$distance = $data['distance'] ?? 0;

$stmt = $conn->prepare("INSERT INTO fiber_cables (path) VALUES (?)");
$stmt->bind_param("s", $path_json);
$stmt->execute();

echo "Fiber path saved!";
