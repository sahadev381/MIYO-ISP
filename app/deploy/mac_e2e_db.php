<?php
/**
 * DB fixture helper for mac_e2e.sh. CLI only. Emits key=value lines.
 * All rows use the zz_e2e_mac prefix and are removed by "cleanup".
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once '/var/www/html/isp-system/config.php';
require_once '/var/www/html/isp-system/includes/mac_lock.php';

$U  = 'zz_e2e_mac';
$M1 = 'AA:BB:CC:00:00:11';
$M2 = 'AA:BB:CC:00:00:12';
$M3 = 'AA:BB:CC:00:00:13';

function wipe($conn, $U) {
    foreach (['customers', 'radacct', 'radcheck'] as $t) {
        $st = $conn->prepare("DELETE FROM $t WHERE username=?");
        $st->bind_param('s', $U);
        $st->execute();
        $st->close();
    }
}

function add_session($conn, $U, $mac) {
    $uniq = substr(md5($U . microtime(true) . random_int(1, 99999)), 0, 32);
    $st = $conn->prepare("INSERT INTO radacct
        (acctsessionid, acctuniqueid, username, nasipaddress,
         acctstarttime, acctupdatetime, acctstoptime, calledstationid, callingstationid)
        VALUES (?, ?, ?, '10.0.0.1', NOW(), NOW(), NULL, '', ?)");
    $sid = 'zz' . substr($uniq, 0, 12);
    $st->bind_param('ssss', $sid, $uniq, $U, $mac);
    $st->execute();
    $st->close();
    return (int)$conn->insert_id;
}

function close_sessions($conn, $U) {
    $st = $conn->prepare("UPDATE radacct SET acctstoptime=NOW()
                          WHERE username=? AND acctstoptime IS NULL");
    $st->bind_param('s', $U);
    $st->execute();
    $st->close();
}

function emit_state($conn, $U) {
    $st = mac_lock_state($conn, $U);
    $row = ['mac_lock' => null, 'mac_lock_rearm_id' => null, 'mac_address' => null];
    $q = $conn->prepare("SELECT mac_lock, mac_lock_rearm_id, mac_address FROM customers WHERE username=?");
    $q->bind_param('s', $U);
    $q->execute();
    if ($r = $q->get_result()->fetch_assoc()) $row = $r;
    $q->close();

    $s = $conn->prepare("SELECT COUNT(*) AS c, MAX(radacctid) AS mx
                         FROM radacct WHERE username=? AND acctstoptime IS NULL");
    $s->bind_param('s', $U);
    $s->execute();
    $agg = $s->get_result()->fetch_assoc();
    $s->close();

    echo 'found='         . ($st['found'] ? 1 : 0) . "\n";
    echo 'armed='         . ($st['armed'] ? 1 : 0) . "\n";
    echo 'stored='        . ($st['stored'] ?? '') . "\n";
    echo 'radcheck='      . ($st['radcheck'] ?? '') . "\n";
    echo 'rearm='         . (int)$st['rearm_id'] . "\n";
    echo 'mac_lock='      . (int)$row['mac_lock'] . "\n";
    echo 'rearm_col='     . (int)($row['mac_lock_rearm_id'] ?? 0) . "\n";
    echo 'open_sessions=' . (int)$agg['c'] . "\n";
    echo 'max_session='   . (int)($agg['mx'] ?? 0) . "\n";
}

$cmd = $argv[1] ?? '';
switch ($cmd) {
    case 'cleanup':
        wipe($conn, $U);
        echo "ok=1\n";
        break;

    case 'setup':
        wipe($conn, $U);
        $cols = [];
        $r = $conn->query("SHOW COLUMNS FROM customers");
        while ($c = $r->fetch_assoc()) {
            if (stripos($c['Extra'], 'auto_increment') === false) $cols[] = $c['Field'];
        }
        $templateId = (int)$conn->query("SELECT id FROM customers ORDER BY id LIMIT 1")->fetch_assoc()['id'];
        $ov = ['username' => $U, 'mac_address' => null, 'mac_lock' => 1,
               'mac_lock_rearm_id' => null, 'status' => 'active', 'connection_type' => 'pppoe'];
        $names = []; $exprs = [];
        foreach ($cols as $c) {
            $names[] = "`$c`";
            $exprs[] = array_key_exists($c, $ov)
                ? ($ov[$c] === null ? 'NULL' : "'" . $conn->real_escape_string((string)$ov[$c]) . "'")
                : "`$c`";
        }
        $sql = "INSERT INTO customers (" . implode(',', $names) . ")
                SELECT " . implode(',', $exprs) . " FROM customers WHERE id=" . $templateId;
        if ($conn->query($sql) === false) { echo "ok=0\nerr=" . $conn->error . "\n"; exit(1); }
        $id = add_session($conn, $U, $M1);
        echo "ok=1\nsession=$id\nmac1=$M1\nmac2=$M2\nmac3=$M3\n";
        break;

    case 'newmac':
        $mac = $argv[2] ?? '';
        if (!in_array($mac, [$M2, $M3], true)) { echo "ok=0\nerr=bad mac\n"; exit(1); }
        close_sessions($conn, $U);
        $id = add_session($conn, $U, $mac);
        echo "ok=1\nsession=$id\nmac=$mac\n";
        break;

    case 'state':
        emit_state($conn, $U);
        break;

    case 'cron':
        $res = liveMacAutoLock($conn, $U);
        echo 'action=' . $res['action'] . "\n";
        echo 'action_mac=' . ($res['mac'] ?? '') . "\n";
        emit_state($conn, $U);
        break;

    default:
        echo "ok=0\nerr=unknown command\n";
        exit(1);
}

exit(0);
