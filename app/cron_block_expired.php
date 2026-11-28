<?php
/*
 * cron_block_expired.php
 * Run: every 10 min via /etc/cron.d/isp-system
 *
 * PPPoE users: sets blocked=1, status='blocked' (display / reporting only).
 * Static users: adds IP to MikroTik isp_blacklist (firewall drop).
 *
 * IMPORTANT — how the PPPoE "EXPIRED pool" actually works:
 * it is NOT driven by this script and NOT driven by the `blocked` flag.
 * FreeRADIUS decides it at authentication time:
 *
 *   mods-config/sql/main/mysql/queries.conf :: authorize_reply_query
 *     UNIONs a synthetic row
 *         Framed-Pool := EXPIRED
 *     for every customer where
 *         expiry <= CURDATE()  AND  status <> 'inactive'
 *
 *     There is no on_hold test: a real hold pushes expiry ten years out and
 *     adds Auth-Type := Reject, so it never matches. Rows that only carry
 *     on_hold = 1 with a real past expiry are legacy imports where the hold
 *     was never applied — they must be treated as expired, not skipped.
 *
 *   sites-available/default :: authorize
 *     then drops the radcheck "Expiration" check-item for those users so
 *     rlm_expiration cannot hard-reject them.
 *
 * Net effect: an expired customer still connects, but the MikroTik NAS
 * hands them an address from the EXPIRED pool (10.10.10.0/24) instead of
 * the normal ppp pool (172.15.15.0/24). Renewing simply moves `expiry`
 * into the future, which removes the attribute on the next login.
 *
 * See deploy/patch_freeradius_expired_pool.py (idempotent, --revert).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/api/routeros_api.class.php';

@mkdir(__DIR__ . '/logs', 0755, true);

$today = date('Y-m-d');

/* Find all newly expired users — not already blocked.
   No on_hold test: a genuine hold has expiry +10 years, so it can never be
   selected here. Rows with on_hold = 1 but a real past expiry are legacy
   imports whose hold was never applied; skipping them left expired customers
   online on a normal pool (free service). */
$expired = $conn->query("
    SELECT c.username,
           COALESCE(c.connection_type, 'pppoe') AS connection_type,
           c.static_ip,
           c.router_nas_id
    FROM customers c
    WHERE c.expiry <= '$today'
      AND c.blocked = 0
      AND c.status != 'inactive'
")->fetch_all(MYSQLI_ASSOC);

if (empty($expired)) {
    $log = date('Y-m-d H:i:s') . " — No newly expired users.\n";
    file_put_contents(__DIR__ . '/logs/block_expired.log', $log, FILE_APPEND);
    echo $log;
    exit;
}

/* Check if static columns exist */
$has_static = $conn->query("SHOW COLUMNS FROM customers LIKE 'connection_type'")->num_rows > 0;

/* Load MikroTik helper */
$mikrotik_loaded = file_exists(__DIR__ . '/includes/mikrotik_static.php');
if ($mikrotik_loaded) require_once __DIR__ . '/includes/mikrotik_static.php';

$blocked_pppoe  = 0;
$blocked_static = 0;
$failed_static  = 0;

foreach ($expired as $u) {
    $u_s  = $conn->real_escape_string($u['username']);
    $type = $has_static ? ($u['connection_type'] ?? 'pppoe') : 'pppoe';
    $sip  = trim($u['static_ip'] ?? '');

    /* Mark blocked in DB for all types (prepared statement) */
    $stmt_block = $conn->prepare("UPDATE customers SET blocked=1, status='blocked' WHERE username=?");
    $stmt_block->bind_param("s", $u['username']);
    $stmt_block->execute();

    /* Remove any leftover Auth-Type=Reject (shouldn't exist but clean up) */
    $stmt_auth = $conn->prepare("DELETE FROM radcheck WHERE username=? AND attribute='Auth-Type'");
    $stmt_auth->bind_param("s", $u['username']);
    $stmt_auth->execute();

    if ($type === 'static') {
        /* Static user — block via MikroTik firewall address-list */
        if (!$sip) {
            /* No static IP set — just DB block is enough */
            $blocked_static++;
            continue;
        }

        if ($mikrotik_loaded && function_exists('mikrotik_blacklist_add')) {
            $result = mikrotik_blacklist_add($conn, $u['username'], $sip);
            if ($result) {
                $blocked_static++;
            } else {
                /* MikroTik API failed — try direct API as fallback */
                $nas_list = $u['router_nas_id']
                    ? $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE id={$u['router_nas_id']} AND status=1")->fetch_all(MYSQLI_ASSOC)
                    : $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);

                $added = false;
                foreach ($nas_list as $nas) {
                    try {
                        $API = new RouterosAPI();
                        $API->port = (int)($nas['api_port'] ?? 8728);
                        if (!@$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) continue;

                        /* Remove from whitelist */
                        $wl = $API->comm('/ip/firewall/address-list/print', ['?address' => $sip, '?list' => 'isp_whitelist']);
                        foreach ($wl as $e) if (!empty($e['.id'])) $API->comm('/ip/firewall/address-list/remove', ['.id' => $e['.id']]);

                        /* Add to blacklist */
                        $bl = $API->comm('/ip/firewall/address-list/print', ['?address' => $sip, '?list' => 'isp_blacklist']);
                        if (empty($bl)) {
                            $API->comm('/ip/firewall/address-list/add', [
                                'address' => $sip,
                                'list'    => 'isp_blacklist',
                                'comment' => $u['username'],
                            ]);
                        }
                        $API->disconnect();
                        $added = true;
                        break;
                    } catch (Exception $e) {
                        @$API->disconnect();
                    }
                }
                $added ? $blocked_static++ : $failed_static++;
            }
        } else {
            /* mikrotik_static.php not available — direct API */
            $nas_list = $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);
            $added = false;
            foreach ($nas_list as $nas) {
                try {
                    $API = new RouterosAPI();
                    $API->port = (int)($nas['api_port'] ?? 8728);
                    if (!@$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) continue;
                    $wl = $API->comm('/ip/firewall/address-list/print', ['?address' => $sip, '?list' => 'isp_whitelist']);
                    foreach ($wl as $e) if (!empty($e['.id'])) $API->comm('/ip/firewall/address-list/remove', ['.id' => $e['.id']]);
                    $bl = $API->comm('/ip/firewall/address-list/print', ['?address' => $sip, '?list' => 'isp_blacklist']);
                    if (empty($bl)) {
                        $API->comm('/ip/firewall/address-list/add', [
                            'address' => $sip,
                            'list'    => 'isp_blacklist',
                            'comment' => $u['username'],
                        ]);
                    }
                    $API->disconnect();
                    $added = true;
                    break;
                } catch (Exception $e) { @$API->disconnect(); }
            }
            $added ? $blocked_static++ : $failed_static++;
        }
    } else {
        /* PPPoE user — nothing else to do here.
           The EXPIRED pool is applied by FreeRADIUS at auth time from
           customers.expiry (see the file header), not from this flag. */
        $blocked_pppoe++;
    }
}

$ts  = date('Y-m-d H:i:s');
$log = "$ts — Blocked PPPoE=$blocked_pppoe Static=$blocked_static Failed=$failed_static\n";
file_put_contents(__DIR__ . '/logs/block_expired.log', $log, FILE_APPEND);
echo $log;