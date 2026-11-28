<?php
require_once 'config.php';
require_once 'includes/auth.php';
require_once 'api/routeros_api.class.php';

header('Content-Type: application/json');

if (!canView('customers')) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$username = trim($_GET['user'] ?? '');
if (!$username) { echo json_encode(['error'=>'no user']); exit; }
$u_safe = $conn->real_escape_string($username);

/* ── Get customer info ── */
$has_ct = $conn->query("SHOW COLUMNS FROM customers LIKE 'connection_type'")->num_rows;
$extra  = $has_ct ? ", connection_type, static_ip, router_nas_id" : "";
$cust   = $conn->query("SELECT username $extra FROM customers WHERE username='$u_safe' LIMIT 1")->fetch_assoc();

$conn_type     = $cust['connection_type'] ?? 'pppoe';
$static_ip     = trim($cust['static_ip'] ?? '');
$router_nas_id = $cust['router_nas_id']  ?? null;

/* ══════════════════════════════════════
   STATIC USER — Simple Queue counters
══════════════════════════════════════ */
if ($conn_type === 'static' && $static_ip) {

    $nas_list = $router_nas_id
        ? $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE id=$router_nas_id AND status=1")->fetch_all(MYSQLI_ASSOC)
        : $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);

    foreach ($nas_list as $nas) {
        $nas_ip   = $nas['ip_address'];
        $api_user = $nas['api_user'] ?? '';
        $api_pass = $nas['api_pass'] ?? '';
        $api_port = (int)($nas['api_port'] ?? 8728);
        if (!$nas_ip || !$api_user) continue;

        try {
            $API = new RouterosAPI();
            $API->port = $api_port;
            if (!@$API->connect($nas_ip, $api_user, $api_pass)) continue;

            /* ── Find queue by name or target IP ── */
            $queue_id  = null;
            $queue_name= null;
            $queues    = $API->comm('/queue/simple/print');

            foreach ($queues as $q) {
                $qname      = trim($q['name']   ?? '');
                $qtarget    = trim($q['target']  ?? '');
                $qtarget_ip = explode('/', $qtarget)[0];

                $name_match   = strcasecmp($qname, $username) === 0;
                $ip_match     = ($qtarget_ip === $static_ip);
                /* Also match username with underscores vs hyphens */
                $name_match2  = strcasecmp(
                    str_replace(['-','_'], '', $qname),
                    str_replace(['-','_'], '', $username)
                ) === 0;

                if ($name_match || $ip_match || $name_match2) {
                    $queue_id   = $q['.id']  ?? null;
                    $queue_name = $qname;
                    /* Store full queue data for fallback stats */
                    $found_queue = $q;
                    break;
                }
            }

            if ($queue_id) {
                /* ── Read queue stats ── */
                /* Method 1: print stats for specific .id */
                $stats = [];
                $all_stats = $API->comm('/queue/simple/getall');
                foreach ($all_stats as $s) {
                    if (($s['.id'] ?? '') === $queue_id) { $stats = [$s]; break; }
                }

                /* Method 2: print with stats flag */
                if (empty($stats)) {
                    $all_stats = $API->comm('/queue/simple/print', ['stats' => '']);
                    foreach ($all_stats as $s) {
                        if (($s['.id'] ?? '') === $queue_id || strcasecmp($s['name'] ?? '', $username) === 0) {
                            $stats = [$s]; break;
                        }
                    }
                }

                /* Method 3: just re-print which sometimes includes counters */
                if (empty($stats)) {
                    $all_stats = $API->comm('/queue/simple/print');
                    foreach ($all_stats as $s) {
                        if (($s['.id'] ?? '') === $queue_id) { $stats = [$s]; break; }
                    }
                }

                $API->disconnect();

                $s  = $stats[0] ?? $found_queue;

                /* MikroTik queue stats 'bytes' field = "upload/download"
                   e.g. bytes=65129047621/731497468148
                   First value  = upload FROM customer (tx from customer side)
                   Second value = download TO customer (rx to customer side) */
                $bytes_raw = $s['bytes'] ?? '';
                if ($bytes_raw && strpos($bytes_raw, '/') !== false) {
                    [$b_upload, $b_download] = explode('/', $bytes_raw, 2);
                } else {
                    $b_upload   = $s['bytes-in']  ?? $s['rx-byte'] ?? 0;
                    $b_download = $s['bytes-out'] ?? $s['tx-byte'] ?? 0;
                }
                $rx = (int)$b_upload;   /* graph 'in'  = upload from customer   */
                $tx = (int)$b_download; /* graph 'out' = download to customer   */

                echo json_encode([
                    'time'   => time(),
                    'in'     => $rx,
                    'out'    => $tx,
                    'source' => 'queue',
                    'nas'    => $nas_ip,
                    'queue'  => $queue_name,
                    'fields' => array_keys($s),
                ]);
                exit;
            }

            /* No queue found — check ARP */
            $arp    = $API->comm('/ip/arp/print');
            $in_arp = false;
            foreach ($arp as $entry) {
                if (($entry['address'] ?? '') === $static_ip) { $in_arp = true; break; }
            }
            $API->disconnect();

            if ($in_arp) {
                echo json_encode([
                    'time'   => time(),
                    'in'     => 0,
                    'out'    => 0,
                    'source' => 'arp_only',
                    'nas'    => $nas_ip,
                    'note'   => 'Online but no Simple Queue found. Create queue named: ' . $username,
                ]);
                exit;
            }

        } catch (Exception $e) { continue; }
    }

    echo json_encode(['offline' => true, 'time' => time(), 'ip' => $static_ip]);
    exit;
}

