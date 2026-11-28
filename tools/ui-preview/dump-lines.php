<?php
$lines = file('C:/Users/us/Desktop/isp-system-installer-v1.0/isp-system-installer/app/main_dashboard.php');
for ($i=457; $i<466; $i++) echo ($i+1) . ': [' . rtrim($lines[$i]) . ']' . PHP_EOL;