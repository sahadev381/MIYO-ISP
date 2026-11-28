<?php
include 'config.php';
include 'includes/genieacs_api.php';

header('Content-Type: application/json');

// 1. Database Details
$db_online = (isset($conn) && !$conn->connect_error);
$db_uptime = 0;
$db_version = "Unknown";
if($db_online) {
    $uptime_res = $conn->query("SHOW STATUS LIKE 'Uptime'");
    $db_uptime = $uptime_res->fetch_assoc()['Value'] ?? 0;
    $ver_res = $conn->query("SELECT VERSION() as ver");
    $db_version = $ver_res->fetch_assoc()['ver'] ?? "N/A";
}

/* Compact uptime. The old code emitted round($seconds/3600, 1) . " hours",
   which read as "3.4 hours" — a decimal hour is not a thing anyone wants to
   parse. Days/hours/minutes instead. */
$u = (int) $db_uptime;
$d = intdiv($u, 86400);
$h = intdiv($u % 86400, 3600);
$m = intdiv($u % 3600, 60);
if ($d > 0)      { $db_uptime_txt = "{$d}d {$h}h"; }
elseif ($h > 0)  { $db_uptime_txt = "{$h}h {$m}m"; }
else             { $db_uptime_txt = "{$m}m"; }

/* The packaging suffix ("-0ubuntu0.2.04.4") is noise on a dashboard and was
   what pushed the value into collision with its label. Keep the full string
   for the tooltip. */
$db_version_short = preg_replace('/[-+].*$/', '', $db_version);

// 2. FreeRADIUS Details
$radius_process = shell_exec("pgrep freeradius || pgrep radiusd");
$radius_online = !empty($radius_process);
// Stats for today
$auth_ok = $conn->query("SELECT COUNT(*) as c FROM radpostauth WHERE reply='Access-Accept' AND DATE(authdate)=CURDATE()")->fetch_assoc()['c'] ?? 0;
$auth_fail = $conn->query("SELECT COUNT(*) as c FROM radpostauth WHERE reply='Access-Reject' AND DATE(authdate)=CURDATE()")->fetch_assoc()['c'] ?? 0;

// 3. GenieACS Details
$acs_test = genieacs_request("/devices?_limit=1");
$acs_online = (isset($acs_test) && !isset($acs_test['error']));
$acs_tasks = genieacs_request("/tasks?_limit=1"); // Check if task queue is moving
$pending_tasks = is_array($acs_tasks) ? count($acs_tasks) : 0;

// 4. System Info (Server)
/* Everything below is Linux-only (sys_getloadavg, nproc, free, uptime). On a
   non-Linux dev host the whole endpoint used to 500 and the dashboard's
   Infrastructure Monitor lost its data — degrade to nulls instead. */
$cpu_load = null; $cpu_pct = null; $mem_usage = null; $sys_uptime = null;
$cores = null;
if (function_exists('sys_getloadavg')) {
    $load = sys_getloadavg();

    /* sys_getloadavg() gives the raw 1-minute load average (e.g. 0.14697265625),
       which is NOT a percentage. The dashboard printed it verbatim and used it as
       a bar width, so the bar rendered at 0.15% — effectively invisible. Report the
       tidy load figure and a genuine utilisation percentage derived from the core
       count. */
    $cores = (int) @shell_exec('nproc');
    if ($cores < 1) { $cores = 1; }
    $cpu_load = round((float) $load[0], 2);
    $cpu_pct  = min(100.0, round(($load[0] / $cores) * 100, 1));

    $mem_info = shell_exec("free -m");
    $mem_lines = explode("\n", (string) $mem_info);
    $mem_stats = preg_split('/\s+/', $mem_lines[1] ?? '');
    $mem_usage = (isset($mem_stats[2], $mem_stats[1]) && $mem_stats[1] > 0)
        ? round(($mem_stats[2] / $mem_stats[1]) * 100, 1)
        : 0;

    /* `uptime -p` returns "up 3 hours, 18 minutes". The UI already prefixes "Up",
       so strip the redundant lead-in. */
    $sys_uptime = trim((string) shell_exec("uptime -p"));
    $sys_uptime = preg_replace('/^up\s+/i', '', $sys_uptime);
}

echo json_encode([
    'database' => [
        'status' => $db_online,
        'uptime' => $db_uptime_txt,
        'version' => $db_version_short,
        'version_full' => $db_version
    ],
    'radius' => [
        'status' => $radius_online,
        'success_today' => $auth_ok,
        'failed_today' => $auth_fail
    ],
    'acs' => [
        'status' => $acs_online,
        'pending_tasks' => $pending_tasks
    ],
    'system' => [
        'cpu_load' => $cpu_load,
        'cpu_pct' => $cpu_pct,
        'cores' => $cores,
        'mem_usage' => $mem_usage,
        'uptime' => $sys_uptime
    ]
]);