/* ══════════════════════════════════════
   PPPOE USER — PPPoE interface counters
══════════════════════════════════════ */
$sess = $conn->query("
    SELECT nasipaddress FROM radacct
    WHERE username='$u_safe' AND acctstoptime IS NULL
    ORDER BY radacctid DESC LIMIT 1
")->fetch_assoc();
$session_nas_ip = $sess['nasipaddress'] ?? null;

$nas_list = [];
if ($session_nas_ip) {
    $r = $conn->query("SELECT nasname,ip_address,api_user,api_pass,api_port FROM nas
                       WHERE (nasname='$session_nas_ip' OR ip_address='$session_nas_ip') AND status=1 LIMIT 1");
    if ($r && $r->num_rows > 0) $nas_list[] = $r->fetch_assoc();
}
$all = $conn->query("SELECT nasname,ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id");
while ($row = $all->fetch_assoc()) {
    $ip = $row['ip_address'] ?: $row['nasname'];
    $exists = false;
    foreach ($nas_list as $ex) { if (($ex['ip_address']?:$ex['nasname']) === $ip) { $exists=true; break; } }
    if (!$exists) $nas_list[] = $row;
}

foreach ($nas_list as $nas_row) {
    $nas_ip   = $nas_row['ip_address'] ?: $nas_row['nasname'];
    $api_user = $nas_row['api_user']   ?? '';
    $api_pass = $nas_row['api_pass']   ?? '';
    $api_port = (int)($nas_row['api_port'] ?? 8728);
    if (!$nas_ip || !$api_user) continue;

    try {
        $API = new RouterosAPI();
        $API->port = $api_port;
        if (!@$API->connect($nas_ip, $api_user, $api_pass)) continue;

        $ifaces = $API->comm('/interface/print', ['?type' => 'pppoe-in']);
        $rx = 0; $tx = 0; $found = false;

        foreach ($ifaces as $iface) {
            $raw   = $iface['name'] ?? '';
            $clean = trim($raw, '<>');
            $bare  = preg_replace('/^pppoe-/i', '', $clean);
            if ($bare === $username || $clean === $username || $clean === 'pppoe-'.$username) {
                $rx    = (int)($iface['rx-byte'] ?? 0);
                $tx    = (int)($iface['tx-byte'] ?? 0);
                $found = true;
                break;
            }
        }
        $API->disconnect();

        if ($found) {
            echo json_encode(['time'=>time(),'in'=>$rx,'out'=>$tx,'source'=>'api','nas'=>$nas_ip]);
            exit;
        }
    } catch (Exception $e) { continue; }
}

/* Fallback: radacct */
$r = $conn->query("
    SELECT acctinputoctets, acctoutputoctets
    FROM radacct WHERE username='$u_safe' AND acctstoptime IS NULL
    ORDER BY radacctid DESC LIMIT 1
")->fetch_assoc();

if ($r) {
    echo json_encode(['time'=>time(),'in'=>(int)$r['acctinputoctets'],'out'=>(int)$r['acctoutputoctets'],'source'=>'radacct']);
} else {
    echo json_encode(['offline'=>true,'time'=>time()]);
}