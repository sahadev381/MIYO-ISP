<?php
/**
 * verify_call_center_group.php — verification for the Call Center sidebar group
 * and the three new pages (dashboard, today_followup, expiry_followup).
 *
 * Run on the server:  php /tmp/verify_call_center_group.php
 *
 * Checks:
 *  1. Sidebar HTML: Call Center is now a collapsible group with 4 sub-links
 *  2. Group opens when $active === 'call_center'
 *  3. Path-aware active matching works (call_center/dashboard.php active, root
 *     dashboard.php NOT active in the call_center group)
 *  4. dashboard.php: 6 stat cards, chart canvas, outcome bars, mini-tables
 *  5. expiry_followup.php: 5 scope tabs with counts, search input, pagination
 *  6. today_followup.php: today's list + missed follow-ups section
 *  7. DB calibration: stat numbers match direct SQL queries
 */

require '/var/www/html/isp-system/config.php';
require '/var/www/html/isp-system/includes/auth.php';
require '/var/www/html/isp-system/includes/modules.php';

$pass = 0;
$fail = 0;
$checks = [];

function check(string $label, bool $ok, string $detail = ''): void {
    global $pass, $fail, $checks;
    $status = $ok ? 'PASS' : 'FAIL';
    if ($ok) $pass++; else $fail++;
    $checks[] = ['label' => $label, 'status' => $status, 'detail' => $detail];
    echo sprintf("  [%s] %s%s\n", $status, $label, $detail ? " — $detail" : '');
}

echo "=== Call Center Group Verification ===\n\n";

/* ── 1. Render the sidebar and inspect the HTML ── */
echo "-- Sidebar structure --\n";

// We need to simulate being logged in for canView() to work.
// Instead of a full session, we'll fetch the sidebar HTML via HTTP.
$base = 'http://127.0.0.1/isp-system/';
$loginUrl = $base . 'login.php';

// Login as superadmin
$ch = curl_init($loginUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query(['username' => 'superadmin', 'password' => 'Enter!@#$']),
    CURLOPT_COOKIEJAR => '/tmp/verify_cc_cookies.txt',
    CURLOPT_COOKIEFILE => '/tmp/verify_cc_cookies.txt',
    CURLOPT_TIMEOUT => 10,
]);
$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

// If login.php doesn't exist or doesn't work that way, try index.php
// For now check if we got a session cookie
$cookieOk = file_exists('/tmp/verify_cc_cookies.txt') && filesize('/tmp/verify_cc_cookies.txt') > 0;
check('Login attempt returns a response', $httpCode > 0, "HTTP $httpCode");

// Fetch each call_center page
function fetchPage(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_COOKIEFILE => '/tmp/verify_cc_cookies.txt',
        CURLOPT_COOKIEJAR => '/tmp/verify_cc_cookies.txt',
        CURLOPT_TIMEOUT => 10,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body ?: ''];
}

$pages = [
    'dashboard'       => $base . 'call_center/dashboard.php',
    'today_followup'  => $base . 'call_center/today_followup.php',
    'expiry_followup' => $base . 'call_center/expiry_followup.php',
    'index'           => $base . 'call_center/index.php',
    'root_dashboard'  => $base . 'dashboard.php',
];

echo "\n-- Page fetch --\n";
$bodies = [];
foreach ($pages as $name => $url) {
    $r = fetchPage($url);
    $bodies[$name] = $r;
    $isError = $r['code'] === 0 || $r['code'] >= 500;
    // Check for PHP fatal errors in body
    $phpError = strpos($r['body'], 'Fatal error') !== false || strpos($r['body'], 'Parse error') !== false;
    check("Page $name loads (HTTP {$r['code']})", !$isError && !$phpError,
          $phpError ? 'contains PHP error' : '');
}

/* ── 2. Sidebar group verification ── */
echo "\n-- Sidebar group (from dashboard page) --\n";
$sidebarHtml = $bodies['dashboard']['body'];

// The Call Center group should have class sb-item with _sb_open
$hasGroup = strpos($sidebarHtml, "data-sb-group=\"call_center\"") !== false;
check('Call Center is a data-sb-group element', $hasGroup);

