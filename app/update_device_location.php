<?php
include "config.php";

$data=json_decode(file_get_contents("php://input"),true);

$type=$data['type'];
$id=$data['id'];
$lat=$data['lat'];
$lng=$data['lng'];

$table = ($type=="olt") ? "olts" : "splitters";

$stmt=$conn->prepare("UPDATE $table SET latitude=?, longitude=? WHERE id=?");
$stmt->bind_param("ssi",$lat,$lng,$id);
$stmt->execute();
?>
