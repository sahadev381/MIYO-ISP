<?php
header('Content-Type: application/json');

// CPU cores
$cpu_cores = trim(shell_exec("nproc"));

// Load average
$load = sys_getloadavg();

// CPU usage
$cpu = shell_exec("top -bn1 | grep 'Cpu(s)'");
preg_match('/(\d+\.\d+)\s*id/', $cpu, $matches);
$cpu_usage = 100 - floatval($matches[1]);

// Memory
$mem = shell_exec("free -m");
$mem = explode("\n", $mem);
$mem = preg_split('/\s+/', $mem[1]);

$mem_total = $mem[1];
$mem_used = $mem[2];
$mem_percent = ($mem_used / $mem_total) * 100;

// Swap
$swap = preg_split('/\s+/', explode("\n", shell_exec("free -m"))[2]);
$swap_total = $swap[1];
$swap_used = $swap[2];
$swap_percent = ($swap_total > 0) ? ($swap_used / $swap_total) * 100 : 0;

// Disk
$disk_total = disk_total_space("/");
$disk_free = disk_free_space("/");
$disk_used = $disk_total - $disk_free;
$disk_percent = ($disk_used / $disk_total) * 100;

echo json_encode([
    "cpu_cores"=>$cpu_cores,
    "load"=>$load,
    "cpu_usage"=>$cpu_usage,
    "mem_total"=>$mem_total,
    "mem_percent"=>$mem_percent,
    "swap_total"=>$swap_total,
    "swap_percent"=>$swap_percent,
    "disk_total"=>round($disk_total/1024/1024/1024,2),
    "disk_percent"=>$disk_percent
]);
