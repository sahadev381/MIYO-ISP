<?php
$p = __DIR__ . '/../../app/main_dashboard.php';
$s = file_get_contents($p);
$old = '        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Quick Control</h3></div>';
$new = '        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Revenue Trend (12 months)</h3></div>
            <div style="padding:14px 18px;">
                <canvas id="revChart" height="120"></canvas>
            </div>
        </div>

        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Quick Control</h3></div>';
if (strpos($s, $old) !== false) {
    $s = str_replace($old, $new, $s, $c);
    file_put_contents($p, $s);
    echo "html done ($c)\n";
} else {
    // try with the head line only
    $old2 = '            <div class="dash-panel-head"><h3>Quick Control</h3></div>';
    $new2 = '        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Revenue Trend (12 months)</h3></div>
            <div style="padding:14px 18px;">
                <canvas id="revChart" height="120"></canvas>
            </div>
        </div>

        <div class="dash-panel">
            <div class="dash-panel-head"><h3>Quick Control</h3></div>';
    if (strpos($s, $old2) !== false) {
        $s = str_replace($old2, $new2, $s, $c);
        file_put_contents($p, $s);
        echo "html done via head ($c)\n";
    } else {
        echo "NOT FOUND\n";
    }
}