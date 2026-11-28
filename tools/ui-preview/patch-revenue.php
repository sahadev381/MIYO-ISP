<?php
$p = __DIR__ . '/../../app/main_dashboard.php';
$s = file_get_contents($p);
$anchor = "\$month_revenue = \$conn->query(\"SELECT COALESCE(SUM(amount), 0) as total FROM invoices WHERE MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())\")->fetch_assoc()['total'] ?? 0;";
$add = $anchor . "\n\n// Revenue trend - last 12 months (Splynx-style chart)\n"
     . "\$rev_labels = [];\n\$rev_values = [];\n"
     . "\$rev_res = \$conn->query(\"\n"
     . "    SELECT DATE_FORMAT(created_at, '%b %Y') AS lbl,\n"
     . "           COALESCE(SUM(amount), 0) AS total\n"
     . "      FROM invoices\n"
     . "     WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)\n"
     . "     GROUP BY DATE_FORMAT(created_at, '%Y-%m'), lbl\n"
     . "     ORDER BY MIN(created_at) ASC\n"
     . "\");\n"
     . "if (\$rev_res) while (\$r = \$rev_res->fetch_assoc()) { \$rev_labels[] = \$r['lbl']; \$rev_values[] = (float)\$r['total']; }\n"
     . "if (count(\$rev_labels) < 2) { \$rev_labels = [date('M Y', strtotime('-1 month')), date('M Y')]; \$rev_values = [0.0, (float)\$month_revenue]; }";
if (strpos($s, $anchor) !== false) {
    $s = str_replace($anchor, $add, $s);
    file_put_contents($p, $s);
    echo "done\n";
} else {
    echo "ANCHOR NOT FOUND\n";
}