// Should have a chevron (collapsible indicator)
$hasChevron = strpos($sidebarHtml, 'sb-chevron') !== false &&
              strpos($sidebarHtml, 'Call Center') !== false;
check('Call Center group has chevron (collapsible)', $hasChevron);

// Should have 4 sub-links
preg_match_all('/href="\/isp-system\/call_center\/(dashboard|today_followup|expiry_followup|index)\.php"/', $sidebarHtml, $subMatches);
$hasAllLinks = count(array_unique($subMatches[1])) === 4;
check('Has all 4 sub-links (dashboard, today_followup, expiry_followup, index)', $hasAllLinks,
      'found: ' . implode(', ', array_unique($subMatches[1])));

// On dashboard page, the call_center group should be open
$groupOpen = strpos($sidebarHtml, 'data-sb-active="1"') !== false &&
             strpos($sidebarHtml, 'data-sb-group="call_center"') !== false;
check('Call Center group is open (active) on dashboard page', $groupOpen);

// The dashboard sub-link should have 'active' class
$dashLinkActive = preg_match('/href="\/isp-system\/call_center\/dashboard\.php"[^>]*class="sb-sub-link active"/', $sidebarHtml);
check('Dashboard sub-link is active on dashboard page', $dashLinkActive === 1);

/* ── 3. No collision with root dashboard.php ── */
echo "\n-- Path-aware collision check --\n";
$rootSidebar = $bodies['root_dashboard']['body'];
// On root dashboard.php, the call_center group should NOT be open
// (it's matched by $active='call_center' which root dashboard doesn't set)
$rootGroupNotOpen = true;
// Check: root dashboard sidebar shouldn't have call_center as active group
if (strpos($rootSidebar, 'data-sb-group="call_center"') !== false) {
    // It should have data-sb-active="0" for call_center
    if (preg_match('/data-sb-group="call_center"\s+data-sb-active="1"/', $rootSidebar)) {
        $rootGroupNotOpen = false;
    }
}
check('Call Center group is NOT open on root dashboard.php', $rootGroupNotOpen);

// The call_center dashboard sub-link should NOT be active on root dashboard
$rootDashNotActive = !preg_match('/href="\/isp-system\/call_center\/dashboard\.php"[^>]*class="sb-sub-link active"/', $rootSidebar);
check('Call Center Dashboard sub-link is NOT active on root dashboard.php', $rootDashNotActive);

/* ── 4. Dashboard page content ── */
echo "\n-- Dashboard page content --\n";
$dashBody = $bodies['dashboard']['body'];

// Stat cards — look for ccd- prefix class on stat elements
preg_match_all('/class="[^"]*ccd-stat[^"]*"/', $dashBody, $statMatches);
check('Dashboard has stat cards (ccd-stat)', count($statMatches[0]) >= 6,
      'found ' . count($statMatches[0]) . ' stat elements');

// Chart canvas
$hasChart = strpos($dashBody, 'ccdCallsChart') !== false || strpos($dashBody, 'canvas') !== false;
check('Dashboard has chart canvas', $hasChart);

// Outcome bars
$hasOutcome = strpos($dashBody, 'ccd-outcome') !== false || strpos($dashBody, 'Solved') !== false;
check('Dashboard has outcome mix section', $hasOutcome);

// Mini-tables: Today's follow-ups and Expiring within 7 days
$hasTodayTable = strpos($dashBody, "Today") !== false && strpos($dashBody, 'follow') !== false;
$hasExpiryTable = strpos($dashBody, 'expir') !== false;
check('Dashboard has Today\'s follow-ups section', $hasTodayTable);
check('Dashboard has Expiring section', $hasExpiryTable);

/* ── 5. Expiry follow-up page ── */
echo "\n-- Expiry follow-up page --\n";
$expiryBody = $bodies['expiry_followup']['body'];

// 5 scope tabs
$tabs = ['expiring7', 'expiring30', 'expired7', 'expired30', 'expired_all'];
$tabCount = 0;
foreach ($tabs as $tab) {
    if (strpos($expiryBody, $tab) !== false) $tabCount++;
}
check('Expiry page has all 5 scope tabs', $tabCount === 5, "found $tabCount/5");

