<?php
/*
 * includes/mikrotik_static.php
 *
 * Manages static IP users on MikroTik:
 *   - isp_whitelist address-list  (active users)
 *   - isp_blacklist address-list  (expired/blocked)
 *   - Simple Queue                (bandwidth + graph data)
 *
 * One-time MikroTik firewall rules (run on each router):
 *   /ip firewall filter add chain=forward src-address-list=isp_blacklist action=drop place-before=0 comment="ISP Blocked"
 *   /ip firewall filter add chain=forward dst-address-list=isp_blacklist action=drop place-before=1 comment="ISP Blocked"
 */

require_once __DIR__ . '/../api/routeros_api.class.php';

/* ─────────────────────────────────────────
   PUBLIC FUNCTIONS
───────────────────────────────────────── */

/**
 * Called when static user is CREATED or RENEWED.
 * - Removes from blacklist
 * - Adds to whitelist
 * - Creates Simple Queue if not exists
 */
function mikrotik_whitelist_add($conn, $username, $static_ip = null) {
    $cust = _get_static_cust($conn, $username, $static_ip);
    if (!$cust || !$cust['static_ip']) return false;

    $ip       = $cust['static_ip'];
    $speed    = _get_speed($conn, $username);
    $nas_list = _get_nas_list($conn, $cust['router_nas_id']);

    $done = false;
    foreach ($nas_list as $nas) {
        $api = _connect($nas);
        if (!$api) continue;
        try {
            _remove_from_list($api, $ip, 'isp_blacklist');
            _add_to_list($api, $ip, 'isp_whitelist', $username);
            _queue_ensure($api, $username, $ip, $speed);
            $api->disconnect();
            $done = true;
            break;
        } catch (Exception $e) {
            @$api->disconnect();
        }
    }
    return $done;
}

/**
 * Called when static user EXPIRES or is BLOCKED.
 * - Removes from whitelist
 * - Adds to blacklist
 * - Keeps queue (so graph still works, just blocked at firewall)
 */
function mikrotik_blacklist_add($conn, $username, $static_ip = null) {
    $cust = _get_static_cust($conn, $username, $static_ip);
    if (!$cust || !$cust['static_ip']) return false;

    $ip       = $cust['static_ip'];
    $nas_list = _get_nas_list($conn, $cust['router_nas_id']);

    $done = false;
    foreach ($nas_list as $nas) {
        $api = _connect($nas);
        if (!$api) continue;
        try {
            _remove_from_list($api, $ip, 'isp_whitelist');
            _add_to_list($api, $ip, 'isp_blacklist', $username);
            $api->disconnect();
            $done = true;
            break;
        } catch (Exception $e) {
            @$api->disconnect();
        }
    }
    return $done;
}

/**
 * Called when static user is DELETED.
 * - Removes from both lists
 * - Deletes Simple Queue
 */
function mikrotik_remove_all($conn, $username, $static_ip = null) {
    $cust = _get_static_cust($conn, $username, $static_ip);
    if (!$cust || !$cust['static_ip']) return false;

    $ip       = $cust['static_ip'];
    $nas_list = _get_nas_list($conn, $cust['router_nas_id']);

    foreach ($nas_list as $nas) {
        $api = _connect($nas);
        if (!$api) continue;
        try {
            _remove_from_list($api, $ip, 'isp_whitelist');
            _remove_from_list($api, $ip, 'isp_blacklist');
            _queue_remove($api, $username, $ip);
            $api->disconnect();
        } catch (Exception $e) {
            @$api->disconnect();
        }
    }
    return true;
}

/**
 * Update queue speed (called when plan changes).
 */
function mikrotik_queue_update_speed($conn, $username, $static_ip = null) {
    $cust = _get_static_cust($conn, $username, $static_ip);
    if (!$cust || !$cust['static_ip']) return false;

    $ip       = $cust['static_ip'];
    $speed    = _get_speed($conn, $username);
    $nas_list = _get_nas_list($conn, $cust['router_nas_id']);

    foreach ($nas_list as $nas) {
        $api = _connect($nas);
        if (!$api) continue;
        try {
            _queue_ensure($api, $username, $ip, $speed);
            $api->disconnect();
            return true;
        } catch (Exception $e) {
            @$api->disconnect();
        }
    }
    return false;
}

/* ─────────────────────────────────────────
   INTERNAL HELPERS
───────────────────────────────────────── */

