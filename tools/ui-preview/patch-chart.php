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
    $s = str_replace($old, $new, $s);
    file_put_contents($p, $s);
    echo "html done\n";
} else {
    echo "HTML ANCHOR NOT FOUND\n";
}

// Add Chart.js + render script before the existing jQuery script tag
$old2 = '<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>';
$new2 = '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>';
if (strpos($s, $old2) !== false) {
    $s = file_get_contents($p);
    $s = str_replace($old2, $new2, $s);
    // append chart render before </script> of updateMonitor? Instead append a new script block before footer include
    $anchor = '<?php include \'includes/footer.php\'; ?>';
    $chart = "<script>\n(function(){\n"
           . "  var el = document.getElementById('revChart');\n"
           . "  if (!el || typeof Chart === 'undefined') return;\n"
           . "  var css = getComputedStyle(document.documentElement);\n"
           . "  var gridC = css.getPropertyValue('--border-color').trim() || '#e2e8f0';\n"
           . "  var textC = css.getPropertyValue('--text-muted').trim() || '#94a3b8';\n"
           . "  new Chart(el, {\n"
           . "    type: 'line',\n"
           . "    data: {\n"
           . "      labels: " . json_encode($rev_labels ?? []) . ",\n"
           . "      datasets: [{\n"
           . "        label: 'Revenue',\n"
           . "        data: " . json_encode($rev_values ?? []) . ",\n"
           . "        borderColor: '#2563eb',\n"
           . "        backgroundColor: 'rgba(37,99,235,.12)',\n"
           . "        fill: true,\n"
           . "        tension: 0.35,\n"
           . "        pointRadius: 3,\n"
           . "        pointBackgroundColor: '#2563eb'\n"
           . "      }]\n"
           . "    },\n"
           . "    options: {\n"
           . "      responsive: true,\n"
           . "      maintainAspectRatio: false,\n"
           . "      plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => 'Rs ' + c.parsed.y.toLocaleString() } } },\n"
           . "      scales: {\n"
           . "        x: { grid: { display: false }, ticks: { font: { size: 10 }, color: textC, maxRotation: 45 } },\n"
           . "        y: { beginAtZero: true, grid: { color: gridC }, ticks: { font: { size: 10 }, color: textC, callback: v => 'Rs ' + v.toLocaleString() } }\n"
           . "      }\n"
           . "    }\n"
           . "  });\n"
           . "})();\n"
           . "</script>\n";
    $s = str_replace($anchor, $chart . $anchor, $s);
    file_put_contents($p, $s);
    echo "script done\n";
} else {
    echo "jQuery ANCHOR NOT FOUND\n";
}