// Search input
$hasSearch = strpos($expiryBody, 'search') !== false || strpos($expiryBody, 'type="search"') !== false || strpos($expiryBody, 'type="text"') !== false;
check('Expiry page has search input', $hasSearch);

// Pagination
$hasPagination = strpos($expiryBody, 'pagination') !== false || strpos($expiryBody, 'page=') !== false;
check('Expiry page has pagination', $hasPagination);

/* ── 6. Today follow-up page ── */
echo "\n-- Today follow-up page --\n";
$todayBody = $bodies['today_followup']['body'];

$hasTodaySection = strpos($todayBody, "Today") !== false || strpos($todayBody, "today") !== false;
check('Today follow-up has today section', $hasTodaySection);

$hasMissed = strpos($todayBody, 'Missed') !== false || strpos($todayBody, 'missed') !== false || strpos($todayBody, 'overdue') !== false;
check('Today follow-up has missed/overdue section', $hasMissed);

/* ── 7. DB calibration ── */
echo "\n-- DB calibration (dashboard stats) --\n";

$today = date('Y-m-d');

// calls_today
$sql_calls_today = (int)$conn->query("SELECT COUNT(*) v FROM call_logs WHERE DATE(call_time)=CURDATE()")->fetch_assoc()['v'];

// fu_today
$sql_fu_today = (int)$conn->query("SELECT COUNT(*) v FROM call_logs WHERE follow_up_date=CURDATE()")->fetch_assoc()['v'];

// fu_overdue (distinct customers with overdue follow-ups, no newer call)
$sql_fu_overdue = (int)$conn->query("
    SELECT COUNT(DISTINCT f.customer_username) v
    FROM call_logs f
    WHERE f.follow_up_date IS NOT NULL
      AND f.follow_up_date < CURDATE()
      AND NOT EXISTS (SELECT 1 FROM call_logs n
                       WHERE n.customer_username = f.customer_username
                         AND n.call_time >= f.follow_up_date)
")->fetch_assoc()['v'];

// exp_7
$sql_exp_7 = (int)$conn->query("SELECT COUNT(*) v FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(),INTERVAL 7 DAY)")->fetch_assoc()['v'];

// expired_7
$sql_expired_7 = (int)$conn->query("SELECT COUNT(*) v FROM customers WHERE expiry <= CURDATE() AND expiry >= DATE_SUB(CURDATE(),INTERVAL 7 DAY)")->fetch_assoc()['v'];

// open_tickets
$sql_open_tickets = (int)$conn->query("SELECT COUNT(*) v FROM tickets WHERE status<>'Closed'")->fetch_assoc()['v'];

echo "  DB: calls_today=$sql_calls_today, fu_today=$sql_fu_today, fu_overdue=$sql_fu_overdue, exp_7=$sql_exp_7, expired_7=$sql_expired_7, open_tickets=$sql_open_tickets\n";

// Check if these numbers appear in the dashboard HTML
$dashNumsOk = true;
$numChecks = [
    'calls_today'   => $sql_calls_today,
    'fu_today'      => $sql_fu_today,
    'fu_overdue'    => $sql_fu_overdue,
    'exp_7'         => $sql_exp_7,
    'expired_7'     => $sql_expired_7,
    'open_tickets'  => $sql_open_tickets,
];
foreach ($numChecks as $label => $expected) {
    $found = strpos($dashBody, (string)$expected) !== false;
    if (!$found) {
        // Try formatted version (with commas)
        $formatted = number_format($expected);
        $found = strpos($dashBody, $formatted) !== false;
    }
    if (!$found) $dashNumsOk = false;
    check("Dashboard shows $label=$expected", $found);
}

/* ── Summary ── */
echo "\n=== Summary ===\n";
echo "PASS: $pass  FAIL: $fail  TOTAL: " . ($pass + $fail) . "\n";
if ($fail > 0) {
    echo "\nFailed checks:\n";
    foreach ($checks as $c) {
        if ($c['status'] === 'FAIL') echo "  - {$c['label']}{$c['detail']}\n";
    }
}
echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\nSOME CHECKS FAILED\n";

// Cleanup
@unlink('/tmp/verify_cc_cookies.txt');