function _get_static_cust($conn, $username, $static_ip) {
    $u_s = $conn->real_escape_string($username);
    $r   = $conn->query("SELECT connection_type, static_ip, router_nas_id FROM customers WHERE username='$u_s' LIMIT 1")->fetch_assoc();
    if (!$r) return null;
    if ($static_ip) $r['static_ip'] = $static_ip;
    return $r;
}

function _get_speed($conn, $username) {
    $u_s = $conn->real_escape_string($username);
    $r   = $conn->query("
        SELECT p.speed FROM customers c
        JOIN plans p ON c.plan_id = p.id
        WHERE c.username='$u_s' LIMIT 1
    ")->fetch_assoc();
    return $r['speed'] ?? '10M/10M';
}

function _get_nas_list($conn, $router_nas_id) {
    if ($router_nas_id) {
        $r = $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE id=$router_nas_id AND status=1 LIMIT 1");
        if ($r && $r->num_rows > 0) return [$r->fetch_assoc()];
    }
    return $conn->query("SELECT ip_address,api_user,api_pass,api_port FROM nas WHERE status=1 ORDER BY id")->fetch_all(MYSQLI_ASSOC);
}

function _connect($nas) {
    $nas_ip   = $nas['ip_address'];
    $api_user = $nas['api_user'] ?? '';
    $api_pass = $nas['api_pass'] ?? '';
    $api_port = (int)($nas['api_port'] ?? 8728);
    if (!$nas_ip || !$api_user) return null;
    $API = new RouterosAPI();
    $API->port = $api_port;
    if (!@$API->connect($nas_ip, $api_user, $api_pass)) return null;
    return $API;
}

function _remove_from_list($api, $ip, $list) {
    $entries = $api->comm('/ip/firewall/address-list/print', [
        '?address' => $ip,
        '?list'    => $list,
    ]);
    foreach ($entries as $e) {
        if (!empty($e['.id']))
            $api->comm('/ip/firewall/address-list/remove', ['.id' => $e['.id']]);
    }
}

function _add_to_list($api, $ip, $list, $comment = '') {
    $existing = $api->comm('/ip/firewall/address-list/print', [
        '?address' => $ip,
        '?list'    => $list,
    ]);
    if (!empty($existing)) return;
    $api->comm('/ip/firewall/address-list/add', [
        'address' => $ip,
        'list'    => $list,
        'comment' => $comment,
    ]);
}

/**
 * Create Simple Queue if not exists, or update speed if it does.
 * Queue name = username, target = IP/32
 */
function _queue_ensure($api, $username, $ip, $speed) {
    /* Normalise speed — MikroTik format: "10M/10M" or "10240k/10240k" */
    $max_limit = _normalise_speed($speed);

    /* Check existing queue by name or target */
    $existing = $api->comm('/queue/simple/print');
    $queue_id = null;

    foreach ($existing as $q) {
        $qname   = $q['name']   ?? '';
        $qtarget = explode('/', $q['target'] ?? '')[0];
        if (strcasecmp($qname, $username) === 0 || $qtarget === $ip) {
            $queue_id = $q['.id'] ?? null;
            break;
        }
    }

    if ($queue_id) {
        /* Update existing queue speed */
        $api->comm('/queue/simple/set', [
            '.id'       => $queue_id,
            'max-limit' => $max_limit,
            'name'      => $username,
            'target'    => $ip . '/32',
        ]);
    } else {
        /* Create new queue */
        $api->comm('/queue/simple/add', [
            'name'      => $username,
            'target'    => $ip . '/32',
            'max-limit' => $max_limit,
            'comment'   => 'ISP-System auto',
        ]);
    }
}

function _queue_remove($api, $username, $ip) {
    $existing = $api->comm('/queue/simple/print');
    foreach ($existing as $q) {
        $qname   = $q['name']   ?? '';
        $qtarget = explode('/', $q['target'] ?? '')[0];
        if (strcasecmp($qname, $username) === 0 || $qtarget === $ip) {
            if (!empty($q['.id']))
                $api->comm('/queue/simple/remove', ['.id' => $q['.id']]);
        }
    }
}

/**
 * Convert plan speed string to MikroTik max-limit format.
 * Input: "100M/100M", "100M", "10240k/10240k", "100Mbps/100Mbps"
 * Output: "100M/100M"
 */
function _normalise_speed($speed) {
    if (!$speed) return '10M/10M';
    $speed = strtoupper(trim($speed));
    $speed = str_replace('BPS', '', $speed);
    $speed = str_replace('MBPS', 'M', $speed);
    $speed = str_replace('KBPS', 'K', $speed);
    /* If no "/" then use same for up and down */
    if (strpos($speed, '/') === false) $speed = $speed . '/' . $speed;
    return $speed;
}
