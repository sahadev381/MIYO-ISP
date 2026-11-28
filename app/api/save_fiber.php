<?php
include '../config.php';

$data = json_decode(file_get_contents("php://input"), true);

if(!isset($data['name']) || !isset($data['coordinates'])){
    echo json_encode(["status"=>"error","message"=>"Invalid data"]);
    exit;
}

$name = mysqli_real_escape_string($conn, $data['name']);
$coordinates = mysqli_real_escape_string($conn, json_encode($data['coordinates']));

$query = "INSERT INTO fiber_lines (name, coordinates) VALUES ('$name','$coordinates')";
if(mysqli_query($conn, $query)){
    echo json_encode(["status"=>"success"]);
}else{
    echo json_encode(["status"=>"error","message"=>mysqli_error($conn)]);
}
?>
