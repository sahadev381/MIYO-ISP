<?php
require_once 'config.php';
require_once 'includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/radius_renew.php';
csrf_verify();
if (!class_exists('Logger')) { require_once 'includes/logger.php'; }
if (isset($conn)) Logger::setDB($conn);
require_once 'includes/mac_lock.php';
require_once 'includes/genieacs_api.php';
require_once 'includes/tr069_pppoe.php';

requireView('customers');
requireModule('customers');

$page_title = "Customer Profile";
$active     = "users";
$active_tab = $_GET['tab'] ?? 'overview';

/* ── Fetch user ─────────────────────────────────────── */
$username_raw = $_GET['user'] ?? '';
if (!$username_raw) { header("Location: users.php"); exit; }
$username = $conn->real_escape_string($username_raw);
$user     = $conn->query("SELECT * FROM customers WHERE username='$username'")->fetch_assoc();
if (!$user) die("User not found");

/* ── Branch name ────────────────────────────────────── */
$branch_row  = $conn->query("SELECT name FROM branches WHERE id=" . (int)$user['branch_id'])->fetch_assoc();
$branch_name = $branch_row['name'] ?? 'N/A';

/* ── Branch access guard ────────────────────────────── */
if (!isSuperAdmin() && $user['branch_id'] != $_SESSION['branch_id']) {
    die("Access Denied — This customer does not belong to your branch.");
}

/* ── Plan ───────────────────────────────────────────── */
$plan = $user['plan_id']
    ? $conn->query("SELECT * FROM plans WHERE id=" . (int)$user['plan_id'])->fetch_assoc()
    : null;

/* ── Customer type ───────────────────────────────────── */
$has_ctype  = $conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows > 0;
$cust_type  = null;
if ($has_ctype && !empty($user['customer_type_id'])) {
    $cust_type = $conn->query("SELECT id, name, color, status FROM customer_types WHERE id = "
        . (int)$user['customer_type_id'] . " LIMIT 1")->fetch_assoc();
}

/* All plans for quick plan change dropdown */
$all_plans = $conn->query("SELECT id,name,speed,price FROM plans ORDER BY price ASC")->fetch_all(MYSQLI_ASSOC);

/* ── Toggle invoice status ──────────────────────────── */
if (isset($_GET['toggle_status'])) {
    $inv_id    = (int)$_GET['toggle_status'];
    $invoice   = $conn->query("SELECT status FROM invoices WHERE id='$inv_id' AND username='$username'")->fetch_assoc();
    if ($invoice) {
        $new_status = ($invoice['status'] === 'paid') ? 'credit' : 'paid';
        $conn->query("UPDATE invoices SET status='$new_status' WHERE id='$inv_id'");
    }
    header("Location: user_view.php?user=$username&tab=invoice");
    exit;
}

/* ── MAC lock / unlock ──────────────────────────────── */
$mac_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['username'])) {
    /* Always operate on the already-validated customer from the URL, never on
       an arbitrary username from the POST body. The raw value goes to the
       prepared-statement helpers; the escaped one stays for legacy raw SQL. */
    $uname = $username;
    if (isset($_POST['unlock_pppoe'])) {
        requireAction('mac_lock');
        /* Unlock must RE-ARM auto-lock, not disable it. The old handler set
           customers.mac_lock=0, which permanently disarmed the account —
           the next MAC the customer connected from was never locked again.
           mac_lock_unlock_rearm() clears the binding and records the sessions
           that were already online, so the NEXT new connection gets locked. */
        $r = mac_lock_unlock_rearm($conn, $username_raw);
        $mac_msg = ($r['ok'] ? 'success:' : 'danger:') . $r['message'];
    }
    if (isset($_POST['lock_pppoe'])) {
        requireAction('mac_lock');
        $mac_to_lock = '';
        $sess = $conn->query("SELECT callingstationid FROM radacct WHERE username='$uname' AND acctstoptime IS NULL AND callingstationid!='' ORDER BY radacctid DESC LIMIT 1");
        if ($sess && $sess->num_rows > 0) $mac_to_lock = $sess->fetch_assoc()['callingstationid'];
        else {
            $hist = $conn->query("SELECT callingstationid FROM radacct WHERE username='$uname' AND callingstationid!='' ORDER BY radacctid DESC LIMIT 1");
            if ($hist && $hist->num_rows > 0) $mac_to_lock = $hist->fetch_assoc()['callingstationid'];
        }
        $norm = mac_lock_normalize($mac_to_lock);
        if ($norm !== null && mac_lock_apply($conn, $username_raw, $norm)) {
            /* mac_lock_apply() already clears any pending re-arm marker. */
            $conn->query("UPDATE customers SET mac_lock=1 WHERE username='$uname'");
            $mac_msg = "success:MAC locked to $norm";
        } else {
            $mac_msg = "danger:No MAC address history found.";
        }
    }
}

/* ── Disconnect ─────────────────────────────────────── */
$pppoe_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['disconnect'])) {
    requireAction('disconnect');
    $uname = $conn->real_escape_string($_POST['username']);
    $nas   = $conn->query("SELECT * FROM nas WHERE status=1 LIMIT 1")->fetch_assoc();
    if ($nas) {
        $cmd  = "echo 'User-Name = {$uname}' | /usr/bin/radclient -x {$nas['ip_address']}:3799 disconnect {$nas['secret']} 2>&1";
        $out  = shell_exec($cmd);
        $pppoe_msg = "success:Disconnect command sent.";
    } else {
        $pppoe_msg = "danger:No active NAS found.";
    }
}

/* ── Grace system ─────────────────────────────────────────────
   Rules:
   1. Only 1 grace per billing cycle (grace_used flag)
   2. Grace days stored in grace_days_given — deducted on next renew
   3. Auto-reset when customer renews (expiry > grace_expiry_before)
─────────────────────────────────────────────────────────────── */

