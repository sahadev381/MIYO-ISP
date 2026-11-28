<?php
/**
 * bulk_update.php — apply one or more field changes to many customers at once.
 *
 * Called by the "Bulk Edit" button on users.php. JSON in, JSON out.
 *
 * Target selection (POST `scope`):
 *   selected  -> usernames[] posted by the checkboxes (this page only)
 *   filter    -> every customer matching the CURRENT filter on users.php.
 *                The filter is rebuilt with includes/customer_filter.php, the
 *                same helper users.php uses, so the bulk action can never hit a
 *                different set than the list is showing.
 *
 * Fields are opt-in: each block is applied only when its `set_*` flag is sent.
 *   set_plan   + plan_id                        -> customers.plan_id + radreply rate limit
 *   set_type   + customer_type_id (0 = clear)   -> customers.customer_type_id
 *   set_branch + branch_id                      -> customers.branch_id (superadmin only)
 *   set_expiry + expiry_mode/value              -> customers.expiry + radcheck Expiration
 *   set_status + status                         -> customers.status/blocked + radcheck Auth-Type
 *
 * Everything that FreeRADIUS reads at authentication time is written in the
 * same transaction as the customer row, otherwise the list would show one thing
 * while the NAS still enforces another. Live sessions are then dropped so the
 * new attributes take effect immediately (RADIUS is only consulted at auth).
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

function jfail(string $msg, int $code = 400): void
{
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $msg]);
    exit;
}

function jok(array $payload): void
{
    echo json_encode(['status' => 'ok'] + $payload);
    exit;
}

/** Quote a list of values for an IN (...) clause. */
function sql_in(array $vals, mysqli $conn): string
{
    return implode(',', array_map(
        fn($v) => "'" . $conn->real_escape_string((string)$v) . "'",
        $vals
    ));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jfail('POST required.', 405);

/* CSRF — csrf_verify() dies with an HTML page, which a fetch() cannot read. */
$tok = (string)($_POST['csrf_token'] ?? '');
if ($tok === '' || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $tok))
    jfail('Your session token expired. Reload the page and try again.', 403);

if (!canEdit('customers'))
    jfail('You do not have permission to edit customers.', 403);

/* ── 1. Resolve the target set ──────────────────────────────────────────── */
$scope = (string)($_POST['scope'] ?? 'selected');

