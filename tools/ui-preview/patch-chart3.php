<?php
$p = __DIR__ . '/../../app/main_dashboard.php';
$s = file_get_contents($p);
$s = str_replace("      labels: [],\n", "      labels: <?= json_encode(\$rev_labels ?? []) ?>,\n", $s);
$s = str_replace("        data: [],\n", "        data: <?= json_encode(\$rev_values ?? []) ?>,\n", $s);
file_put_contents($p, $s);
echo "done\n";