/* Load grace state */
$grace_row  = $conn->query("
    SELECT grace_used, grace_days_given, grace_given_at, grace_expiry_before, expiry
    FROM customers WHERE username='$username' LIMIT 1
")->fetch_assoc();
$grace_used_flag = (int)($grace_row['grace_used']      ?? 0);
$grace_days_db   = (int)($grace_row['grace_days_given'] ?? 0);
$grace_given_at  = $grace_row['grace_given_at']         ?? null;
$grace_error     = '';
$grace_ok_msg    = '';

/* Base date the grace days are added to: current expiry when it is still in
   the future, otherwise today. Mirrors applyGraceDays() exactly. */
$grace_cur_expiry = $grace_row['expiry'] ?? date('Y-m-d');
$grace_base_date  = (strtotime($grace_cur_expiry) > time()) ? $grace_cur_expiry : date('Y-m-d');
$grace_base_past  = !(strtotime($grace_cur_expiry) > time());

/* Configured default grace days (system_config.grace_default_days, fallback 3) */
$grace_default_days = 3;
$gcfg = $conn->query("SELECT config_value FROM system_config
                      WHERE config_key='grace_default_days' LIMIT 1");
if ($gcfg && $gcfg->num_rows > 0) {
    $gd = (int)$gcfg->fetch_assoc()['config_value'];
    if ($gd >= 1 && $gd <= 30) $grace_default_days = $gd;
}

/* Auto-reset: if customer renewed after grace was given, clear the flag */
if ($grace_used_flag && !empty($grace_row['grace_expiry_before']) && !empty($grace_row['expiry'])) {
    if ($grace_row['expiry'] > $grace_row['grace_expiry_before']) {
        $conn->query("UPDATE customers SET grace_used=0,grace_days_given=0,
            grace_given_at=NULL,grace_expiry_before=NULL WHERE username='$username'");
        $grace_used_flag = 0;
        $grace_days_db   = 0;
        $grace_given_at  = null;
    }
}

/* Helper: give grace (1-per-cycle enforced) */
function applyGraceDays($conn, $username, $days) {
    /* $username must be the RAW PPPoE name: radius_apply_renewal() escapes it
       itself. Callers used to pass the already-escaped value, which got
       double-escaped here and broke usernames containing a quote. */
    $days = max(1, min(30, (int)$days));
    $u    = $conn->real_escape_string($username);

    /* on_hold is absent on some older schemas — stay tolerant. */
    $has_hold = $conn->query("SHOW COLUMNS FROM customers LIKE 'on_hold'")->num_rows > 0;
    $hold_col = $has_hold ? ', on_hold' : '';

    /* Re-read fresh to avoid race */
    $row = $conn->query("SELECT expiry, grace_used$hold_col FROM customers WHERE username='$u' LIMIT 1")->fetch_assoc();
    if (!$row) return ['ok'=>false, 'msg'=>'Customer not found.'];

    if ((int)($row['grace_used'] ?? 0) === 1) {
        return ['ok'=>false, 'msg'=>'Grace already given this billing cycle. Customer must renew first.'];
    }

    /* A genuine hold carries Auth-Type := Reject and pushes expiry ten years
       out. Extending it either leaves the reject in place (grace does nothing)
       or clears it while on_hold stays set (UI and RADIUS disagree). Require
       an unhold first — that is the action that actually restores service. */
    if ($has_hold && (int)($row['on_hold'] ?? 0) === 1) {
        return ['ok'=>false, 'msg'=>'This account is on hold. Unhold it before granting grace.'];
    }

    $cur_expiry = $row['expiry'] ?? date('Y-m-d');
    /* Base: current expiry if future, else today */
    $base   = (strtotime($cur_expiry) > time()) ? $cur_expiry : date('Y-m-d');
    $new_ex = date('Y-m-d', strtotime("$base +{$days} days"));

    /* Grace is a short renewal — clear the expired/blocked flags too, or the
       account stays marked blocked in lists after being extended. */
    $conn->query("UPDATE customers SET
        expiry='$new_ex',
        status='active',
        blocked=0,
        grace_used=1,
        grace_days_given=$days,
        grace_given_at=NOW(),
        grace_expiry_before='$cur_expiry'
        WHERE username='$u'");

    /* Canonical Expiration + removal of any stale Auth-Type := Reject. The
       old code only upserted Expiration, so an inactive/blocked customer
       granted grace stayed hard-rejected in FreeRADIUS. Grace runs to the end
       of the day, matching the manual end-date tab's 23:59:59 cut-off. */
    $rs = radius_apply_renewal($conn, (string)$username, $new_ex, '23:59:59');
    if (!$rs['ok']) {
        error_log('user_view.php grace: RADIUS renewal failed for ' . $username
                . ' — ' . ($rs['error'] ?? 'unknown'));
    }

    /* Log */
    if (class_exists('Logger')) {
        Logger::activity(
            $_SESSION['user_id'] ?? 0,
            $_SESSION['username'] ?? 'admin',
            'Customer', 'GRACE', (string)$username,
            "Granted {$days}-day grace. New expiry: $new_ex (was: $cur_expiry)"
        );
    }

    return ['ok'=>true, 'days'=>$days, 'new_ex'=>$new_ex];
}

/* Handle grace3 POST (quick 3-day button) */
if (isset($_POST['grace3']) && canEdit('customers') && canAction('grace')) {
    $res = applyGraceDays($conn, $username_raw, 3);
    if ($res['ok']) {
        /* Re-load grace state for display */
        $grace_used_flag = 1; $grace_days_db = 3; $grace_given_at = date('Y-m-d H:i:s');
        $grace_ok_msg = "✅ 3-day grace granted. New expiry: <strong>{$res['new_ex']}</strong>";
    } else {
        $grace_error = $res['msg'];
    }
}

/* Handle admin_grace POST (custom days, manual entry up to 30) */
if (isset($_POST['admin_grace']) && canEdit('customers') && canAction('grace')) {
    $req_days = (int)($_POST['grace_days'] ?? 3);
    $res = applyGraceDays($conn, $username_raw, $req_days);
    if ($res['ok']) {
        $grace_used_flag = 1; $grace_days_db = $res['days']; $grace_given_at = date('Y-m-d H:i:s');
        $grace_ok_msg = "✅ {$res['days']}-day grace granted. New expiry: <strong>{$res['new_ex']}</strong>";
    } else {
        $grace_error = $res['msg'];
    }
}

/* Refresh $user expiry after grace change */
if ($grace_ok_msg) {
    $user = array_merge($user,
        $conn->query("SELECT expiry,grace_used,grace_days_given,grace_given_at,grace_expiry_before
            FROM customers WHERE username='$username' LIMIT 1")->fetch_assoc() ?? []
    );
}

/* ── Quick Plan Change ── */
if (isset($_POST['quick_plan_change']) && canEdit('customers') && canAction('change_plan')) {
    $new_plan_id = (int)$_POST['new_plan_id'];
    $np = $conn->query("SELECT * FROM plans WHERE id=$new_plan_id")->fetch_assoc();
    if ($np) {
        $np_speed = $conn->real_escape_string($np['speed']);
        $u_safe   = $conn->real_escape_string($username);
        /* Update plan */
        $conn->query("UPDATE customers SET plan_id=$new_plan_id WHERE username='$u_safe'");
        /* Update RADIUS speed */
        $conn->query("DELETE FROM radreply WHERE username='$u_safe' AND attribute='Mikrotik-Rate-Limit'");
        $conn->query("INSERT INTO radreply (username,attribute,op,value) VALUES ('$u_safe','Mikrotik-Rate-Limit',':=','$np_speed')");
        /* Log */
        if (class_exists('Logger'))
            Logger::activity($_SESSION['user_id']??0, $_SESSION['username']??'admin',
                'Customer','PLAN_CHANGE',$username,
                "Plan changed to: {$np['name']} ({$np['speed']})");
        /* Reload */
        $user = $conn->query("SELECT * FROM customers WHERE username='$u_safe'")->fetch_assoc();
        $plan = $np;
    }
    header("Location: user_view.php?user=".urlencode($username)."&tab=overview&plan_changed=1");
    exit;
}

/* ── Hold / Unhold Account ── */
if (isset($_POST['toggle_hold']) && canEdit('customers') && canAction('hold')) {
    require_once 'api/routeros_api.class.php';
    $u_s     = $conn->real_escape_string($username);
    $on_hold = (int)($user['on_hold'] ?? 0);

    if ($on_hold) {
        /* ── UNHOLD ── restore expiry: snapshot + days held ── */
        $hold_date   = $user['hold_date']            ?? date('Y-m-d');
        $snap_expiry = $user['hold_expiry_snapshot'] ?? $user['expiry'];
        $days_held   = (int)((strtotime(date('Y-m-d')) - strtotime($hold_date)) / 86400);
        $new_expiry  = date('Y-m-d', strtotime($snap_expiry) + $days_held * 86400);

        /* Restore customer status to active. Clear blocked too — the account
           may have been marked blocked by cron before the hold was applied. */
        $conn->query("UPDATE customers SET
            on_hold=0, hold_date=NULL, hold_expiry_snapshot=NULL,
            expiry='$new_expiry', status='active', blocked=0
            WHERE username='$u_s'");

        /* Restore RADIUS through the shared renewal helper: canonical
           Expiration plus deletion of EVERY Auth-Type row. The old code
           deleted only value='Reject', so a differently-cased or duplicate
           reject survived and the customer stayed offline after unhold. */
        $rs = radius_apply_renewal($conn, (string)$username_raw, $new_expiry);
        if (!$rs['ok']) {
            error_log('user_view.php unhold: RADIUS renewal failed for ' . $username_raw
                    . ' — ' . ($rs['error'] ?? 'unknown'));
        }

        $user['on_hold'] = 0;
        $user['expiry']  = $new_expiry;
        $hold_msg  = "Account unheld. Expiry extended to <strong>$new_expiry</strong> (+{$days_held} days). User can now reconnect.";
        $hold_type = 'success';

    } else {
        /* ── HOLD ── freeze expiry + block RADIUS + disconnect active session ── */
        $today      = date('Y-m-d');
        $cur_expiry = $user['expiry'] ?? $today;
        $days_left  = max(0, (int)ceil((strtotime($cur_expiry) - time()) / 86400));

        /* Save hold info — push customers.expiry far future so cron_block_expired skips them */
        $far_expiry = date('Y-m-d', strtotime('+10 years'));
        $conn->query("UPDATE customers SET
            on_hold=1, hold_date='$today', hold_expiry_snapshot='$cur_expiry',
            expiry='$far_expiry', status='active', blocked=0
            WHERE username='$u_s'");

        /* Block RADIUS auth while held: Auth-Type = Reject */
        $conn->query("DELETE FROM radcheck WHERE username='$u_s' AND attribute='Auth-Type'");
        $conn->query("INSERT INTO radcheck (username,attribute,op,value)
            VALUES ('$u_s','Auth-Type',':=','Reject')");

        /* Set Expiration far in future so cron_block_expired won't touch them */
        $far_future = date('d M Y 08:00:00', strtotime('+10 years'));
        $conn->query("DELETE FROM radcheck WHERE username='$u_s' AND attribute='Expiration'");
        $conn->query("INSERT INTO radcheck (username,attribute,op,value)
            VALUES ('$u_s','Expiration',':=','$far_future')");

        /* Disconnect active PPPoE session — try ALL NAS devices */
        $all_nas = $conn->query("SELECT nasname,ip_address,api_user,api_pass,api_port,secret FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);

        /* First: find which NAS has the user from radacct */
        $sess_nas = $conn->query("SELECT nasipaddress FROM radacct WHERE username='$u_s' AND acctstoptime IS NULL ORDER BY radacctid DESC LIMIT 1")->fetch_assoc();
        $session_nas_ip = $sess_nas['nasipaddress'] ?? null;

        /* Sort: put the known NAS first */
        if ($session_nas_ip) {
            usort($all_nas, function($a, $b) use ($session_nas_ip) {
                $a_ip = $a['ip_address'] ?: $a['nasname'];
                $b_ip = $b['ip_address'] ?: $b['nasname'];
                return ($a_ip === $session_nas_ip) ? -1 : (($b_ip === $session_nas_ip) ? 1 : 0);
            });
        }

        $disconnected = false;
        foreach ($all_nas as $nas_row) {
            if ($disconnected) break;
            $nas_ip   = $nas_row['ip_address'] ?: $nas_row['nasname'];
            $api_user = $nas_row['api_user']  ?? '';
            $api_pass = $nas_row['api_pass']  ?? '';
            $api_port = (int)($nas_row['api_port'] ?? 8728);
            if (!$nas_ip || !$api_user) continue;
            try {
                $API = new RouterosAPI();
                $API->port = $api_port;
                if (@$API->connect($nas_ip, $api_user, $api_pass)) {
                    $active = $API->comm('/ppp/active/print', ['?name' => $username]);
                    foreach ($active as $sess) {
                        if (!empty($sess['.id'])) {
                            $API->comm('/ppp/active/remove', ['.id' => $sess['.id']]);
                            $disconnected = true;
                        }
                    }
                    $API->disconnect();
                }
            } catch (Exception $e) {}
        }

        /* Fallback: radclient CoA on all NAS */
        if (!$disconnected) {
            foreach ($all_nas as $nas_row) {
                $nas_ip = $nas_row['ip_address'] ?: $nas_row['nasname'];
                $secret = $nas_row['secret'] ?? '';
                if ($nas_ip && $secret)
                    @exec("echo 'User-Name = {$username}' | /usr/bin/radclient -x {$nas_ip}:3799 disconnect {$secret} 2>&1");
            }
        }

        $user['on_hold']              = 1;
        $user['hold_date']            = $today;
        $user['hold_expiry_snapshot'] = $cur_expiry;
        $hold_msg  = "Account is ON HOLD. {$days_left} days remaining (frozen). Session disconnected — user cannot reconnect until unhold.";
        $hold_type = 'warning';
    }

    if (class_exists('Logger'))
        Logger::activity($_SESSION['user_id']??0, $_SESSION['username']??'admin',
            'Customer', $on_hold ? 'UNHOLD' : 'HOLD', $username, $hold_msg);
}

/* ── Save Connection Type + NAS ── */
if (isset($_POST['save_connection_type']) && canEdit('customers') && canAction('conn_type')) {
    $u_s = $conn->real_escape_string($username);
    $ct  = in_array($_POST['connection_type']??'pppoe',['pppoe','static']) ? $_POST['connection_type'] : 'pppoe';
    $rn  = ($_POST['router_nas_id']??'') !== '' ? (int)$_POST['router_nas_id'] : null;
    $rn_sql = $rn ? $rn : 'NULL';

    $has_ct = $conn->query("SHOW COLUMNS FROM customers LIKE 'connection_type'")->num_rows;
    if ($has_ct) {
        $conn->query("UPDATE customers SET connection_type='$ct', router_nas_id=$rn_sql WHERE username='$u_s'");
        $user['connection_type'] = $ct;
        $user['router_nas_id']   = $rn;
    }

    /* ── NAS restriction via radcheck NAS-IP-Address ── */
    /* Remove existing NAS restriction first */
    $conn->query("DELETE FROM radcheck WHERE username='$u_s' AND attribute='NAS-IP-Address'");

    if ($rn) {
        /* Get NAS IP and add to radcheck */
        $nas_row = $conn->query("SELECT nasname, ip_address FROM nas WHERE id=$rn LIMIT 1")->fetch_assoc();
        $nas_ip  = $nas_row['ip_address'] ?: $nas_row['nasname'];
        if ($nas_ip) {
            $nas_ip_s = $conn->real_escape_string($nas_ip);
            $conn->query("INSERT INTO radcheck (username,attribute,op,value)
                          VALUES ('$u_s','NAS-IP-Address','==','$nas_ip_s')");
        }
    }
    /* If $rn is null/empty — no NAS-IP-Address in radcheck = allow all NAS */

    if (class_exists('Logger'))
        Logger::activity($_SESSION['user_id']??0, $_SESSION['username']??'admin',
            'Customer','UPDATE',$username,
            "Connection: $ct, NAS: " . ($rn ?? 'any'));

    /* Auto-sync to MikroTik for static users */
    if (file_exists(__DIR__ . '/includes/mikrotik_static.php')) {
        require_once 'includes/mikrotik_static.php';
        $sip_now = $user['static_ip'] ?? '';
        if ($ct === 'static' && $sip_now)
            mikrotik_whitelist_add($conn, $username, $sip_now);
        elseif ($ct === 'pppoe')
            mikrotik_remove_all($conn, $username);
    }
}

/* ── Inline Location Edit ── */
if (isset($_POST['inline_location']) && canEdit('customers')) {
    $lat  = trim($_POST['latitude']  ?? '');
    $lng  = trim($_POST['longitude'] ?? '');
    $u_s  = $conn->real_escape_string($username);
    $lat_s= $conn->real_escape_string($lat);
    $lng_s= $conn->real_escape_string($lng);
    $conn->query("UPDATE customers SET latitude='$lat_s', longitude='$lng_s' WHERE username='$u_s'");
    $user['latitude']  = $lat;
    $user['longitude'] = $lng;
    if (class_exists('Logger'))
        Logger::activity($_SESSION['user_id']??0, $_SESSION['username']??'admin',
            'Customer','LOCATION',$username,"Location set: $lat, $lng");
    $loc_msg = 'Location updated.';
}

/* ── Save Notes ── */
if (isset($_POST['save_notes']) && canEdit('customers')) {
    $notes_val = $conn->real_escape_string(trim($_POST['notes'] ?? ''));
    $u_s       = $conn->real_escape_string($username);
    $conn->query("UPDATE customers SET notes='$notes_val' WHERE username='$u_s'");
    $user['notes'] = trim($_POST['notes'] ?? '');
    $notes_msg = 'Notes saved.';
}

/* ── Toggle Portal Access ── */
if (isset($_POST['toggle_portal']) && canEdit('customers')) {
    $u_s        = $conn->real_escape_string($username);
    $cur_portal = (int)($user['portal_enabled'] ?? 1);
    $new_portal = $cur_portal ? 0 : 1;
    $conn->query("UPDATE customers SET portal_enabled=$new_portal WHERE username='$u_s'");
    $user['portal_enabled'] = $new_portal;
    $portal_msg = $new_portal ? 'Portal access enabled.' : 'Portal access disabled.';
}

/* ── Set Portal Password ── */
if (isset($_POST['set_portal_password']) && canEdit('customers')) {
    $pp  = trim($_POST['portal_password'] ?? '');
    $pp2 = trim($_POST['portal_password2'] ?? '');
    $u_s = $conn->real_escape_string($username);
    if (strlen($pp) < 6) {
        $portal_msg = 'Portal password must be at least 6 characters.';
        $portal_msg_type = 'danger';
    } elseif ($pp !== $pp2) {
        $portal_msg = 'Passwords do not match.';
        $portal_msg_type = 'danger';
    } else {
        $hashed = $conn->real_escape_string(password_hash($pp, PASSWORD_DEFAULT));
        $conn->query("UPDATE customers SET portal_password='$hashed' WHERE username='$u_s'");
        $portal_msg = 'Portal password set successfully.';
        $portal_msg_type = 'success';
    }
}

/* ── Clear Portal Password (revert to PPPoE) ── */
if (isset($_POST['clear_portal_password']) && canEdit('customers')) {
    $u_s = $conn->real_escape_string($username);
    $conn->query("UPDATE customers SET portal_password=NULL WHERE username='$u_s'");
    $user['portal_password'] = null;
    $portal_msg = 'Portal password cleared — PPPoE password will be used.';
    $portal_msg_type = 'success';
}

/* ── Inline Change Password ── */
if (isset($_POST['inline_change_password']) && canEdit('customers') && canAction('change_password')) {
    $new_pw = trim($_POST['new_password'] ?? '');
    $confirm_pw = trim($_POST['confirm_password'] ?? '');
    if (strlen($new_pw) < 6) {
        $pw_msg = 'Password must be at least 6 characters.';
        $pw_type = 'danger';
    } elseif ($new_pw !== $confirm_pw) {
        $pw_msg = 'Passwords do not match.';
        $pw_type = 'danger';
    } else {
        $u_safe = $conn->real_escape_string($username);
        $new_pw_safe = $conn->real_escape_string($new_pw);
        /* Update radcheck Cleartext-Password */
        $exists = $conn->query("SELECT id FROM radcheck WHERE username='$u_safe' AND attribute='Cleartext-Password'")->num_rows > 0;
        if ($exists)
            $conn->query("UPDATE radcheck SET value='$new_pw_safe' WHERE username='$u_safe' AND attribute='Cleartext-Password'");
        else
            $conn->query("INSERT INTO radcheck (username,attribute,op,value) VALUES ('$u_safe','Cleartext-Password',':=','$new_pw_safe')");
        if (class_exists('Logger'))
            Logger::activity($_SESSION['user_id']??0, $_SESSION['username']??'admin',
                'Customer','PASSWORD_CHANGE', $username, 'Password changed via user view');
        $pw_msg = 'Password changed successfully.';
        $pw_type = 'success';
    }
}

/* ── Inline Change Expiry ── */
if (isset($_POST['inline_change_expiry']) && canEdit('customers') && canAction('change_expiry')) {
    $expiry = trim($_POST['expiry'] ?? '');
    if (empty($expiry)) {
        $exp_msg  = 'Please choose an expiry date.';
        $exp_type = 'danger';
    } else {
        $timestamp = strtotime($expiry . ' 23:59:59');
        if (!$timestamp) {
            $exp_msg  = 'Invalid expiry date format.';
            $exp_type = 'danger';
        } else {
            $u_safe   = $conn->real_escape_string($username);
            $exp_safe = $conn->real_escape_string($expiry);

            /* Extend the account and clear any block so the user can reconnect */
            $conn->query("UPDATE customers SET expiry='$exp_safe', status='active', blocked=0 WHERE username='$u_safe'");

            /* One helper now owns the canonical Expiration format and the
               Auth-Type cleanup for every expiry/renewal path in the app.
               This tab grants service through the end of the chosen day. */
            $rs = radius_apply_renewal($conn, (string)$username_raw, $expiry, '23:59:59');
            if (!$rs['ok']) {
                error_log('user_view.php inline expiry: RADIUS renewal failed for ' . $username_raw
                        . ' — ' . ($rs['error'] ?? 'unknown'));
            }

            /* ── Static user: move from blacklist → whitelist on MikroTik ── */
            $ct  = $user['connection_type'] ?? 'pppoe';
            $sip = trim($user['static_ip'] ?? '');
            if ($ct === 'static' && $sip) {
                require_once 'api/routeros_api.class.php';
                $nas_id   = (int)($user['router_nas_id'] ?? 0);
                $nas_list = $nas_id
                    ? $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE id=$nas_id AND status=1")->fetch_all(MYSQLI_ASSOC)
                    : $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);
                foreach ($nas_list as $nas) {
                    try {
                        $API = new RouterosAPI();
                        $API->port = (int)($nas['api_port'] ?? 8728);
                        if (!@$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) continue;
                        $bl = $API->comm('/ip/firewall/address-list/print', ['?address' => $sip, '?list' => 'isp_blacklist']);
                        foreach ($bl as $e) if (!empty($e['.id'])) $API->comm('/ip/firewall/address-list/remove', ['.id' => $e['.id']]);
                        $wl = $API->comm('/ip/firewall/address-list/print', ['?address' => $sip, '?list' => 'isp_whitelist']);
                        if (empty($wl))
                            $API->comm('/ip/firewall/address-list/add', ['address' => $sip, 'list' => 'isp_whitelist', 'comment' => $username]);
                        $API->disconnect();
                        break;
                    } catch (Exception $e) { @$API->disconnect(); }
                }
                if (file_exists(__DIR__ . '/includes/mikrotik_static.php')) {
                    require_once 'includes/mikrotik_static.php';
                    if (function_exists('mikrotik_whitelist_add')) mikrotik_whitelist_add($conn, $username, $sip);
                }
            }

            if (class_exists('Logger'))
                Logger::activity($_SESSION['user_id'] ?? 0, $_SESSION['username'] ?? 'admin',
                    'Customer', 'EXPIRY_CHANGE', $username, "Expiry changed to $expiry via user view");

            /* Reflect the new value so the modal re-prefills with it */
            $user['expiry']  = $expiry;
            $user['status']  = 'active';
            $user['blocked'] = 0;
            $exp_msg  = 'Expiry updated successfully.';
            $exp_type = 'success';
        }
    }
}

/* ── Delete user ────────────────────────────────────── */
if (isset($_GET['del']) && canEdit('customers') && canAction('delete_customer')) {
    $uname = $conn->real_escape_string($_GET['del']);
    $nas   = $conn->query("SELECT * FROM nas WHERE status=1 LIMIT 1")->fetch_assoc();
    if ($nas) exec("echo 'User-Name = {$uname}' | /usr/bin/radclient -x {$nas['ip_address']}:3799 disconnect {$nas['secret']} 2>&1");
    $conn->begin_transaction();
    try {
        foreach (['radacct','radreply','radcheck','radusergroup','customers'] as $t)
            $conn->query("DELETE FROM $t WHERE username='$uname'");
        $conn->commit();
        Logger::log('Customer','DELETE',$uname,"Customer deleted: $uname");
        header("Location: users.php?msg=deleted"); exit;
    } catch (Exception $e) { $conn->rollback(); die("Delete failed"); }
}

/* ── Delete invoice (before HTML so header() works) ── */
if (isset($_GET['del_inv']) && canEdit('financial')) {
    $inv_id  = (int)$_GET['del_inv'];
    $inv     = $conn->query("SELECT * FROM invoices WHERE id=$inv_id AND username='$username'")->fetch_assoc();
    if ($inv) {
        $iu    = $conn->real_escape_string($inv['username']);
        $imo   = (int)$inv['months'];
        $iam   = (float)$inv['amount'];
        $iadm  = $conn->real_escape_string(trim($inv['admin'] ?? ''));
        if ($iadm !== '')
            $conn->query("UPDATE admins SET balance=balance+$iam WHERE username='$iadm'");
        $conn->query("DELETE FROM payments_log WHERE invoice_id=$inv_id");
        $conn->query("DELETE FROM invoices WHERE id=$inv_id");
        $rc = $conn->query("SELECT id FROM recharge WHERE username='$iu' ORDER BY id DESC LIMIT 1");
        if ($rc && $rc->num_rows > 0) {
            $rcid = (int)$rc->fetch_assoc()['id'];
            $conn->query("DELETE FROM recharge WHERE id=$rcid");
        }
        if ($imo > 0) {
            $ip = $conn->query("SELECT p.validity FROM customers c JOIN plans p ON c.plan_id=p.id WHERE c.username='$iu' LIMIT 1")->fetch_assoc();
            if ($ip && (int)$ip['validity'] > 0)
                $conn->query("UPDATE customers SET expiry=DATE_SUB(expiry,INTERVAL ".((int)$ip['validity']*$imo)." DAY) WHERE username='$iu'");
        }
    }
    header("Location: user_view.php?user=".urlencode($username)."&tab=invoice");
    exit;
}

/* ── Current session ────────────────────────────────── */
$session_res = $conn->query("
    SELECT *,
    IF(acctstoptime IS NULL, TIMESTAMPDIFF(SECOND,acctstarttime,NOW()), acctsessiontime) AS session_seconds
    FROM radacct WHERE username='$username'
    ORDER BY acctstarttime DESC LIMIT 1
");
$session = ($session_res && $session_res->num_rows > 0) ? $session_res->fetch_assoc() : null;
/* Only auto-lock MAC for PPPoE users */
$uv_conn_type = $user['connection_type'] ?? 'pppoe';
if ($uv_conn_type === 'pppoe' && $session && empty($session['acctstoptime']))
    liveMacAutoLock($conn, $username_raw);

$is_online = $session && empty($session['acctstoptime']);

/* ── Last seen ──────────────────────────────────────── */
$ls_res   = $conn->query("SELECT acctstoptime FROM radacct WHERE username='$username' AND acctstoptime IS NOT NULL ORDER BY acctstoptime DESC LIMIT 1");
$last_seen = ($ls_res && $ls_res->num_rows > 0) ? $ls_res->fetch_assoc()['acctstoptime'] : null;

/* ── Expiry / remaining days ────────────────────────────────────────────
   Single business rule: a customer is EXPIRED from 00:00 on the expiry
   date, i.e.  expiry <= today  (date-only comparison).

   The previous version compared new DateTime() — now, including the time
   of day — against midnight of the expiry date, so a customer expiring
   today flipped to "Expired" at 00:01 while the user list still said
   "0d left" and FreeRADIUS still served them the normal pool. All three
   now use the same boundary; keep them in sync with:
     - mods-config/sql/main/mysql/queries.conf :: authorize_reply_query
     - cron_block_expired.php
     - users.php                                                                 */
$remaining_days = 0;
$is_expired     = false;
if (!empty($user['expiry'])) {
    $today_d  = new DateTime(date('Y-m-d'));
    $expiry_d = new DateTime(date('Y-m-d', strtotime($user['expiry'])));
    $diff     = (int)$today_d->diff($expiry_d)->days;
    $remaining_days = ($expiry_d >= $today_d) ? $diff : -$diff;
    $is_expired     = ($expiry_d <= $today_d);
}

/* ── Static IP / Pool ───────────────────────────────── */
$static_ip_res = $conn->prepare("SELECT value FROM radreply WHERE username=? AND attribute='Framed-IP-Address'");
$static_ip_res->bind_param("s", $username); $static_ip_res->execute();
$existing_ip   = $static_ip_res->get_result()->fetch_assoc()['value'] ?? '';

$pool_res = $conn->prepare("SELECT value FROM radreply WHERE username=? AND attribute='Framed-Pool'");
$pool_res->bind_param("s", $username); $pool_res->execute();
$current_pool  = $pool_res->get_result()->fetch_assoc()['value'] ?? '';

/* The EXPIRED pool is injected at auth time by FreeRADIUS
   (authorize_reply_query -> Framed-Pool=EXPIRED) so it never appears in
   radreply. Surface it explicitly, otherwise an expired customer looks
   like they have no pool while their session is actually on 10.10.10.x.

   Mirrors the RADIUS rule exactly: expiry <= CURDATE(), date-only, so a
   customer whose expiry is today already counts as expired. */
$in_expired_pool = !empty($user['expiry'])
    && $user['expiry'] <= date('Y-m-d')
    && (($user['status'] ?? '') !== 'inactive')
    && empty($user['on_hold']);
/* Ensure ip_pools table exists then load pools */
$conn->query("CREATE TABLE IF NOT EXISTS `ip_pools` (
    `id` int AUTO_INCREMENT PRIMARY KEY,
    `pool_name` varchar(100) NOT NULL UNIQUE,
    `start_ip` varchar(45) NOT NULL DEFAULT '',
    `end_ip` varchar(45) NOT NULL DEFAULT '',
    `description` varchar(255) DEFAULT NULL,
    `created_at` timestamp DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pools = $conn->query("SELECT pool_name FROM ip_pools ORDER BY pool_name");

/* ── MAC lock status ────────────────────────────────── */
$mac_lock_res = $conn->query("SELECT value FROM radcheck WHERE username='$username' AND attribute='Calling-Station-Id' LIMIT 1");
$mac_lock     = ($mac_lock_res && $mac_lock_res->num_rows > 0) ? $mac_lock_res->fetch_assoc()['value'] : null;
/* True while an Unlock has re-armed auto-lock and we are still waiting for
   the customer's next (new) connection to become the new locked MAC. */
$mac_state   = mac_lock_state($conn, $username_raw);
$mac_waiting = ($mac_state['found'] && $mac_state['armed'] && $mac_state['rearm_id'] > 0);

/* ── ONU / OLT info ─────────────────────────────────── */
if (isset($_POST['refresh_onu'])) {
    $onu_loc = detectOnuPort($user['onu_serial']);
    if ($onu_loc) {
        $conn->query("UPDATE customers SET detected_frame='{$onu_loc['frame']}', detected_slot='{$onu_loc['slot']}', detected_pon='{$onu_loc['pon']}' WHERE username='$username'");
        $user['detected_frame'] = $onu_loc['frame'];
        $user['detected_slot']  = $onu_loc['slot'];
        $user['detected_pon']   = $onu_loc['pon'];
    }
}
$pon_port     = isset($user['detected_frame']) ? $user['detected_frame'].'/'.$user['detected_slot'].'/'.$user['detected_pon'] : 'N/A';
$olt_data     = ($pon_port !== 'N/A') ? $conn->query("SELECT olt_id FROM olt_ports WHERE pon_port='$pon_port' LIMIT 1")->fetch_assoc() : null;
$splitter_data= ($olt_data['olt_id'] ?? null) ? $conn->query("SELECT * FROM splitters WHERE olt_id='{$olt_data['olt_id']}' LIMIT 1")->fetch_assoc() : null;

/* ── GenieACS device ────────────────────────────────── */
$genieacsDevice = null;
$target_serial  = strtoupper(trim($user['onu_serial'] ?? ''));
if (!empty($target_serial)) {
    $devices = genieacs_request("/devices?_limit=1000&_sort=-_lastInform", "GET");
    if (is_array($devices)) {
        foreach ($devices as $d) {
            if (strtoupper(trim($d['_deviceId']['_SerialNumber'] ?? '')) === $target_serial) {
                if (empty($user['tr069_device_id'])) {
                    $stmt = $conn->prepare("UPDATE customers SET tr069_device_id=? WHERE username=?");
                    $stmt->bind_param("ss", $d['_id'], $username); $stmt->execute();
                }
                $user['tr069_device_id'] = $d['_id'];
                $genieacsDevice = $d;
                break;
            }
        }
    }
}

/* ── TR-069 actions ─────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deviceId'])) {
    $deviceId = $_POST['deviceId'];
    if (isset($_POST['reboot'])) {
        genieacs_request("/devices/$deviceId/tasks", "POST", ["name" => "reboot"]);
    }
    if (isset($_POST['setwifi']) || isset($_POST['setwifi_noreboot'])) {
        $params = [];
        $ssid = $_POST['ssid'] ?? ''; $pass = $_POST['wifi_pass'] ?? '';
        if ($ssid) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID", $ssid, "xsd:string"];
        if ($pass) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.PreSharedKey.1.KeyPassphrase", $pass, "xsd:string"];
        foreach ([2,3,4,5,11] as $slot) {
            if (!empty($_POST["ssid_$slot"])) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.$slot.SSID", $_POST["ssid_$slot"], "xsd:string"];
            if (!empty($_POST["wifi_pass_$slot"])) $params[] = ["InternetGatewayDevice.LANDevice.1.WLANConfiguration.$slot.PreSharedKey.1.KeyPassphrase", $_POST["wifi_pass_$slot"], "xsd:string"];
        }
        genieacs_request("/devices/$deviceId/tasks", "POST", ["name"=>"setParameterValues","parameterValues"=>$params]);
        if (isset($_POST['setwifi'])) genieacs_request("/devices/$deviceId/tasks","POST",["name"=>"reboot"]);
        $stmt = $conn->prepare("UPDATE customers SET wifi_ssid=?, wifi_password=? WHERE tr069_device_id=?");
        $stmt->bind_param("sss", $ssid, $pass, $deviceId); $stmt->execute();
    }
}

/* ── Helper ─────────────────────────────────────────── */
function fbytes($b) {
    if (!$b) return "0 B";
    if ($b >= 1073741824) return round($b/1073741824,2).' GB';
    if ($b >= 1048576)    return round($b/1048576,2).' MB';
    if ($b >= 1024)       return round($b/1024,2).' KB';
    return $b.' B';
}

include 'includes/header.php';
include 'includes/sidebar.php';
include 'includes/topbar.php';
?>

<style>
/* ── User View Page Styles ──────────────────────────── */
.uv-wrap        { padding:18px 10px; }

/* Top profile hero */
.uv-hero {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:16px;
    padding:20px 24px;
    display:flex;
    align-items:center;
    gap:20px;
    margin-bottom:20px;
    box-shadow:var(--ds-shadow-md);
    flex-wrap:wrap;
}
.uv-avatar {
    width:64px; height:64px;
    border-radius:50%;
    background:linear-gradient(135deg, var(--ds-accent), var(--ds-violet));
    display:flex; align-items:center; justify-content:center;
    font-size:26px; font-weight:700; color:var(--ds-ink-inverse);
    flex-shrink:0;
}
.uv-hero-info { flex:1; min-width:200px; }
.uv-hero-info h2 { margin:0; font-size:20px; color:var(--ds-ink); }
.uv-hero-info p  { margin:4px 0 0; color:var(--ds-ink-3); font-size:13px; }
.uv-hero-badges  { display:flex; gap:8px; flex-wrap:wrap; margin-top:8px; }
.uv-hero-actions { display:flex; gap:8px; flex-wrap:wrap; margin-left:auto; }

/* Status pill */
.pill {
    display:inline-flex; align-items:center; gap:5px;
    padding:4px 12px; border-radius:20px;
    font-size:11px; font-weight:700; text-transform:uppercase;
}
.pill-online  { background:var(--ds-success-soft); color:var(--ds-success); }
.pill-offline { background:var(--ds-surface-2); color:var(--ds-ink-3); }
.pill-active  { background:var(--ds-brand-soft); color:var(--ds-brand); }
.pill-expired { background:var(--ds-danger-soft); color:var(--ds-danger); }
.pill-warning { background:var(--ds-warning-soft); color:var(--ds-warning); }

/* Tabs nav */
.uv-tabs {
    display:flex; gap:4px; flex-wrap:wrap;
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:12px;
    padding:6px;
    margin-bottom:20px;
    box-shadow:var(--ds-shadow-md);
}
.uv-tab {
    display:inline-flex; align-items:center; gap:7px;
    padding:8px 14px;
    border-radius:8px;
    border:none;
    background:transparent;
    color:var(--ds-ink-3);
    font-size:13px; font-weight:500;
    cursor:pointer;
    text-decoration:none;
    transition:all 0.2s;
    white-space:nowrap;
}
.uv-tab:hover  { background:var(--ds-table-hover); color:var(--ds-ink); }
.uv-tab.active { background:var(--ds-accent); color:var(--ds-ink-inverse); }
.uv-tab i      { font-size:13px; }

/* Info cards grid */
.uv-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(300px, 1fr)); gap:18px; }

/* Card */
.uv-card {
    background:var(--ds-surface);
    border:1px solid var(--ds-line);
    border-radius:14px;
    overflow:hidden;
    box-shadow:var(--ds-shadow-md);
}
.uv-card-head {
    display:flex; align-items:center; justify-content:space-between;
    padding:13px 18px;
    border-bottom:1px solid var(--ds-line);
    font-weight:600; font-size:14px;
    color:var(--ds-ink);
}
.uv-card-head i { margin-right:8px; }
.uv-card-body   { padding:6px 0; }

/* Info row */
.uv-row {
    display:flex; align-items:center;
    padding:10px 18px;
    border-bottom:1px solid var(--ds-line);
    gap:10px;
    font-size:13px;
}
.uv-row:last-child { border-bottom:none; }
.uv-row-label {
    color:var(--ds-ink-3);
    font-weight:500;
    min-width:130px;
    display:flex; align-items:center; gap:7px;
    flex-shrink:0;
}
.uv-row-label i { width:14px; text-align:center; color:var(--ds-ink-3); }
.uv-row-value   { color:var(--ds-ink); font-weight:600; flex:1; word-break:break-all; }

/* Action bar in card head */
.uv-head-actions { display:flex; gap:6px; }
.uv-icon-btn {
    width:28px; height:28px; border-radius:7px;
    display:inline-flex; align-items:center; justify-content:center;
    border:none; cursor:pointer; font-size:12px;
    text-decoration:none; transition:all 0.2s;
}
.uv-icon-btn:hover { transform:translateY(-1px); filter:brightness(0.9); }
.uib-blue   { background:var(--ds-brand-soft); color:var(--ds-brand); }
.uib-green  { background:var(--ds-success-soft); color:var(--ds-success); }
.uib-red    { background:var(--ds-danger-soft); color:var(--ds-danger); }
.uib-yellow { background:var(--ds-warning-soft); color:var(--ds-warning); }
.uib-purple { background:var(--ds-violet-soft); color:var(--ds-violet); }
.uib-gray   { background:var(--ds-table-hover); color:var(--ds-ink-3); }

/* Stat bar (data usage) */
.stat-row { padding:12px 18px; }
.stat-label { display:flex; justify-content:space-between; font-size:12px; margin-bottom:5px; color:var(--ds-ink-3); }
.stat-bar   { height:7px; background:var(--ds-line); border-radius:10px; overflow:hidden; }
.stat-fill  { height:100%; border-radius:10px; transition:width 0.6s ease; }

/* Session timer */
.session-live {
    font-family:monospace; font-size:20px; font-weight:700;
    color:var(--ds-success); letter-spacing:2px;
}

/* Alert */
.uv-alert {
    padding:10px 16px; border-radius:10px; margin-bottom:14px;
    font-size:13px; display:flex; align-items:center; gap:10px;
    border:1px solid;
}
.uva-success { background:color-mix(in srgb, var(--ds-success) 10%, transparent); color:var(--ds-success); border-color:color-mix(in srgb, var(--ds-success) 25%, transparent); }
.uva-danger  { background:color-mix(in srgb, var(--ds-danger) 10%, transparent);  color:var(--ds-danger);  border-color:color-mix(in srgb, var(--ds-danger) 25%, transparent); }
.uva-info    { background:color-mix(in srgb, var(--ds-accent) 10%, transparent);  color:var(--ds-accent);  border-color:color-mix(in srgb, var(--ds-accent) 25%, transparent); }

/* Action dropdown */
.uv-dropdown { position:relative; }
.uv-dropdown-menu {
    display:none; position:absolute; right:0; top:110%;
    background:var(--ds-surface); border:1px solid var(--ds-line);
    border-radius:10px; box-shadow:var(--ds-shadow-lg);
    min-width:190px; z-index:500; overflow:hidden;
}
.uv-dropdown-menu a,
.uv-dropdown-menu button {
    display:flex; align-items:center; gap:10px;
    padding:11px 16px; text-decoration:none;
    color:var(--ds-ink); font-size:13px;
    border:none; background:none; width:100%; cursor:pointer;
    transition:background 0.15s;
}
.uv-dropdown-menu a:hover,
.uv-dropdown-menu button:hover { background:var(--ds-table-hover); }
.uv-dropdown-menu .divider { border-top:1px solid var(--ds-line); margin:4px 0; }
.uv-dropdown-menu .item-danger { color:var(--ds-danger) !important; }
.uv-dropdown.open .uv-dropdown-menu { display:block; }

@media (max-width: 768px) {
    .uv-grid { grid-template-columns:1fr; }
    .uv-tabs { overflow-x:auto; flex-wrap:nowrap; }
    .uv-hero { flex-direction:column; align-items:flex-start; }
    .uv-hero-actions { margin-left:0; }
}
</style>

<div class="main" role="main">
<div class="uv-wrap">

<?php if (!empty($hold_msg ?? '')): ?>
<div style="padding:11px 16px;border-radius:10px;margin-bottom:14px;font-size:13px;
    display:flex;align-items:center;gap:10px;border:1px solid;
    background:<?= ($hold_type??'success')==='warning' ? 'color-mix(in srgb, var(--ds-warning) 9%, transparent)' : 'color-mix(in srgb, var(--ds-success) 9%, transparent)' ?>;
    color:<?= ($hold_type??'success')==='warning' ? 'var(--ds-warning)' : 'var(--ds-success)' ?>;
    border-color:<?= ($hold_type??'success')==='warning' ? 'color-mix(in srgb, var(--ds-warning) 30%, transparent)' : 'color-mix(in srgb, var(--ds-success) 25%, transparent)' ?>;">
    <i class="fa fa-<?= ($hold_type??'success')==='warning' ? 'pause-circle' : 'play-circle' ?>"></i>
    <span><?= $hold_msg ?></span>
</div>
<?php endif; ?>

<?php
/* ── Alert helper ───────────────────────────────────── */
function showAlert($raw, $prefix='') {
    if (!$raw) return;
    [$type, $text] = explode(':', $raw, 2);
    $icon = $type === 'success' ? 'check-circle' : 'circle-exclamation';
    echo "<div class='uv-alert uva-$type'><i class='fa fa-$icon'></i> " . htmlspecialchars($text) . "</div>";
}
showAlert($mac_msg);
showAlert($pppoe_msg);
?>

<!-- ════════════════════════════════════════════════════
     HERO HEADER
═════════════════════════════════════════════════════ -->
<div class="uv-hero">

    <!-- Avatar -->
    <div class="uv-avatar"><?= strtoupper(substr($user['full_name'] ?: $username, 0, 1)) ?></div>

    <!-- Identity -->
    <div class="uv-hero-info">
        <h2><?= htmlspecialchars($user['full_name'] ?: $username) ?></h2>
        <p>
            <i class="fa fa-user" style="margin-right:4px;color:var(--ds-ink-3);"></i><?= htmlspecialchars($username) ?>
            &nbsp;&nbsp;
            <i class="fa fa-sitemap" style="margin-right:4px;color:var(--ds-ink-3);"></i><?= htmlspecialchars($branch_name) ?>
            <?php if ($user['user_code']): ?>
            &nbsp;&nbsp;
            <i class="fa fa-barcode" style="margin-right:4px;color:var(--ds-ink-3);"></i>#<?= $user['user_code'] ?>
            <?php endif; ?>
        </p>
        <div class="uv-hero-badges">
            <?php if ($is_online): ?>
                <span class="pill pill-online"><i class="fa fa-circle" style="font-size:7px;"></i> Online</span>
            <?php else: ?>
                <span class="pill pill-offline"><i class="fa fa-circle" style="font-size:7px;"></i> Offline</span>
            <?php endif; ?>

            <?php if ($user['status'] === 'active'): ?>
                <span class="pill pill-active"><i class="fa fa-check"></i> Active</span>
            <?php else: ?>
                <span class="pill pill-expired"><i class="fa fa-xmark"></i> <?= htmlspecialchars($user['status']) ?></span>
            <?php endif; ?>

            <?php if ($is_expired): ?>
                <span class="pill pill-expired"><i class="fa fa-triangle-exclamation"></i> Expired</span>
            <?php elseif ($remaining_days > 0 && $remaining_days <= 5): ?>
                <span class="pill pill-warning"><i class="fa fa-clock"></i> Expires in <?= $remaining_days ?>d</span>
            <?php endif; ?>

            <?php if ($plan): ?>
                <span class="pill" style="background:color-mix(in srgb, var(--ds-violet) 12%, transparent);color:var(--ds-violet);">
                    <i class="fa fa-wifi"></i> <?= htmlspecialchars($plan['name']) ?>
                </span>
            <?php endif; ?>

            <?php if (!empty($user['on_hold'])): ?>
            <span class="pill" style="background:rgba(234,179,8,.15);color:var(--ds-warning);border:1px solid rgba(234,179,8,.4);animation:holdPulse 2s infinite;">
                <i class="fa fa-pause-circle"></i> ON HOLD
            </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- Quick actions -->
    <div class="uv-hero-actions">
        <?php if (canEdit('customers') || canAction('hold')): ?>
        <?php if (canEdit('customers')): ?>
        <a href="user_edit.php?user=<?= urlencode($username) ?>" class="btn btn-primary" style="padding:8px 16px;font-size:13px;"
           onclick="event.preventDefault();openEditModal();">
            <i class="fa fa-pen-to-square"></i> Edit
        </a>
        <?php endif; ?>

        <!-- Hold / Unhold -->
        <?php if (canAction('hold')): ?>
        <?php if (empty($user['on_hold'])): ?>
        <form method="post" style="margin:0;display:inline;">
            <button type="submit" name="toggle_hold"
                style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;
                       border:1.5px solid var(--ds-warning);background:color-mix(in srgb, var(--ds-warning) 10%, transparent);color:var(--ds-warning);
                       font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;"
                onclick="return confirm('Hold this account? Expiry timer will be paused.')">
                <i class="fa fa-pause-circle"></i> Hold
            </button>
        <?php echo csrf_field(); ?>
</form>
        <?php else: ?>
        <form method="post" style="margin:0;display:inline;">
            <button type="submit" name="toggle_hold"
                style="display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;
                       border:1.5px solid var(--ds-success);background:color-mix(in srgb, var(--ds-success) 10%, transparent);color:var(--ds-success);
                       font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;
                       animation:holdPulse 2s infinite;"
                onclick="return confirm('Unhold? Expiry will be extended by days held.')">
                <i class="fa fa-play-circle"></i> Unhold
            </button>
        <?php echo csrf_field(); ?>
</form>
        <?php endif; ?>
        <?php endif; ?>

        <?php endif; ?>

        <?php
        /* Hide the whole Actions dropdown when this admin may not run any of
           its items — an empty menu button is worse than no button. */
        $__any_action = false;
        foreach (['grace','change_plan','change_password','change_expiry','activate','disconnect','delete_customer'] as $__a)
            if (canAction($__a)) { $__any_action = true; break; }
        ?>
        <?php if ($__any_action): ?>
        <div class="uv-dropdown" id="actionDropdown">
            <button class="btn btn-secondary" style="padding:8px 16px;font-size:13px;"
                onclick="document.getElementById('actionDropdown').classList.toggle('open');event.stopPropagation();">
                <i class="fa fa-ellipsis-vertical"></i> Actions
            </button>
            <div class="uv-dropdown-menu">

                <?php if ($grace_error): ?>
                <div style="padding:8px 14px;font-size:12px;color:var(--ds-warning);
                    background:color-mix(in srgb, var(--ds-warning) 10%, transparent);border-bottom:1px solid color-mix(in srgb, var(--ds-warning) 15%, transparent);">
                    <i class="fa fa-triangle-exclamation"></i> <?= htmlspecialchars($grace_error) ?>
                </div>
                <?php endif; ?>
                <?php if (isset($_GET['plan_changed'])): ?>
                <div style="padding:8px 14px;font-size:12px;color:var(--ds-success);
                    background:color-mix(in srgb, var(--ds-success) 8%, transparent);border-bottom:1px solid color-mix(in srgb, var(--ds-success) 15%, transparent);">
                    <i class="fa fa-check-circle"></i> Plan changed successfully.
                </div>
                <?php endif; ?>

                <?php if ($grace_ok_msg): ?>
                <div style="padding:8px 14px;font-size:12px;color:var(--ds-success);
                    background:color-mix(in srgb, var(--ds-success) 8%, transparent);border-bottom:1px solid color-mix(in srgb, var(--ds-success) 15%, transparent);">
                    <i class="fa fa-check-circle"></i> <?= $grace_ok_msg ?>
                </div>
                <?php endif; ?>

                <!-- Admin Grace — modal trigger (manual days, up to 30) -->
                <?php if (canAction('grace')): ?>
                <?php if ($grace_used_flag): ?>
                <a href="#" onclick="event.preventDefault();openGraceModal();document.getElementById('actionDropdown').classList.remove('open');">
                    <i class="fa fa-lock" style="color:var(--ds-warning);width:16px;"></i>
                    Grace Given — <?= $grace_days_db ?>d
                </a>
                <?php else: ?>
                <a href="#" onclick="event.preventDefault();openGraceModal();document.getElementById('actionDropdown').classList.remove('open');">
                    <i class="fa fa-shield-halved" style="color:var(--ds-violet);width:16px;"></i> Admin Grace
                </a>
                <?php endif; ?>
                <?php endif; ?>
                <!-- Quick Plan Change — modal trigger -->
                <?php if (canAction('change_plan') && !empty($all_plans)): ?>
                <a href="#" onclick="event.preventDefault();openPlanModal();document.getElementById('actionDropdown').classList.remove('open');">
                    <i class="fa fa-wifi" style="color:var(--ds-accent);width:16px;"></i> Change Plan
                </a>
                <?php endif; ?>
                <?php if (canAction('change_password')): ?>
                <a href="#" onclick="event.preventDefault();document.getElementById('actionDropdown').classList.remove('open');openPwModal();">
                    <i class="fa fa-key" style="color:var(--ds-violet);width:16px;"></i> Change Password
                </a>
                <?php endif; ?>
                <?php if (canAction('change_expiry')): ?>
                <a href="#" onclick="event.preventDefault();document.getElementById('actionDropdown').classList.remove('open');openExpiryModal();">
                    <i class="fa fa-calendar-days" style="color:var(--ds-accent);width:16px;"></i> Change Expiry
                </a>
                <?php endif; ?>
                <div class="divider"></div>
                <?php if (canAction('activate')): ?>
                <?php if ($user['status'] === 'active'): ?>
                <a href="user_status.php?user=<?= urlencode($username) ?>&status=inactive">
                    <i class="fa fa-ban" style="color:var(--ds-warning);width:16px;"></i> Deactivate
                </a>
                <?php else: ?>
                <a href="user_status.php?user=<?= urlencode($username) ?>&status=active">
                    <i class="fa fa-circle-check" style="color:var(--ds-success);width:16px;"></i> Activate
                </a>
                <?php endif; ?>
                <?php endif; ?>
                <div class="divider"></div>
                <?php if (canAction('disconnect')): ?>
                <form method="post" style="margin:0;">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
                    <button type="submit" name="disconnect" class="item-danger">
                        <i class="fa fa-power-off" style="width:16px;"></i> Disconnect PPPoE
                    </button>
                <?php echo csrf_field(); ?>
</form>
                <?php endif; ?>
                <?php if (canAction('delete_customer')): ?>
                <a href="?user=<?= urlencode($username) ?>&del=<?= urlencode($username) ?>"
                    class="item-danger"
                    onclick="return confirm('Permanently delete user <?= htmlspecialchars(addslashes($username)) ?>? This cannot be undone.')">
                    <i class="fa fa-trash" style="width:16px;"></i> Delete User
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <a href="users.php" class="btn btn-secondary" style="padding:8px 14px;font-size:13px;" title="Back">
            <i class="fa fa-arrow-left"></i>
        </a>
    </div>
</div>

<!-- ════════════════════════════════════════════════════
     TAB NAV
═════════════════════════════════════════════════════ -->
<div class="uv-tabs">
    <?php
    $tabs = [
        'overview'    => ['fa-gauge',        'Overview'],
        'renew'       => ['fa-bolt',          'Renew'],
        'invoice'     => ['fa-file-invoice',  'Invoices'],
        'usage'       => ['fa-chart-area',    'Usage'],
        'log'         => ['fa-list',          'Auth Log'],
        'live-graph'  => ['fa-chart-line',    'Live Graph'],
        'graph-usage' => ['fa-chart-bar',     'Usage Graph'],
        'router'      => ['fa-microchip',     'Router Info'],
        'ticket'      => ['fa-headset',       'Tickets'],
        'edit'        => ['fa-pen-to-square', 'Edit'],
        'activity'    => ['fa-clock-rotate-left', 'Activity Log'],
    ];
    /* Hide tabs this admin cannot see, and force a safe landing tab so a typed
       ?tab=edit URL cannot open a denied tab. */
    foreach (array_keys($tabs) as $__tk) if (!canTab($__tk)) unset($tabs[$__tk]);
    if (!$tabs) _deny_perm('You do not have permission to view this customer profile.');
    if (!isset($tabs[$active_tab])) $active_tab = array_key_first($tabs);
    foreach ($tabs as $key => [$icon, $label]):
        $cls = ($active_tab === $key) ? 'uv-tab active' : 'uv-tab';
    ?>
    <a class="<?= $cls ?>" href="user_view.php?user=<?= urlencode($username) ?>&tab=<?= $key ?>">
        <i class="fa <?= $icon ?>"></i> <?= $label ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- ════════════════════════════════════════════════════
     OVERVIEW TAB
═════════════════════════════════════════════════════ -->
<?php if ($active_tab === 'overview'): ?>
<div class="uv-grid">

<!-- ── Card 1: Account Info ───────────────────────── -->
<div class="uv-card">
    <div class="uv-card-head" style="border-left:4px solid var(--ds-accent);">
        <span><i class="fa fa-id-card" style="color:var(--ds-accent);"></i> Account Information</span>
        <?php if (canEdit('customers')): ?>
        <a href="user_edit.php?user=<?= urlencode($username) ?>" class="uv-icon-btn uib-blue" title="Edit"
           onclick="event.preventDefault();openEditModal();">
            <i class="fa fa-pen-to-square"></i>
        </a>
        <?php endif; ?>
    </div>
    <div class="uv-card-body">
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-barcode"></i> Customer Code</span>
            <span class="uv-row-value"><?= htmlspecialchars($user['user_code'] ?? 'N/A') ?></span>
        </div>
        <?php if ($has_ctype): ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-tags"></i> Customer Type</span>
            <span class="uv-row-value">
                <?php if ($cust_type): ?>
                    <span style="display:inline-flex;align-items:center;gap:6px;padding:2px 10px;border-radius:10px;
                                 font-size:11.5px;font-weight:700;
                                 background:<?= htmlspecialchars($cust_type['color'] ?: 'var(--ds-ink-3)') ?>1a;
                                 color:<?= htmlspecialchars($cust_type['color'] ?: 'var(--ds-ink-3)') ?>;">
                        <span style="width:7px;height:7px;border-radius:50%;background:<?= htmlspecialchars($cust_type['color'] ?: 'var(--ds-ink-3)') ?>;"></span>
                        <?= htmlspecialchars($cust_type['name']) ?>
                        <?php if ($cust_type['status'] === 'inactive'): ?>
                            <em style="font-style:normal;font-size:10px;opacity:.75;">(inactive)</em>
                        <?php endif; ?>
                    </span>
                <?php else: ?>
                    <span style="color:var(--text-muted);font-weight:400;">Not set</span>
                <?php endif; ?>
            </span>
        </div>
        <?php endif; ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-user"></i> Username</span>
            <span class="uv-row-value" style="font-family:monospace;"><?= htmlspecialchars($username) ?></span>
        </div>
        <?php
        $uv_conn = $user['connection_type'] ?? 'pppoe';
        ?>
        <?php if ($uv_conn === 'pppoe'): ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-lock"></i> PPPoE Password</span>
            <span class="uv-row-value">
                <span id="pppPass" style="filter:blur(4px);cursor:pointer;" onclick="this.style.filter='none'">••••••••</span>
                <a href="#" class="uv-icon-btn uib-purple" style="margin-left:6px;" title="Change Password"
                   onclick="event.preventDefault();openPwModal();"><i class="fa fa-key"></i></a>
            </span>
        </div>
        <?php endif; /* PPPoE password only for PPPoE users */ ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-person"></i> Full Name</span>
            <span class="uv-row-value"><?= htmlspecialchars($user['full_name'] ?? 'N/A') ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-phone"></i> Phone</span>
            <span class="uv-row-value">
                <?php if ($user['phone']): ?>
                <a href="tel:<?= htmlspecialchars($user['phone']) ?>" style="color:var(--ds-accent);text-decoration:none;">
                    <?= htmlspecialchars($user['phone']) ?>
                </a>
                <?php else: ?><span style="color:var(--text-muted);">N/A</span><?php endif; ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-envelope"></i> Email</span>
            <span class="uv-row-value"><?= htmlspecialchars($user['email'] ?: 'N/A') ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-location-dot"></i> Address</span>
            <span class="uv-row-value"><?= htmlspecialchars($user['address'] ?: 'N/A') ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-sitemap"></i> Branch</span>
            <span class="uv-row-value"><?= htmlspecialchars($branch_name) ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-map-pin"></i> GPS</span>
            <span class="uv-row-value">
                <?php if ($user['latitude'] && $user['longitude']): ?>
                <span style="font-family:monospace;font-size:12px;"><?= $user['latitude'] ?>, <?= $user['longitude'] ?></span>
                <a href="https://www.google.com/maps?q=<?= $user['latitude'] ?>,<?= $user['longitude'] ?>" target="_blank"
                    class="uv-icon-btn uib-blue" style="margin-left:6px;" title="View on Map">
                    <i class="fa fa-map-location-dot"></i>
                </a>
                <?php if (canEdit('customers')): ?>
                <a href="#" class="uv-icon-btn uib-green" style="margin-left:4px;" title="Edit Location"
                   onclick="event.preventDefault();openLocModal();">
                    <i class="fa fa-pen"></i>
                </a>
                <?php endif; ?>
                <?php else: ?>
                <span style="color:var(--text-muted);">Not set</span>
                <?php if (canEdit('customers')): ?>
                <a href="#" class="uv-icon-btn uib-blue" style="margin-left:6px;" title="Set Location"
                   onclick="event.preventDefault();openLocModal();">
                    <i class="fa fa-plus"></i>
                </a>
                <?php endif; ?>
                <?php endif; ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-calendar-plus"></i> Created</span>
            <span class="uv-row-value"><?= htmlspecialchars($user['created_at'] ?? 'N/A') ?></span>
        </div>

        <!-- Notes -->
        <div class="uv-row" style="align-items:flex-start;">
            <span class="uv-row-label" style="padding-top:6px;"><i class="fa fa-note-sticky"></i> Notes</span>
            <span class="uv-row-value" style="flex:1;">
                <?php if (canEdit('customers')): ?>
                <form method="post" style="margin:0;">
                    <textarea name="notes"
                        style="width:100%;padding:8px 10px;border-radius:8px;
                               border:1.5px solid var(--border-color);
                               background:var(--bg-input);color:var(--text-primary);
                               font-size:12.5px;font-family:inherit;resize:vertical;
                               min-height:64px;outline:none;box-sizing:border-box;
                               transition:border-color .15s;"
                        onfocus="this.style.borderColor='#3b82f6'"
                        onblur="this.style.borderColor='var(--border-color)'"
                        placeholder="Admin notes about this customer…"><?= htmlspecialchars($user['notes'] ?? '') ?></textarea>
                    <button type="submit" name="save_notes"
                        style="margin-top:5px;display:inline-flex;align-items:center;gap:5px;
                               padding:5px 12px;border-radius:7px;border:none;
                               background:var(--ds-accent);color:var(--ds-ink-inverse);font-size:12px;font-weight:600;
                               cursor:pointer;font-family:inherit;">
                        <i class="fa fa-floppy-disk"></i> Save Notes
                    </button>
                    <?php if (!empty($notes_msg ?? '')): ?>
                    <span style="font-size:11.5px;color:var(--ds-success);margin-left:8px;">
                        <i class="fa fa-check-circle"></i> <?= $notes_msg ?>
                    </span>
                    <?php endif; ?>
                <?php echo csrf_field(); ?>
</form>
                <?php else: ?>
                <span style="font-size:12.5px;color:var(--text-secondary);"><?= nl2br(htmlspecialchars($user['notes'] ?? '')) ?: '<em style="color:var(--text-muted);">No notes</em>' ?></span>
                <?php endif; ?>
            </span>
        </div>

        <!-- Customer Portal -->
        <div class="uv-row" style="align-items:flex-start;">
            <span class="uv-row-label" style="padding-top:4px;"><i class="fa fa-globe"></i> Customer Portal</span>
            <span class="uv-row-value" style="flex:1;">
                <?php
                $portal_on  = (int)($user['portal_enabled']  ?? 1);
                $has_pp     = !empty($user['portal_password']);
                ?>
                <!-- Status + toggle button -->
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                    <span style="display:inline-flex;align-items:center;gap:5px;padding:3px 10px;
                        border-radius:20px;font-size:11.5px;font-weight:700;
                        background:<?= $portal_on ? 'var(--ds-success-soft)' : 'var(--ds-danger-soft)' ?>;
                        color:<?= $portal_on ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;">
                        <i class="fa fa-circle" style="font-size:7px;"></i>
                        <?= $portal_on ? 'Portal Enabled' : 'Portal Disabled' ?>
                    </span>
                    <?php if (canEdit('customers')): ?>
                    <form method="post" style="margin:0;display:inline;">
                        <button type="submit" name="toggle_portal"
                            style="display:inline-flex;align-items:center;gap:5px;padding:4px 11px;
                                   border-radius:7px;border:1.5px solid <?= $portal_on ? 'var(--ds-danger)' : 'var(--ds-success)' ?>;
                                   background:transparent;
                                   color:<?= $portal_on ? 'var(--ds-danger)' : 'var(--ds-success)' ?>;
                                   font-size:11.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                            <i class="fa fa-<?= $portal_on ? 'ban' : 'circle-check' ?>"></i>
                            <?= $portal_on ? 'Disable' : 'Enable' ?>
                        </button>
                    <?php echo csrf_field(); ?>
</form>
                    <?php endif; ?>
                    <?php if (!empty($portal_msg ?? '')): ?>
                    <span style="font-size:11.5px;color:<?= ($portal_msg_type??'success')==='danger'?'var(--ds-danger)':'var(--ds-success)' ?>;">
                        <i class="fa fa-<?= ($portal_msg_type??'success')==='danger'?'circle-exclamation':'check-circle' ?>"></i>
                        <?= htmlspecialchars($portal_msg) ?>
                    </span>
                    <?php endif; ?>
                </div>

                <!-- Portal password — modal trigger -->
                <?php if (canEdit('customers')): ?>
                <div style="display:flex;align-items:center;gap:8px;margin-top:4px;">
                    <span style="font-size:12px;color:var(--text-muted);">
                        <i class="fa fa-key" style="color:var(--ds-violet);margin-right:3px;"></i>
                        Portal Password:
                        <?php if ($has_pp): ?>
                        <span style="color:var(--ds-success);font-weight:600;">Custom set</span>
                        <?php else: ?>
                        <span style="color:var(--ds-ink-3);">Uses PPPoE password</span>
                        <?php endif; ?>
                    </span>
                    <a href="#" onclick="event.preventDefault();openPortalPwModal();"
                        class="uv-icon-btn uib-purple" title="Set Portal Password" style="flex-shrink:0;">
                        <i class="fa fa-key"></i>
                    </a>
                </div>
                <?php endif; ?>
            </span>
        </div>
    </div>
</div>

<!-- ── Card 2: Service & Network ──────────────────── -->
<div class="uv-card">
    <div class="uv-card-head" style="border-left:4px solid var(--ds-violet);">
        <span><i class="fa fa-wifi" style="color:var(--ds-violet);"></i> Service &amp; Network</span>
    </div>
    <div class="uv-card-body">
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-list-check"></i> Plan</span>
            <span class="uv-row-value">
                <span style="background:color-mix(in srgb, var(--ds-violet) 12%, transparent);color:var(--ds-violet);padding:3px 10px;border-radius:10px;font-size:12px;font-weight:700;">
                    <?= htmlspecialchars($plan['name'] ?? 'N/A') ?>
                </span>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-gauge-high"></i> Speed</span>
            <span class="uv-row-value" style="color:var(--ds-success);font-family:monospace;">
                <?= htmlspecialchars($plan['speed'] ?? 'N/A') ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-calendar-days"></i> Expiry</span>
            <span class="uv-row-value">
                <?= htmlspecialchars($user['expiry'] ?? 'N/A') ?>
                <?php if ($is_expired): ?>
                    &nbsp;<span style="color:var(--ds-danger);font-size:12px;">(Expired<?= $remaining_days === 0 ? ' today' : '' ?>)</span>
                <?php else: ?>
                    &nbsp;<span style="color:<?= $remaining_days <= 5 ? 'var(--ds-warning)' : 'var(--ds-success)' ?>;font-size:12px;">
                        (<?= $remaining_days ?>d left)
                    </span>
                <?php endif; ?>
            </span>
        </div>
        <!-- Connection Type row in Service & Network -->
        <?php
        $sn_conn = $user['connection_type'] ?? 'pppoe';
        $sn_nas_id = $user['router_nas_id'] ?? null;
        $nas_sn  = $conn->query("SELECT id,shortname,ip_address FROM nas WHERE status=1 ORDER BY shortname");
        ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-plug"></i> Connection</span>
            <span class="uv-row-value">
                <form method="post" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:0;">
                    <input type="hidden" name="save_connection_type" value="1">
                    <select name="connection_type" class="finput"
                        style="padding:4px 9px;font-size:12px;max-width:130px;"
                        onchange="this.form.submit()">
                        <option value="pppoe"  <?= $sn_conn==='pppoe' ?'selected':'' ?>>PPPoE</option>
                        <option value="static" <?= $sn_conn==='static'?'selected':'' ?>>Static IP</option>
                    </select>

                <?php echo csrf_field(); ?>
</form>
                <?php if ($sn_conn === 'static'): ?>
                <span style="display:inline-flex;align-items:center;gap:4px;background:var(--ds-brand-soft);color:var(--ds-brand-active);
                    padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;margin-top:4px;">
                    <i class="fa fa-ethernet" style="font-size:9px;"></i> Static routing active
                </span>
                <?php else: ?>
                <span style="display:inline-flex;align-items:center;gap:4px;background:var(--ds-success-soft);color:var(--ds-success);
                    padding:2px 8px;border-radius:10px;font-size:11px;font-weight:700;margin-top:4px;">
                    <i class="fa fa-plug" style="font-size:9px;"></i> PPPoE auth
                </span>
                <?php endif; ?>
            </span>
        </div>

        <!-- NAS restriction row — all connection types -->
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-server"></i> Allowed NAS</span>
            <span class="uv-row-value">
                <form method="post" style="display:flex;align-items:center;gap:6px;margin:0;">
                    <input type="hidden" name="save_connection_type" value="1">
                    <input type="hidden" name="connection_type" value="<?= htmlspecialchars($sn_conn) ?>">
                    <select name="router_nas_id" class="finput"
                        style="padding:5px 9px;font-size:12px;max-width:220px;"
                        onchange="this.form.submit()">
                        <option value="">— Allow All NAS —</option>
                        <?php
                        $nas_all = $conn->query("SELECT id,shortname,ip_address FROM nas WHERE status=1 ORDER BY shortname");
                        if ($nas_all) while ($n=$nas_all->fetch_assoc()): ?>
                        <option value="<?=$n['id']?>" <?= $sn_nas_id==$n['id']?'selected':'' ?>>
                            <?=htmlspecialchars($n['shortname'])?> (<?=htmlspecialchars($n['ip_address'])?>)
                        </option>
                        <?php endwhile; ?>
                    </select>
                <?php echo csrf_field(); ?>
</form>
                <div style="font-size:10.5px;color:var(--text-muted);margin-top:3px;">
                    <?php if ($sn_nas_id): ?>
                    <i class="fa fa-lock" style="font-size:9px;color:var(--ds-warning);"></i> Restricted to selected NAS only
                    <?php else: ?>
                    <i class="fa fa-globe" style="font-size:9px;color:var(--ds-success);"></i> Allowed from any NAS
                    <?php endif; ?>
                </div>
            </span>
        </div>

        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-network-wired"></i> Static IP</span>
            <span class="uv-row-value">
                <form method="post" action="set_static_ip.php" style="display:flex;gap:6px;align-items:center;">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
                    <input type="text" name="static_ip" class="finput" style="max-width:150px;padding:5px 10px;font-size:12px;"
                        value="<?= htmlspecialchars($existing_ip) ?>" placeholder="e.g. 10.0.0.1">
                    <button type="submit" name="save_ip" class="uv-icon-btn uib-green" title="Save IP">
                        <i class="fa fa-floppy-disk"></i>
                    </button>
                <?php echo csrf_field(); ?>
</form>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-layer-group"></i> IP Pool</span>
            <span class="uv-row-value">
                <form method="post" action="set_user_pool.php" style="display:flex;gap:6px;align-items:center;">
                    <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
                    <select name="pool" class="finput" style="max-width:150px;padding:5px 10px;font-size:12px;">
                        <option value="">— No Pool —</option>
                        <?php if ($pools) while ($row = $pools->fetch_assoc()): ?>
                        <option value="<?= htmlspecialchars($row['pool_name']) ?>"
                            <?= $row['pool_name'] === $current_pool ? 'selected' : '' ?>>
                            <?= htmlspecialchars($row['pool_name']) ?>
                        </option>
                        <?php endwhile; ?>
                    </select>
                    <button type="submit" name="save_pool" class="uv-icon-btn uib-green" title="Save"><i class="fa fa-floppy-disk"></i></button>
                    <button type="submit" name="delete_pool" class="uv-icon-btn uib-red" title="Remove" onclick="return confirm('Remove pool?')"><i class="fa fa-trash"></i></button>
                <?php echo csrf_field(); ?>
</form>
                <?php if ($in_expired_pool): ?>
                <div style="margin-top:7px;display:flex;align-items:center;gap:6px;
                            font-size:11.5px;font-weight:600;color:var(--ds-danger);line-height:1.4;"
                     title="RADIUS forces Framed-Pool=EXPIRED on next login, so this customer gets a 10.10.10.x address instead of the normal ppp pool.">
                    <span style="flex:0 0 auto;width:7px;height:7px;border-radius:50%;background:var(--ds-danger);"></span>
                    <span style="white-space:nowrap;">Expired &rarr;
                        <code style="background:color-mix(in srgb, var(--ds-danger) 12%, transparent);color:var(--ds-danger);padding:1px 5px;
                                     border-radius:4px;font-size:11px;">EXPIRED</code> pool
                    </span>
                </div>
                <?php endif; ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-shield-halved"></i> MAC Lock</span>
            <span class="uv-row-value">
                <?php if ($mac_lock): ?>
                    <code style="background:color-mix(in srgb, var(--ds-danger) 10%, transparent);color:var(--ds-danger);padding:2px 8px;border-radius:5px;font-size:12px;">
                        <i class="fa fa-lock"></i> <?= htmlspecialchars(strtoupper($mac_lock)) ?>
                    </code>
                    <form method="post" style="display:inline;margin-left:6px;">
                        <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
                        <button type="submit" name="unlock_pppoe" class="uv-icon-btn uib-yellow"
                                title="Unlock MAC — auto-lock stays armed for the next new connection">
                            <i class="fa fa-lock-open"></i>
                        </button>
                    <?php echo csrf_field(); ?>
</form>
                <?php else: ?>
                    <span style="color:var(--ds-success);font-size:12px;"><i class="fa fa-unlock"></i> Not Locked</span>
                    <?php if ($mac_waiting): ?>
                        <span style="color:var(--ds-brand);font-size:11px;margin-left:8px;">
                            <i class="fa fa-clock"></i> Auto-lock armed &mdash; waiting for the next new connection
                        </span>
                    <?php endif; ?>
                    <form method="post" style="display:inline;margin-left:8px;">
                        <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
                        <button type="submit" name="lock_pppoe" class="uv-icon-btn uib-blue" title="Lock to Current MAC">
                            <i class="fa fa-lock"></i>
                        </button>
                    <?php echo csrf_field(); ?>
</form>
                <?php endif; ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-barcode"></i> ONU Serial</span>
            <span class="uv-row-value" style="font-family:monospace;font-size:12px;">
                <?= htmlspecialchars($user['onu_serial'] ?: 'N/A') ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-network-wired"></i> VLAN ID</span>
            <span class="uv-row-value"><?= htmlspecialchars($user['vlan'] ?? '0') ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-server"></i> OLT Port</span>
            <span class="uv-row-value"><?= htmlspecialchars($pon_port) ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-code-branch"></i> Splitter</span>
            <span class="uv-row-value">
                <?= htmlspecialchars($splitter_data['name'] ?? 'N/A') ?>
                <?php if ($splitter_data['ratio'] ?? null): ?>
                    <span style="color:var(--text-muted);font-size:11px;">(<?= htmlspecialchars($splitter_data['ratio']) ?>)</span>
                <?php endif; ?>
            </span>
        </div>
        <div style="padding:10px 18px;">
            <form method="post">
                <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
                <button type="submit" name="refresh_onu" class="btn btn-secondary" style="font-size:12px;padding:6px 14px;">
                    <i class="fa fa-rotate-right"></i> Refresh ONU Info
                </button>
            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
</div>

<!-- ── Card 3: Current Session ────────────────────── -->
<div class="uv-card">
    <div class="uv-card-head" style="border-left:4px solid <?= $is_online ? 'var(--ds-success)' : 'var(--ds-ink-3)' ?>;">
        <span>
            <i class="fa fa-signal" style="color:<?= $is_online ? 'var(--ds-success)' : 'var(--ds-ink-3)' ?>;"></i>
            <?= $is_online ? 'Live Session' : 'Last Session' ?>
        </span>
        <?php if ($is_online && canEdit('online')): ?>
        <form method="post" style="margin:0;">
            <input type="hidden" name="username" value="<?= htmlspecialchars($username) ?>">
            <button type="submit" name="disconnect" class="uv-icon-btn uib-red" title="Disconnect PPPoE">
                <i class="fa fa-power-off"></i>
            </button>
        <?php echo csrf_field(); ?>
</form>
        <?php endif; ?>
    </div>
    <div class="uv-card-body">
        <?php if ($is_online): ?>
        <!-- Live timer -->
        <div style="text-align:center;padding:18px 0 10px;">
            <div style="font-size:11px;color:var(--text-muted);margin-bottom:6px;text-transform:uppercase;letter-spacing:1px;">Session Duration</div>
            <div class="session-live" id="sessionTimer">00:00:00</div>
            <div style="margin-top:8px;">
                <span class="pill pill-online"><i class="fa fa-circle" style="font-size:7px;"></i> Live</span>
            </div>
        </div>

        <!-- Data usage bars -->
        <?php
        $dl = $session['acctoutputoctets'] ?? 0;
        $ul = $session['acctinputoctets']  ?? 0;
        $total = $dl + $ul;
        $dl_pct = $total > 0 ? round($dl/$total*100) : 0;
        ?>
        <div class="stat-row">
            <div class="stat-label">
                <span><i class="fa fa-arrow-down" style="color:var(--ds-accent);"></i> Download</span>
                <span style="font-weight:700;"><?= fbytes($dl) ?></span>
            </div>
            <div class="stat-bar"><div class="stat-fill" style="width:<?= $dl_pct ?>%;background:var(--ds-accent);"></div></div>
        </div>
        <div class="stat-row">
            <div class="stat-label">
                <span><i class="fa fa-arrow-up" style="color:var(--ds-success);"></i> Upload</span>
                <span style="font-weight:700;"><?= fbytes($ul) ?></span>
            </div>
            <div class="stat-bar"><div class="stat-fill" style="width:<?= 100 - $dl_pct ?>%;background:var(--ds-success);"></div></div>
        </div>
        <?php endif; ?>

        <?php if ($session): ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-globe"></i> IPv4 Address</span>
            <span class="uv-row-value">
                <?php if ($session['framedipaddress']): ?>
                <a href="http://<?= $session['framedipaddress'] ?>" target="_blank"
                    style="color:var(--ds-accent);font-family:monospace;">
                    <?= htmlspecialchars($session['framedipaddress']) ?>
                </a>
                <?php else: ?><span style="color:var(--text-muted);">N/A</span><?php endif; ?>
            </span>
        </div>
        <?php if (!empty($session['framedipv6address']) && $session['framedipv6address'] !== '::'): ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-globe"></i> IPv6 Address</span>
            <span class="uv-row-value" style="font-family:monospace;font-size:12px;color:var(--ds-violet);">
                <?= htmlspecialchars($session['framedipv6address']) ?>
            </span>
        </div>
        <?php endif; ?>
        <?php if (!empty($session['framedipv6prefix']) && $session['framedipv6prefix'] !== '::/0' && $session['framedipv6prefix'] !== ''): ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-network-wired"></i> IPv6 Prefix</span>
            <span class="uv-row-value" style="font-family:monospace;font-size:12px;color:var(--ds-violet);">
                <?= htmlspecialchars($session['framedipv6prefix']) ?>
            </span>
        </div>
        <?php endif; ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-ethernet"></i> MAC Address</span>
            <span class="uv-row-value" style="font-family:monospace;font-size:12px;">
                <?= htmlspecialchars($session['callingstationid'] ?? 'N/A') ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-server"></i> NAS IP</span>
            <span class="uv-row-value" style="font-family:monospace;font-size:12px;">
                <?= htmlspecialchars($session['nasipaddress'] ?? 'N/A') ?>
            </span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-clock"></i> Login Time</span>
            <span class="uv-row-value"><?= htmlspecialchars($session['acctstarttime'] ?? 'N/A') ?></span>
        </div>
        <?php if (!$is_online): ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-clock-rotate-left"></i> Last Seen</span>
            <span class="uv-row-value">
                <?= $last_seen ? date('Y M d h:i A', strtotime($last_seen)) : 'No activity' ?>
            </span>
        </div>
        <?php endif; ?>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-download"></i> Download</span>
            <span class="uv-row-value" style="color:var(--ds-accent);"><?= fbytes($session['acctoutputoctets'] ?? 0) ?></span>
        </div>
        <div class="uv-row">
            <span class="uv-row-label"><i class="fa fa-upload"></i> Upload</span>
            <span class="uv-row-value" style="color:var(--ds-success);"><?= fbytes($session['acctinputoctets'] ?? 0) ?></span>
        </div>
        <?php else: ?>
        <div style="text-align:center;padding:30px;color:var(--text-muted);">
            <i class="fa fa-plug-circle-xmark" style="font-size:36px;margin-bottom:12px;display:block;"></i>
            No active or recent session found
        </div>
        <?php endif; ?>

        <!-- Expiry summary -->
        <div style="background:color-mix(in srgb, var(--ds-accent) 6%, transparent);border-top:1px solid var(--border-color);padding:12px 18px;">
            <div style="display:flex;justify-content:space-between;align-items:center;">
                <span style="font-size:12px;color:var(--text-muted);">
                    <i class="fa fa-calendar-check"></i> Expiry
                </span>
                <span style="font-weight:700;font-size:13px;color:<?= $is_expired ? 'var(--ds-danger)' : ($remaining_days <= 5 ? 'var(--ds-warning)' : 'var(--ds-success)') ?>;">
                    <?= htmlspecialchars($user['expiry'] ?? 'N/A') ?>
                    <?php if ($is_expired): ?>
                        <span style="font-weight:400;font-size:11px;">(Expired)</span>
                    <?php else: ?>
                        <span style="font-weight:400;font-size:11px;">(<?= $remaining_days ?>d)</span>
                    <?php endif; ?>
                </span>
            </div>
        </div>
    </div>
</div>

</div><!-- /uv-grid -->
<?php endif; // overview ?>

<!-- ════════════════════════════════════════════════════
     OTHER TABS (included sub-pages)
═════════════════════════════════════════════════════ -->
<?php if ($active_tab !== 'overview'): ?>
<div style="margin-top:4px;">
<?php
switch ($active_tab) {
    case 'renew':       include 'renew.php';          break;
    case 'edit':        include 'user_edit.php';      break;
    case 'password':    include 'change_password.php';break;
    case 'router':      include 'routerinfo.php';     break;
    case 'enddate':     include 'user_expiry.php';    break;
    case 'ticket':      include 'user_ticket.php';    break;
    case 'invoice':     define('INCLUDED_IN_USER_VIEW',true); include 'invoices.php'; break;
    case 'usage':       include 'usage_data.php';     break;
    case 'log':         include 'user_log.php';       break;
    case 'activity':    include 'user_activity_log.php'; break;
    case 'live-graph':  include 'user_live_graph.php';break;
    case 'graph-usage': include 'user_graph.php';     break;
}
?>
</div>
<?php endif; ?>

</div><!-- /uv-wrap -->
</div><!-- /main -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<!-- ═══════════════════════════════════════
     LOCATION MODAL
═══════════════════════════════════════ -->
<div id="locModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closeLocModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(420px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:uvMIn .2s ease;overflow:hidden;">
        <div style="padding:15px 20px;background:linear-gradient(135deg,var(--ds-success),var(--ds-info));display:flex;align-items:center;justify-content:space-between;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-map-pin"></i> Edit Location
                <span style="font-size:12px;font-weight:400;opacity:.85;">— <?= htmlspecialchars($username) ?></span>
            </h3>
            <button onclick="closeLocModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;"><i class="fa fa-xmark"></i></button>
        </div>
        <div style="padding:20px;">
            <?php if (!empty($loc_msg ?? '')): ?>
            <div style="padding:10px 14px;border-radius:9px;margin-bottom:14px;font-size:13px;display:flex;align-items:center;gap:8px;background:color-mix(in srgb, var(--ds-success) 9%, transparent);color:var(--ds-success);border:1px solid color-mix(in srgb, var(--ds-success) 25%, transparent);">
                <i class="fa fa-check-circle"></i> <?= $loc_msg ?>
            </div>
            <?php endif; ?>
            <form method="post">
                <div style="margin-bottom:14px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-arrows-up-down" style="margin-right:4px;"></i> Latitude
                    </label>
                    <input type="text" name="latitude" id="locLat"
                        value="<?= htmlspecialchars($user['latitude'] ?? '') ?>"
                        placeholder="e.g. 27.7172"
                        style="width:100%;padding:9px 12px;border-radius:8px;border:1.5px solid var(--border-input,var(--ds-line-strong));background:var(--bg-input);color:var(--text-primary);font-size:13px;font-family:monospace;outline:none;box-sizing:border-box;">
                </div>
                <div style="margin-bottom:14px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-arrows-left-right" style="margin-right:4px;"></i> Longitude
                    </label>
                    <input type="text" name="longitude" id="locLng"
                        value="<?= htmlspecialchars($user['longitude'] ?? '') ?>"
                        placeholder="e.g. 85.3240"
                        style="width:100%;padding:9px 12px;border-radius:8px;border:1.5px solid var(--border-input,var(--ds-line-strong));background:var(--bg-input);color:var(--text-primary);font-size:13px;font-family:monospace;outline:none;box-sizing:border-box;">
                </div>
                <!-- GPS paste helper -->
                <div style="margin-bottom:16px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-paste" style="margin-right:4px;"></i> Paste GPS Coordinates
                    </label>
                    <div style="display:flex;gap:8px;">
                        <input type="text" id="gpsPaste" placeholder="Paste: 27.7172, 85.3240"
                            style="flex:1;padding:9px 12px;border-radius:8px;border:1.5px solid var(--border-color);background:var(--bg-input);color:var(--text-primary);font-size:13px;font-family:monospace;outline:none;">
                        <button type="button" onclick="parseGPSPaste()"
                            style="padding:8px 12px;border-radius:8px;border:none;background:var(--ds-success);color:var(--ds-ink-inverse);font-size:12px;font-weight:700;cursor:pointer;font-family:inherit;white-space:nowrap;">
                            <i class="fa fa-check"></i> Parse
                        </button>
                    </div>
                    <div style="font-size:10.5px;color:var(--text-muted);margin-top:4px;">Paste coordinates from Google Maps (e.g. 27.7172, 85.3240)</div>
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="submit" name="inline_location"
                        style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;padding:10px;border-radius:9px;border:none;background:var(--ds-success);color:var(--ds-ink-inverse);font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-floppy-disk"></i> Save Location
                    </button>
                    <button type="button" onclick="closeLocModal()"
                        style="padding:10px 16px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                        Cancel
                    </button>
                </div>
            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     EDIT MODAL (iframe)
═══════════════════════════════════════ -->
<div id="editModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closeEditModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(780px,96vw);height:min(88vh,700px);display:flex;flex-direction:column;box-shadow:0 24px 70px rgba(0,0,0,.3);animation:uvMIn .2s ease;overflow:hidden;">
        <div style="padding:14px 20px;background:var(--ds-grad-brand);display:flex;align-items:center;justify-content:space-between;flex-shrink:0;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-pen-to-square"></i> Edit Customer — <?= htmlspecialchars($username) ?>
            </h3>
            <div style="display:flex;align-items:center;gap:8px;">
                <a href="user_edit.php?user=<?= urlencode($username) ?>" target="_blank"
                   style="display:inline-flex;align-items:center;gap:5px;padding:5px 10px;border-radius:7px;
                          background:rgba(255,255,255,.15);color:var(--ds-ink-inverse);font-size:12px;text-decoration:none;">
                    <i class="fa fa-arrow-up-right-from-square"></i> Full Page
                </a>
                <button onclick="closeEditModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;">
                    <i class="fa fa-xmark"></i>
                </button>
            </div>
        </div>
        <iframe id="editIframe"
            src="user_edit.php?user=<?= urlencode($username) ?>&modal=1"
            style="flex:1;border:none;width:100%;background:var(--bg-card);"
            onload="this.style.opacity='1'"
            loading="lazy">
        </iframe>
    </div>
</div>

<!-- ═══════════════════════════════════════
     PORTAL PASSWORD MODAL
═══════════════════════════════════════ -->
<div id="portalPwModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closePortalPwModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(400px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:uvMIn .2s ease;overflow:hidden;">
        <div style="padding:15px 20px;background:linear-gradient(135deg,var(--ds-violet),var(--ds-violet));display:flex;align-items:center;justify-content:space-between;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-key"></i> Portal Password
                <span style="font-size:11px;opacity:.8;font-weight:400;">— <?= htmlspecialchars($username) ?></span>
            </h3>
            <button onclick="closePortalPwModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;"><i class="fa fa-xmark"></i></button>
        </div>
        <div style="padding:20px;">

            <?php if (!empty($portal_msg ?? '') && ($portal_msg_type??'success') !== 'success'): ?>
            <div style="padding:10px 14px;border-radius:9px;margin-bottom:14px;font-size:13px;display:flex;align-items:center;gap:8px;background:color-mix(in srgb, var(--ds-danger) 9%, transparent);color:var(--ds-danger);border:1px solid color-mix(in srgb, var(--ds-danger) 25%, transparent);">
                <i class="fa fa-circle-exclamation"></i><?= htmlspecialchars($portal_msg ?? '') ?>
            </div>
            <?php endif; ?>

            <!-- Info box -->
            <div style="padding:11px 14px;background:color-mix(in srgb, var(--ds-violet) 7%, transparent);border:1px solid color-mix(in srgb, var(--ds-violet) 18%, transparent);border-radius:9px;font-size:12.5px;color:var(--text-secondary);margin-bottom:16px;">
                <i class="fa fa-circle-info" style="color:var(--ds-violet);margin-right:6px;"></i>
                <?php if (!empty($user['portal_password'])): ?>
                Customer has a <strong>separate portal password</strong> set. PPPoE password is not used for portal login.
                <?php else: ?>
                No separate portal password set. Customer uses their <strong>PPPoE password</strong> to log into the portal.
                <?php endif; ?>
            </div>

            <!-- Set new portal password -->
            <form method="post" id="portalPwForm">
                <div style="margin-bottom:13px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        New Portal Password
                    </label>
                    <div style="position:relative;">
                        <input type="password" name="portal_password" id="ppModalNew" required minlength="6"
                            placeholder="Min 6 characters"
                            style="width:100%;padding:9px 40px 9px 12px;border-radius:8px;
                                   border:1.5px solid var(--border-input,var(--ds-line-strong));
                                   background:var(--bg-input);color:var(--text-primary);
                                   font-size:13px;font-family:inherit;outline:none;box-sizing:border-box;">
                        <button type="button" onclick="togglePwVis('ppModalNew',this)"
                            style="position:absolute;right:9px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--ds-ink-3);font-size:14px;padding:0;">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div style="margin-bottom:16px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        Confirm Password
                    </label>
                    <div style="position:relative;">
                        <input type="password" name="portal_password2" id="ppModalConf" required minlength="6"
                            placeholder="Re-enter password"
                            style="width:100%;padding:9px 40px 9px 12px;border-radius:8px;
                                   border:1.5px solid var(--border-input,var(--ds-line-strong));
                                   background:var(--bg-input);color:var(--text-primary);
                                   font-size:13px;font-family:inherit;outline:none;box-sizing:border-box;"
                            oninput="checkPortalPwMatch()">
                        <button type="button" onclick="togglePwVis('ppModalConf',this)"
                            style="position:absolute;right:9px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--ds-ink-3);font-size:14px;padding:0;">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                    <div id="ppMatchMsg" style="font-size:11.5px;margin-top:4px;display:none;"></div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="submit" name="set_portal_password"
                        style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;
                               padding:10px;border-radius:9px;border:none;background:var(--ds-violet);color:var(--ds-ink-inverse);
                               font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-floppy-disk"></i> Set Portal Password
                    </button>
                    <?php if (!empty($user['portal_password'])): ?>
                    <button type="submit" name="clear_portal_password"
                        onclick="return confirm('Remove portal password? Customer will use PPPoE password instead.')"
                        style="padding:10px 14px;border-radius:9px;border:1.5px solid var(--ds-danger);
                               background:transparent;color:var(--ds-danger);
                               font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-trash"></i> Clear
                    </button>
                    <?php endif; ?>
                </div>
            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     CHANGE PASSWORD MODAL
═══════════════════════════════════════ -->
<div id="pwModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closePwModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(400px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:uvMIn .2s ease;overflow:hidden;">
        <div style="padding:15px 20px;background:linear-gradient(135deg,var(--ds-violet),var(--ds-violet));display:flex;align-items:center;justify-content:space-between;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-key"></i> Change PPPoE Password
            </h3>
            <button onclick="closePwModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;"><i class="fa fa-xmark"></i></button>
        </div>
        <div style="padding:20px;">
            <?php if (!empty($pw_msg ?? '')): ?>
            <div style="padding:10px 14px;border-radius:9px;margin-bottom:14px;font-size:13px;
                display:flex;align-items:center;gap:8px;
                background:<?= ($pw_type??'')==='success' ? 'color-mix(in srgb, var(--ds-success) 9%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 9%, transparent)' ?>;
                color:<?= ($pw_type??'')==='success' ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;
                border:1px solid <?= ($pw_type??'')==='success' ? 'color-mix(in srgb, var(--ds-success) 25%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 25%, transparent)' ?>;">
                <i class="fa fa-<?= ($pw_type??'')==='success' ? 'check-circle' : 'circle-exclamation' ?>"></i>
                <?= htmlspecialchars($pw_msg ?? '') ?>
            </div>
            <?php endif; ?>
            <form method="post" id="pwForm">
                <div style="margin-bottom:14px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-user" style="margin-right:4px;"></i> Username
                    </label>
                    <div style="padding:8px 12px;border-radius:8px;background:color-mix(in srgb, var(--ds-violet) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-violet) 20%, transparent);font-family:monospace;font-size:14px;font-weight:700;color:var(--ds-violet);">
                        <?= htmlspecialchars($username) ?>
                    </div>
                </div>
                <div style="margin-bottom:14px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-lock" style="margin-right:4px;"></i> New Password
                    </label>
                    <div style="position:relative;">
                        <input type="password" name="new_password" id="pwNew" required minlength="6"
                            style="width:100%;padding:9px 40px 9px 12px;border-radius:8px;
                                   border:1.5px solid var(--border-input,var(--ds-line-strong));
                                   background:var(--bg-input);color:var(--text-primary);
                                   font-size:13px;font-family:inherit;outline:none;box-sizing:border-box;"
                            placeholder="Minimum 6 characters">
                        <button type="button" onclick="togglePwVis('pwNew',this)"
                            style="position:absolute;right:9px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--ds-ink-3);font-size:14px;padding:0;">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div style="margin-bottom:18px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-lock-open" style="margin-right:4px;"></i> Confirm Password
                    </label>
                    <div style="position:relative;">
                        <input type="password" name="confirm_password" id="pwConfirm" required minlength="6"
                            style="width:100%;padding:9px 40px 9px 12px;border-radius:8px;
                                   border:1.5px solid var(--border-input,var(--ds-line-strong));
                                   background:var(--bg-input);color:var(--text-primary);
                                   font-size:13px;font-family:inherit;outline:none;box-sizing:border-box;"
                            placeholder="Re-enter new password"
                            oninput="checkPwMatch()">
                        <button type="button" onclick="togglePwVis('pwConfirm',this)"
                            style="position:absolute;right:9px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--ds-ink-3);font-size:14px;padding:0;">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                    <div id="pwMatchMsg" style="font-size:11.5px;margin-top:4px;display:none;"></div>
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="submit" name="inline_change_password"
                        style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;
                               padding:10px;border-radius:9px;border:none;background:var(--ds-violet);color:var(--ds-ink-inverse);
                               font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-floppy-disk"></i> Save Password
                    </button>
                    <button type="button" onclick="closePwModal()"
                        style="padding:10px 16px;border-radius:9px;border:1.5px solid var(--border-color);
                               background:var(--bg-card);color:var(--text-secondary);
                               font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                        Cancel
                    </button>
                </div>
            <?php echo csrf_field(); ?>
</form>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     CHANGE EXPIRY MODAL
═══════════════════════════════════════ -->
<div id="expModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closeExpiryModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(400px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:uvMIn .2s ease;overflow:hidden;">
        <div style="padding:15px 20px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-info));display:flex;align-items:center;justify-content:space-between;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-calendar-days"></i> Change Expiry
            </h3>
            <button onclick="closeExpiryModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;"><i class="fa fa-xmark"></i></button>
        </div>
        <div style="padding:20px;">
            <?php if (!empty($exp_msg ?? '')): ?>
            <div style="padding:10px 14px;border-radius:9px;margin-bottom:14px;font-size:13px;
                display:flex;align-items:center;gap:8px;
                background:<?= ($exp_type??'')==='success' ? 'color-mix(in srgb, var(--ds-success) 9%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 9%, transparent)' ?>;
                color:<?= ($exp_type??'')==='success' ? 'var(--ds-success)' : 'var(--ds-danger)' ?>;
                border:1px solid <?= ($exp_type??'')==='success' ? 'color-mix(in srgb, var(--ds-success) 25%, transparent)' : 'color-mix(in srgb, var(--ds-danger) 25%, transparent)' ?>;">
                <i class="fa fa-<?= ($exp_type??'')==='success' ? 'check-circle' : 'circle-exclamation' ?>"></i>
                <?= htmlspecialchars($exp_msg ?? '') ?>
            </div>
            <?php endif; ?>
            <?php if (($user['connection_type'] ?? 'pppoe') === 'static' && !empty($user['static_ip'])): ?>
            <div style="padding:10px 14px;background:var(--ds-brand-soft);border:1px solid var(--ds-accent);border-radius:8px;margin-bottom:14px;font-size:13px;color:var(--ds-brand-active);">
                <i class="fa fa-ethernet"></i> <strong>Static IP User</strong> — IP <code><?= htmlspecialchars($user['static_ip']) ?></code> will be moved from <strong>isp_blacklist</strong> → <strong>isp_whitelist</strong> on MikroTik when saved.
            </div>
            <?php endif; ?>
            <form method="post" id="expForm">
                <div style="margin-bottom:14px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-user" style="margin-right:4px;"></i> Username
                    </label>
                    <div style="padding:8px 12px;border-radius:8px;background:color-mix(in srgb, var(--ds-brand) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-brand) 20%, transparent);font-family:monospace;font-size:14px;font-weight:700;color:var(--ds-brand);">
                        <?= htmlspecialchars($username) ?>
                    </div>
                </div>
                <div style="margin-bottom:6px;">
                    <label style="font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:var(--text-muted);display:block;margin-bottom:5px;">
                        <i class="fa fa-calendar-days" style="margin-right:4px;"></i> New Expiry Date
                    </label>
                    <input type="date" name="expiry" id="expDate" required value="<?= htmlspecialchars($user['expiry'] ?? '') ?>"
                        style="width:100%;padding:9px 12px;border-radius:8px;
                               border:1.5px solid var(--border-input,var(--ds-line-strong));
                               background:var(--bg-input);color:var(--text-primary);
                               font-size:13px;font-family:inherit;outline:none;box-sizing:border-box;">
                </div>
                <div style="font-size:11.5px;color:var(--text-muted);margin:8px 0 18px;">
                    <i class="fa fa-circle-info" style="margin-right:4px;"></i>
                    Saving extends the account and clears any block so the customer can reconnect.
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="submit" name="inline_change_expiry"
                        style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;
                               padding:10px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);
                               font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                        <i class="fa fa-floppy-disk"></i> Save Expiry
                    </button>
                    <button type="button" onclick="closeExpiryModal()"
                        style="padding:10px 16px;border-radius:9px;border:1.5px solid var(--border-color);
                               background:var(--bg-card);color:var(--text-secondary);
                               font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                        Cancel
                    </button>
                </div>
            <?php echo csrf_field(); ?>
        </form>
        </div>
    </div>
</div>

<script>
function openEditModal() {
    document.getElementById('editModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
}
function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
    document.body.style.overflow = '';
}
function openPwModal() {
    document.getElementById('pwModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    setTimeout(function(){ var el=document.getElementById('pwNew'); if(el) el.focus(); }, 150);
}
function closePwModal() {
    document.getElementById('pwModal').style.display = 'none';
    document.body.style.overflow = '';
}
function openExpiryModal() {
    document.getElementById('expModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    setTimeout(function(){ var el=document.getElementById('expDate'); if(el) el.focus(); }, 150);
}
function closeExpiryModal() {
    document.getElementById('expModal').style.display = 'none';
    document.body.style.overflow = '';
}
function togglePwVis(id, btn) {
    var el = document.getElementById(id);
    var showing = el.type === 'text';
    el.type = showing ? 'password' : 'text';
    btn.querySelector('i').className = showing ? 'fa fa-eye' : 'fa fa-eye-slash';
}
function checkPwMatch() {
    var a = document.getElementById('pwNew').value;
    var b = document.getElementById('pwConfirm').value;
    var msg = document.getElementById('pwMatchMsg');
    if (!b) { msg.style.display='none'; return; }
    msg.style.display = 'block';
    if (a === b) {
        msg.style.color = '#16a34a';
        msg.innerHTML = '<i class="fa fa-check" style="font-size:10px;"></i> Passwords match';
    } else {
        msg.style.color = '#dc2626';
        msg.innerHTML = '<i class="fa fa-xmark" style="font-size:10px;"></i> Passwords do not match';
    }
}
<?php if (!empty($pw_msg ?? '')): ?>
document.addEventListener('DOMContentLoaded', function() { openPwModal(); });
<?php endif; ?>
<?php if (!empty($exp_msg ?? '')): ?>
document.addEventListener('DOMContentLoaded', function() { openExpiryModal(); });
<?php endif; ?>
<?php if (!empty($loc_msg ?? '')): ?>
document.addEventListener('DOMContentLoaded', function() { openLocModal(); });
<?php endif; ?>
<?php if (!empty($portal_msg ?? '') && isset($portal_msg_type)): ?>
document.addEventListener('DOMContentLoaded', function() { openPortalPwModal(); });
<?php endif; ?>
</script>

<!-- ═══════════════════════════════════════
     GRACE MODAL
═══════════════════════════════════════ -->
<div id="graceModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closeGraceModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(420px,94vw);box-shadow:0 20px 60px rgba(0,0,0,.25);animation:uvMIn .2s ease;overflow:hidden;">

        <!-- Head -->
        <div style="padding:15px 20px;background:linear-gradient(135deg,var(--ds-warning),var(--ds-warning));display:flex;align-items:center;justify-content:space-between;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-shield-halved"></i> Admin Grace
                <span style="font-size:12px;font-weight:400;opacity:.85;">— manual days, max 30</span>
            </h3>
            <button onclick="closeGraceModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;"><i class="fa fa-xmark"></i></button>
        </div>

        <!-- Body -->
        <div style="padding:20px;">

            <?php if ($grace_used_flag): ?>
            <!-- Already given -->
            <div style="display:flex;align-items:center;gap:12px;padding:14px;background:color-mix(in srgb, var(--ds-warning) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-warning) 25%, transparent);border-radius:11px;margin-bottom:6px;">
                <i class="fa fa-lock" style="font-size:22px;color:var(--ds-warning);flex-shrink:0;"></i>
                <div>
                    <div style="font-size:14px;font-weight:700;color:var(--ds-warning);">Grace Already Given This Cycle</div>
                    <div style="font-size:13px;color:var(--text-secondary);margin-top:3px;">
                        <strong><?= $grace_days_db ?> day<?= $grace_days_db!=1?'s':'' ?></strong> granted
                        <?php if ($grace_given_at): ?>on <?= date('d M Y, H:i', strtotime($grace_given_at)) ?><?php endif; ?>
                    </div>
                    <div style="font-size:11.5px;color:var(--text-muted);margin-top:4px;">Will be deducted on next renewal · Resets automatically</div>
                </div>
            </div>
            <button onclick="closeGraceModal()" style="width:100%;margin-top:12px;padding:9px;border-radius:9px;border:1.5px solid var(--border-color);background:var(--bg-card);color:var(--text-secondary);font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">Close</button>

            <?php else: ?>
            <!-- Quick 3-day -->
            <form method="post" onsubmit="return confirm('Grant 3 days of grace to <?= htmlspecialchars(addslashes($username)) ?>?')">
                <button type="submit" name="grace3"
                    style="display:flex;align-items:center;justify-content:space-between;width:100%;
                           padding:13px 16px;border-radius:11px;border:2px solid var(--ds-warning);
                           background:color-mix(in srgb, var(--ds-warning) 7%, transparent);cursor:pointer;font-family:inherit;
                           margin-bottom:10px;transition:all .15s;"
                    onmouseover="this.style.background='rgba(245,158,11,.15)'"
                    onmouseout="this.style.background='rgba(245,158,11,.07)'">
                    <span style="display:flex;align-items:center;gap:10px;">
                        <i class="fa fa-clock" style="font-size:18px;color:var(--ds-warning);"></i>
                        <span>
                            <span style="display:block;font-size:14px;font-weight:700;color:var(--text-primary);">Quick Grace — 3 Days</span>
                            <span style="display:block;font-size:12px;color:var(--text-muted);margin-top:1px;">Fixed 3-day extension</span>
                        </span>
                    </span>
                    <i class="fa fa-chevron-right" style="color:var(--ds-warning);font-size:12px;"></i>
                </button>
            <?php echo csrf_field(); ?>
</form>

            <!-- Custom days — manual entry, up to 30 -->
            <?php if (canEdit('customers')): ?>
            <form method="post" id="graceCustomForm">
                <div style="border:2px solid var(--ds-violet);border-radius:11px;padding:13px 16px;background:color-mix(in srgb, var(--ds-violet) 6%, transparent);">
                    <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
                        <i class="fa fa-wand-magic-sparkles" style="font-size:18px;color:var(--ds-violet);"></i>
                        <span>
                            <span style="display:block;font-size:14px;font-weight:700;color:var(--text-primary);">Admin Grace — Manual Days</span>
                            <span style="display:block;font-size:12px;color:var(--text-muted);margin-top:1px;">Enter any number of days (max 30)</span>
                        </span>
                    </div>

                    <!-- Quick presets -->
                    <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px;">
                        <?php foreach ([1, 3, 7, 15, 30] as $pd): ?>
                        <button type="button" class="gracePreset" data-days="<?= $pd ?>"
                            style="padding:5px 12px;border-radius:7px;border:1.5px solid var(--ds-violet-soft);background:var(--ds-ink-inverse);
                                   color:var(--ds-violet);font-size:12px;font-weight:700;cursor:pointer;font-family:inherit;">
                            <?= $pd ?>d
                        </button>
                        <?php endforeach; ?>
                    </div>

                    <div style="display:flex;align-items:center;gap:8px;">
                        <input type="number" name="grace_days" id="graceCustomDays"
                            value="<?= (int)$grace_default_days ?>" min="1" max="30" step="1"
                            oninput="gracePreview();"
                            style="width:78px;padding:8px 10px;border-radius:8px;
                                   border:1.5px solid var(--border-color);
                                   background:var(--bg-input);color:var(--text-primary);
                                   font-size:15px;font-weight:700;text-align:center;font-family:inherit;outline:none;">
                        <span style="font-size:13px;color:var(--text-muted);">days</span>
                        <button type="submit" name="admin_grace"
                            style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:6px;
                                   padding:8px 14px;border-radius:8px;border:none;background:var(--ds-violet);color:var(--ds-ink-inverse);
                                   font-size:13px;font-weight:700;cursor:pointer;font-family:inherit;">
                            <i class="fa fa-wand-magic-sparkles"></i> Grant Admin Grace
                        </button>
                    </div>

                    <!-- Live preview -->
                    <div id="gracePreview" style="margin-top:10px;padding:9px 11px;border-radius:8px;
                         background:color-mix(in srgb, var(--ds-violet) 8%, transparent);border:1px solid color-mix(in srgb, var(--ds-violet) 18%, transparent);
                         font-size:12px;color:var(--text-secondary);line-height:1.5;">
                        <i class="fa fa-calendar-days" style="color:var(--ds-violet);margin-right:5px;"></i>
                        <span id="gracePreviewText">Select the number of days</span>
                    </div>
                </div>
            <?php echo csrf_field(); ?>
</form>
            <?php endif; ?>

            <div style="font-size:11px;color:var(--text-muted);margin-top:10px;text-align:center;">
                <i class="fa fa-circle-info" style="margin-right:3px;"></i>
                Grace days will be deducted from the next renewal period
            </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════
     PLAN CHANGE MODAL
═══════════════════════════════════════ -->
<div id="planModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:9999;align-items:center;justify-content:center;" onclick="if(event.target===this)closePlanModal()">
    <div style="background:var(--bg-card);border-radius:16px;width:min(480px,94vw);max-height:88vh;overflow-y:auto;box-shadow:0 20px 60px rgba(0,0,0,.25);animation:uvMIn .2s ease;">

        <!-- Head -->
        <div style="padding:15px 20px;background:linear-gradient(135deg,var(--ds-brand),var(--ds-violet));display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:1;border-radius:16px 16px 0 0;">
            <h3 style="margin:0;color:var(--ds-ink-inverse);font-size:15px;display:flex;align-items:center;gap:9px;">
                <i class="fa fa-wifi"></i> Change Plan
                <span style="font-size:12px;font-weight:400;opacity:.85;">— <?= htmlspecialchars($username) ?></span>
            </h3>
            <button onclick="closePlanModal()" style="background:rgba(255,255,255,.2);border:none;width:30px;height:30px;border-radius:8px;cursor:pointer;color:var(--ds-ink-inverse);font-size:16px;display:flex;align-items:center;justify-content:center;"><i class="fa fa-xmark"></i></button>
        </div>

        <!-- Current plan info -->
        <div style="padding:14px 20px;border-bottom:1px solid var(--border-color);background:color-mix(in srgb, var(--ds-brand) 4%, transparent);">
            <div style="font-size:11px;font-weight:700;color:var(--text-muted);text-transform:uppercase;letter-spacing:.4px;margin-bottom:4px;">Current Plan</div>
            <div style="font-size:14px;font-weight:700;color:var(--ds-brand);">
                <?= htmlspecialchars($plan['name'] ?? '—') ?>
                <span style="font-size:12px;color:var(--text-muted);font-weight:400;margin-left:6px;"><?= htmlspecialchars($plan['speed'] ?? '') ?></span>
            </div>
        </div>

        <!-- Plan list -->
        <form method="post" id="planChangeForm">
            <div style="padding:14px 20px;">
                <div style="font-size:12px;font-weight:700;color:var(--text-muted);margin-bottom:10px;text-transform:uppercase;letter-spacing:.4px;">Select New Plan</div>
                <div style="display:flex;flex-direction:column;gap:7px;" id="planRadioList">
                    <?php
                    $gradients_plan = ['#2563eb','#7c3aed','#0891b2','#16a34a','#dc2626','#c2410c'];
                    foreach ($all_plans as $ai => $ap):
                        $is_cur = ($ap['id'] == ($user['plan_id']??0));
                        $gc = $gradients_plan[$ai % count($gradients_plan)];
                    ?>
                    <label style="display:flex;align-items:center;gap:12px;padding:11px 14px;
                        border-radius:10px;cursor:pointer;border:2px solid <?= $is_cur ? $gc : 'var(--border-color)' ?>;
                        background:<?= $is_cur ? "rgba(37,99,235,.06)" : 'var(--bg-input,#f8fafc)' ?>;
                        transition:all .15s;" class="plan-opt"
                        onmouseover="if(!this.querySelector('input').checked){this.style.borderColor='<?= $gc ?>';this.style.background='rgba(37,99,235,.04)'}"
                        onmouseout="if(!this.querySelector('input').checked){this.style.borderColor='var(--border-color)';this.style.background='var(--bg-input,#f8fafc)'}">
                        <input type="radio" name="new_plan_id" value="<?= $ap['id'] ?>"
                            <?= $is_cur ? 'checked' : '' ?>
                            onchange="updatePlanSelect(this, '<?= $gc ?>')"
                            style="width:16px;height:16px;accent-color:<?= $gc ?>;flex-shrink:0;">
                        <div style="flex:1;min-width:0;">
                            <div style="font-size:13.5px;font-weight:700;color:var(--text-primary);">
                                <?= htmlspecialchars($ap['name']) ?>
                                <?php if ($is_cur): ?>
                                <span style="font-size:10px;background:color-mix(in srgb, var(--ds-brand) 12%, transparent);color:var(--ds-brand);padding:1px 7px;border-radius:10px;font-weight:700;margin-left:4px;">Current</span>
                                <?php endif; ?>
                            </div>
                            <div style="font-size:12px;color:var(--text-muted);margin-top:2px;">
                                <i class="fa fa-gauge-high" style="font-size:10px;margin-right:3px;"></i><?= htmlspecialchars($ap['speed']) ?>
                                &nbsp;·&nbsp;
                                <i class="fa fa-money-bill" style="font-size:10px;margin-right:3px;"></i>Rs <?= number_format($ap['price']) ?>/mo
                            </div>
                        </div>
                        <i class="fa fa-circle-check" style="color:<?= $gc ?>;font-size:18px;<?= $is_cur ? '' : 'display:none' ?>" class="plan-check-<?= $ap['id'] ?>" id="planCheck<?= $ap['id'] ?>"></i>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div style="padding:14px 20px;border-top:1px solid var(--border-color);background:var(--bg-input,var(--ds-surface-2));display:flex;gap:10px;position:sticky;bottom:0;">
                <button type="submit" name="quick_plan_change"
                    onclick="return confirm('Change plan for <?= htmlspecialchars(addslashes($username)) ?>?')"
                    style="flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;
                           padding:10px 20px;border-radius:9px;border:none;background:var(--ds-brand);color:var(--ds-ink-inverse);
                           font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;">
                    <i class="fa fa-check-circle"></i> Apply Plan Change
                </button>
                <button type="button" onclick="closePlanModal()"
                    style="padding:10px 16px;border-radius:9px;border:1.5px solid var(--border-color);
                           background:var(--bg-card);color:var(--text-secondary);
                           font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;">
                    Cancel
                </button>
            </div>
        <?php echo csrf_field(); ?>
</form>
    </div>
</div>

<style>
@keyframes uvMIn {
    from { opacity:0; transform:scale(.95) translateY(-10px); }
    to   { opacity:1; transform:scale(1)   translateY(0); }
}
</style>

<script>
/* Base date the grace is added to: the customer's current expiry if it is
   still in the future, otherwise today (mirrors applyGraceDays()). */
var GRACE_BASE_DATE  = <?= json_encode($grace_base_date ?? null) ?>;
var GRACE_BASE_PAST = <?= $grace_base_past ? 'true' : 'false' ?>;

function openGraceModal() {
    var m = document.getElementById('graceModal');
    m.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}
function closeGraceModal() {
    document.getElementById('graceModal').style.display = 'none';
    document.body.style.overflow = '';
}

/* ── Admin Grace: live preview of the new expiry date ─────────────────── */
function gracePreview() {
    var inp  = document.getElementById('graceCustomDays');
    var out  = document.getElementById('gracePreviewText');
    if (!inp || !out) return;
    var d = parseInt(inp.value, 10);
    if (isNaN(d) || d < 1) {
        out.textContent = 'Enter a number of days (1–30)';
        return;
    }
    if (d > 30) d = 30;
    var base = GRACE_BASE_DATE ? new Date(GRACE_BASE_DATE) : new Date();
    if (GRACE_BASE_PAST) base = new Date();                 /* already expired -> starts today */
    var now = new Date(); now.setHours(0,0,0,0);
    if (!GRACE_BASE_PAST && base < now) base = now;
    var nd = new Date(base.getTime() + d * 86400000);
    var fmt = function(x){ return x.toLocaleDateString('en-GB',{day:'2-digit',month:'short',year:'numeric'}); };
    out.innerHTML = 'New expiry: <strong>' + fmt(nd) + '</strong> '
                  + '(from ' + fmt(base) + ' + ' + d + ' day' + (d===1?'':'s') + ')'
                  + '<br><span style="font-size:11px;opacity:.8;">These days are deducted on the next recharge.</span>';
}

/* Preset day buttons */
document.addEventListener('DOMContentLoaded', function () {
    var presets = document.querySelectorAll('.gracePreset');
    presets.forEach(function (b) {
        b.addEventListener('click', function () {
            var inp = document.getElementById('graceCustomDays');
            if (!inp) return;
            inp.value = b.getAttribute('data-days');
            gracePreview();
        });
    });
    gracePreview();
});
function openPlanModal() {
    var m = document.getElementById('planModal');
    m.style.display = 'flex';
    document.body.style.overflow = 'hidden';
}
function closePlanModal() {
    document.getElementById('planModal').style.display = 'none';
    document.body.style.overflow = '';
}
function updatePlanSelect(radio, color) {
    /* Update all labels */
    document.querySelectorAll('#planRadioList label').forEach(function(lbl) {
        var inp = lbl.querySelector('input');
        if (inp.checked) {
            lbl.style.borderColor = color;
            lbl.style.background  = 'rgba(37,99,235,.06)';
        } else {
            lbl.style.borderColor = 'var(--border-color)';
            lbl.style.background  = 'var(--bg-input,#f8fafc)';
        }
        /* Show/hide check icon */
        var ico = lbl.querySelector('i.fa-circle-check');
        if (ico) ico.style.display = inp.checked ? '' : 'none';
    });
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeGraceModal();
        closePlanModal();
        closeLocModal();
        closePwModal();
        closeExpiryModal();
        closeEditModal();
        closePortalPwModal();
    }
});

function openPortalPwModal() {
    document.getElementById('portalPwModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
    setTimeout(function(){ var el=document.getElementById('ppModalNew'); if(el) el.focus(); }, 150);
}
function closePortalPwModal() {
    document.getElementById('portalPwModal').style.display = 'none';
    document.body.style.overflow = '';
}
function checkPortalPwMatch() {
    var a = document.getElementById('ppModalNew').value;
    var b = document.getElementById('ppModalConf').value;
    var msg = document.getElementById('ppMatchMsg');
    if (!b) { msg.style.display='none'; return; }
    msg.style.display = 'block';
    if (a === b) {
        msg.style.color = '#16a34a';
        msg.innerHTML = '<i class="fa fa-check" style="font-size:10px;"></i> Passwords match';
    } else {
        msg.style.color = '#dc2626';
        msg.innerHTML = '<i class="fa fa-xmark" style="font-size:10px;"></i> Passwords do not match';
    }
}

function openLocModal() {
    document.getElementById('locModal').style.display = 'flex';
    document.body.style.overflow = 'hidden';
}
function closeLocModal() {
    document.getElementById('locModal').style.display = 'none';
    document.body.style.overflow = '';
}
function parseGPSPaste() {
    var raw = document.getElementById('gpsPaste').value.trim();
    /* Supports: "27.7172, 85.3240" or "27.7172 85.3240" */
    var parts = raw.split(/[,\s]+/);
    if (parts.length >= 2) {
        document.getElementById('locLat').value = parts[0].trim();
        document.getElementById('locLng').value = parts[1].trim();
        document.getElementById('gpsPaste').value = '';
    } else {
        alert('Could not parse. Use format: 27.7172, 85.3240');
    }
}

/* Portal toggle — live visual update without submit */
var portalToggle = document.getElementById('portalToggle');
if (portalToggle) {
    portalToggle.addEventListener('change', function() {
        var on  = this.checked;
        var sl  = document.getElementById('portalSlider');
        var kn  = document.getElementById('portalKnob');
        if (sl) sl.style.background = on ? '#16a34a' : '#94a3b8';
        if (kn) kn.style.left = on ? '23px' : '3px';
    });
}
</script>

<?php include 'includes/footer.php'; ?>

<script>
/* ── Close action dropdown when clicking outside ── */
document.addEventListener('click', function() {
    document.getElementById('actionDropdown')?.classList.remove('open');
});

/* ── Live session timer ───────────────────────────── */
<?php if ($is_online && $session): ?>
(function() {
    const startSeconds = <?= (int)($session['session_seconds'] ?? 0) ?>;
    let elapsed = startSeconds;
    const el = document.getElementById('sessionTimer');
    function tick() {
        elapsed++;
        const h = Math.floor(elapsed / 3600);
        const m = Math.floor((elapsed % 3600) / 60);
        const s = elapsed % 60;
        el.textContent = String(h).padStart(2,'0') + ':' + String(m).padStart(2,'0') + ':' + String(s).padStart(2,'0');
    }
    setInterval(tick, 1000);
    tick();
})();
<?php endif; ?>

/* ── Auto MAC lock polling ────────────────────────── */
(function() {
    let reloaded = false;
    setInterval(function() {
        fetch("auto_mac_lock.php", {
            method: "POST",
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: "username=<?= urlencode($username_raw) ?>"
        })
        .then(function(r) { return r.json(); })
        .then(function(d) {
            /* The badge is server-rendered, so refresh once when the lock
               actually changes (first lock / re-lock / mirror repair). */
            if (!reloaded && ['locked_first','locked_recapture','mirrored'].indexOf(d.action) !== -1) {
                reloaded = true;
                location.reload();
            }
        })
        .catch(function() {});
    }, 15000);
})();
</script>