if ($scope === 'filter') {
    require_once __DIR__ . '/includes/customer_filter.php';
    $has_ctype = $conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows > 0;
    $fp    = customer_filter_params($_POST);
    $where = customer_filter_where($conn, $fp, $has_ctype);

    $res = $conn->query("SELECT c.username
                         FROM customers c
                         LEFT JOIN plans p    ON c.plan_id   = p.id
                         LEFT JOIN branches b ON c.branch_id = b.id
                         $where");
    if (!$res) jfail('Could not resolve the filter: ' . $conn->error, 500);

    $targets = [];
    while ($x = $res->fetch_assoc()) $targets[] = $x['username'];
} else {
    $raw = $_POST['usernames'] ?? [];
    if (!is_array($raw)) jfail('No customers were selected.');

    $targets = [];
    foreach ($raw as $u) {
        $u = trim((string)$u);
        if ($u !== '') $targets[$u] = true;
    }
    $targets = array_keys($targets);

    /* A non-superadmin may only touch customers inside their own branch,
       whatever the client posts. (The filter path already enforces this via
       branchWhere() inside customer_filter_where().) */
    if ($targets && !isSuperAdmin()) {
        $allowed = [];
        foreach (array_chunk($targets, 500) as $chunk) {
            $in = sql_in($chunk, $conn);
            $r  = $conn->query("SELECT username FROM customers
                                WHERE username IN ($in) AND " . branchWhere(''));
            if ($r) while ($x = $r->fetch_assoc()) $allowed[$x['username']] = true;
        }
        $targets = array_keys($allowed);
    }
}

$targets = array_values(array_unique($targets));
if (!$targets) jfail('No customers matched — nothing to update.');
if (count($targets) > 5000)
    jfail('That is ' . count($targets) . ' customers in one go. Narrow the filter to 5000 or fewer and repeat.');

/* ── 2. Work out what to change ─────────────────────────────────────────── */
$changes = [];          /* human-readable list for the response + audit log */
$plan      = null;
$ctype_set = false;  $ctype_val  = null;
$branch_set = false; $branch_val = null;
$expiry_set = false; $expiry_sql = ''; $expiry_desc = '';
$status_set = false; $status_val = ''; $status_desc = '';

if (!empty($_POST['set_plan'])) {
    $pid = (int)($_POST['plan_id'] ?? 0);
    if ($pid <= 0) jfail('Choose a package, or untick "Package".');
    $pr = $conn->query("SELECT id, name, speed FROM plans WHERE id = $pid");
    if (!$pr || !$pr->num_rows) jfail('That package no longer exists.');
    $plan = $pr->fetch_assoc();
    $changes[] = 'package → ' . $plan['name'] . ' (' . $plan['speed'] . ')';
}

if (!empty($_POST['set_type'])) {
    if ($conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows === 0)
        jfail('Customer types are not enabled on this installation.');
    $ctype_set = true;
    $ctype_val = (int)($_POST['customer_type_id'] ?? 0);
    if ($ctype_val > 0) {
        $ct = $conn->query("SELECT name FROM customer_types WHERE id = $ctype_val")->fetch_assoc();
        if (!$ct) jfail('That customer type no longer exists.');
        $changes[] = 'type → ' . $ct['name'];
    } else {
        $ctype_val = null;
        $changes[] = 'type → cleared';
    }
}

if (!empty($_POST['set_branch'])) {
    if (!isSuperAdmin()) jfail('Only a superadmin can move customers between branches.', 403);
    $branch_set = true;
    $branch_val = (int)($_POST['branch_id'] ?? 0);
    if ($branch_val <= 0) jfail('Choose a branch, or untick "Branch".');
    $br = $conn->query("SELECT name FROM branches WHERE id = $branch_val")->fetch_assoc();
    if (!$br) jfail('That branch no longer exists.');
    $changes[] = 'branch → ' . $br['name'];
}

if (!empty($_POST['set_expiry'])) {
    $expiry_set = true;
    $mode = (string)($_POST['expiry_mode'] ?? '');

    if ($mode === 'set') {
        $d = (string)($_POST['expiry_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d))
            jfail('Enter a valid expiry date (YYYY-MM-DD).');
        $expiry_sql  = "expiry = '" . $conn->real_escape_string($d) . "'";
        $expiry_desc = 'expiry → ' . $d;

    } elseif ($mode === 'add_days' || $mode === 'today_days' || $mode === 'add_months') {
        $unit = ($mode === 'add_months') ? 'MONTH' : 'DAY';
        $n    = (int)($_POST['expiry_days'] ?? 0);
        if ($n <= 0 || $n > 3650) jfail('Enter a number between 1 and 3650.');

        if ($mode === 'today_days') {
            $expiry_sql  = "expiry = DATE_ADD(CURDATE(), INTERVAL $n $unit)";
            $expiry_desc = "expiry → today + $n " . strtolower($unit) . 's';
        } else {
            /* Extend whatever they have; if expiry is empty, start from today. */
            $expiry_sql  = "expiry = DATE_ADD(COALESCE(expiry, CURDATE()), INTERVAL $n $unit)";
            $expiry_desc = "expiry → current + $n " . strtolower($unit) . 's';
        }
    } else {
        jfail('Choose how the expiry should be changed.');
    }
    $changes[] = $expiry_desc;
}

if (!empty($_POST['set_status'])) {
    $status_set = true;
    $status_val = (string)($_POST['status'] ?? '');
    if (!in_array($status_val, ['active', 'inactive', 'blocked'], true))
        jfail('Choose a valid status.');
    $status_desc = [
        'active'   => 'status → active (service allowed, block cleared)',
        'inactive' => 'status → inactive (service refused)',
        'blocked'  => 'status → blocked (service refused)',
    ][$status_val];
    $changes[] = $status_desc;
}

if (!$changes)
    jfail('Tick at least one field to change.');

/* ── 3. Apply ───────────────────────────────────────────────────────────── */
$conn->begin_transaction();
$updated = 0;

try {
    foreach (array_chunk($targets, 500) as $chunk) {
        $in = sql_in($chunk, $conn);

        /* -- package: customer row + the rate limit RADIUS hands out -- */
        if ($plan) {
            $spd = $conn->real_escape_string($plan['speed']);
            $pid = (int)$plan['id'];
            if (!$conn->query("UPDATE customers SET plan_id = $pid WHERE username IN ($in)"))
                throw new Exception('plan update: ' . $conn->error);

            /* Only replace the rate limit; leave any other reply attribute
               (e.g. a hand-set Framed-Pool) untouched. */
            $conn->query("DELETE FROM radreply
                          WHERE attribute = 'Mikrotik-Rate-Limit' AND username IN ($in)");
            $rows = [];
            foreach ($chunk as $u)
                $rows[] = "('" . $conn->real_escape_string($u) . "','Mikrotik-Rate-Limit',':=','$spd')";
            if ($rows && !$conn->query("INSERT INTO radreply (username, attribute, op, value)
                                        VALUES " . implode(',', $rows)))
                throw new Exception('radreply insert: ' . $conn->error);
        }

        /* -- customer type -- */
        if ($ctype_set) {
            $val = $ctype_val === null ? 'NULL' : (string)(int)$ctype_val;
            if (!$conn->query("UPDATE customers SET customer_type_id = $val WHERE username IN ($in)"))
                throw new Exception('type update: ' . $conn->error);
        }

        /* -- branch -- */
        if ($branch_set) {
            $b = (int)$branch_val;
            if (!$conn->query("UPDATE customers SET branch_id = $b WHERE username IN ($in)"))
                throw new Exception('branch update: ' . $conn->error);
        }

        /* -- expiry: customer row, then keep radcheck Expiration in step -- */
        if ($expiry_set) {
            if (!$conn->query("UPDATE customers SET $expiry_sql WHERE username IN ($in)"))
                throw new Exception('expiry update: ' . $conn->error);

            /* rlm_expiration reads this check-item; if it is stale it will
               hard-reject a customer the page now shows as valid. */
            $conn->query("UPDATE radcheck rc
                          JOIN customers c ON c.username = rc.username
                          SET rc.value = DATE_FORMAT(c.expiry, '%d %b %Y 08:00:00'), rc.op = ':='
                          WHERE rc.attribute = 'Expiration' AND c.username IN ($in)");

            /* ...and create it for anyone who never had one. */
            $need = [];
            $r = $conn->query("SELECT c.username,
                                      DATE_FORMAT(c.expiry, '%d %b %Y 08:00:00') AS v
                               FROM customers c
                               LEFT JOIN radcheck rc
                                      ON rc.username = c.username AND rc.attribute = 'Expiration'
                               WHERE rc.id IS NULL AND c.expiry IS NOT NULL AND c.username IN ($in)");
            if ($r) while ($x = $r->fetch_assoc()) $need[] = $x;
            if ($need) {
                $rows = [];
                foreach ($need as $x)
                    $rows[] = "('" . $conn->real_escape_string($x['username'])
                            . "','Expiration',':=','" . $conn->real_escape_string($x['v']) . "')";
                if (!$conn->query("INSERT INTO radcheck (username, attribute, op, value)
                                   VALUES " . implode(',', $rows)))
                    throw new Exception('radcheck Expiration insert: ' . $conn->error);
            }

            /* ── EXPIRED-pool alignment ───────────────────────────────────
             * Extending expiry is a bulk renewal. The set-based Expiration
             * sync above is necessary but not sufficient; the old code left
             * two things behind that kept an extended customer offline or
             * showing as blocked (see includes/radius_renew.php):
             *   1. a stale Auth-Type := Reject from an earlier inactive /
             *      hold state — FreeRADIUS always honours it;
             *   2. blocked=1 / status='blocked' written by cron_block_expired
             *      when the account lapsed.
             * Held accounts are excluded: their Reject is deliberate and
             * their expiry is intentionally pushed ten years out.
             * This runs BEFORE the status block below, so an explicit
             * status=inactive|blocked in the same request still wins. */
            $has_hold = $conn->query("SHOW COLUMNS FROM customers LIKE 'on_hold'")->num_rows > 0;
            $hold_sql = $has_hold ? " AND COALESCE(on_hold,0) = 0" : '';

            $conn->query("UPDATE customers SET status = 'active', blocked = 0
                          WHERE username IN ($in)$hold_sql
                            AND (COALESCE(status,'') <> 'active' OR COALESCE(blocked,0) <> 0)");

            $conn->query("DELETE rc FROM radcheck rc
                          JOIN customers c ON c.username = rc.username
                          WHERE rc.attribute = 'Auth-Type'
                            AND c.username IN ($in)"
                          . ($has_hold ? " AND COALESCE(c.on_hold,0) = 0" : ''));
        }

        /* -- status: display flag + the row that actually stops RADIUS -- */
        if ($status_set) {
            if ($status_val === 'active') {
                /* allowed again: clear the block and any Reject check-item */
                if (!$conn->query("UPDATE customers SET status = 'active', blocked = 0
                                   WHERE username IN ($in)"))
                    throw new Exception('status update: ' . $conn->error);
                $conn->query("DELETE FROM radcheck
                              WHERE attribute = 'Auth-Type' AND username IN ($in)");
            } else {
                /* refused: blocked=1 also makes cron_block_expired skip them,
                   so the Reject we write here is not removed on its next pass */
                $st = $conn->real_escape_string($status_val);
                if (!$conn->query("UPDATE customers SET status = '$st', blocked = 1
                                   WHERE username IN ($in)"))
                    throw new Exception('status update: ' . $conn->error);

                $conn->query("DELETE FROM radcheck
                              WHERE attribute = 'Auth-Type' AND username IN ($in)");

                $need = [];
                $r = $conn->query("SELECT c.username
                                   FROM customers c
                                   LEFT JOIN radcheck rc
                                          ON rc.username = c.username AND rc.attribute = 'Auth-Type'
                                   WHERE rc.id IS NULL AND c.username IN ($in)");
                if ($r) while ($x = $r->fetch_assoc()) $need[] = $x['username'];
                if ($need) {
                    $rows = [];
                    foreach ($need as $u)
                        $rows[] = "('" . $conn->real_escape_string($u) . "','Auth-Type',':=','Reject')";
                    if (!$conn->query("INSERT INTO radcheck (username, attribute, op, value)
                                       VALUES " . implode(',', $rows)))
                        throw new Exception('radcheck Reject insert: ' . $conn->error);
                }
            }
        }

        $updated += count($chunk);
    }

    $conn->commit();

} catch (\Throwable $e) {
    $conn->rollback();
    jfail('Nothing was changed — ' . $e->getMessage(), 500);
}

/* ── 4. Drop live sessions so the new attributes actually apply ─────────── */
$kick = ['kicked' => 0, 'offline' => 0, 'capped' => false, 'errors' => []];
$should_kick = ($plan !== null) || $expiry_set || $status_set;

if ($should_kick) {
    try {
        require_once __DIR__ . '/includes/session_kick.php';
        $kick = pppoe_kick_batch($conn, $targets, 500);
    } catch (\Throwable $e) {
        $kick['errors'][] = $e->getMessage();
    }
}

/* ── 5. Audit trail (one row per operation, not per customer) ───────────── */
try {
    require_once __DIR__ . '/includes/logger.php';
    Logger::setDB($conn);
    Logger::activity(
        (int)($_SESSION['admin_id'] ?? 0),
        (string)($_SESSION['username'] ?? 'system'),
        'Customer',
        'BULK_UPDATE',
        count($targets) . ' customers',
        'Bulk edit (' . $scope . '): ' . implode('; ', $changes)
            . ' — ' . count($targets) . ' customer(s)'
            . ($kick['kicked'] ? ", {$kick['kicked']} session(s) reset" : '')
    );
} catch (\Throwable $e) {
    /* logging must never fail the operation */
}

jok([
    'updated' => $updated,
    'changes' => $changes,
    'scope'   => $scope,
    'kick'    => $kick,
    'message' => $updated . ' customer' . ($updated === 1 ? '' : 's') . ' updated.'
        . ($kick['kicked'] ? ' ' . $kick['kicked'] . ' live session(s) reset so the new settings apply now.' : '')
        . ($kick['capped'] ? ' Session resets stopped at 500 — the rest will pick up the change on their next reconnect.' : ''),
]);
