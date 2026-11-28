<?php
$p = __DIR__ . '/../../app/main_dashboard.php';
$s = file_get_contents($p);
$old = "        <div class=\"dash-panel\">\n        <div class=\"dash-panel\">\n            <div class=\"dash-panel-head\"><h3>Revenue Trend (12 months)</h3></div>";
$new = "        <div class=\"dash-panel\">\n            <div class=\"dash-panel-head\"><h3>Revenue Trend (12 months)</h3></div>";
if (strpos($s, $old) !== false) {
    $s = str_replace($old, $new, $s);
    file_put_contents($p, $s);
    echo "fixed duplicate\n";
} else {
    echo "NOT FOUND\n";
}