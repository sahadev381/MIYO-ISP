<?php
$p = 'C:/Users/us/Desktop/isp-system-installer-v1.0/isp-system-installer/app/main_dashboard.php';
$lines = file($p);
// remove the duplicate empty panel div on line 459 (index 458)
unset($lines[458]);
file_put_contents($p, implode('', $lines));
echo "done\n";