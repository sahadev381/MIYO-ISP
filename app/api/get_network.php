<?php
include '../config.php';

$olts = [];
$splitters = [];
$customers = [];
$fibers = [];

$res = mysqli_query($conn, "SELECT * FROM olts");
while($row = mysqli_fetch_assoc($res)) $olts[] = $row;

$res = mysqli_query($conn, "SELECT * FROM splitters");
while($row = mysqli_fetch_assoc($res)) $splitters[] = $row;

$res = mysqli_query($conn, "SELECT * FROM customers");
while($row = mysqli_fetch_assoc($res)) $customers[] = $row;

$res = mysqli_query($conn, "SELECT * FROM fiber_lines");
while($row = mysqli_fetch_assoc($res)) $fibers[] = $row;

echo json_encode([
    "olts"=>$olts,
    "splitters"=>$splitters,
    "customers"=>$customers,
    "fibers"=>$fibers
]);
?>
