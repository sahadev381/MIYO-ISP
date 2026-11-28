<?php
/**
 * api/customer_lookup.php — read-only customer data API for partner apps
 * (e.g. an eSewa / Khalti "internet section" widget).
 *
 * It intentionally does NOT load the app bootstrap (no session, cookie, theme
 * or license gate side effects). It:
 *   1. Authenticates via an Integration Key (from the api_keys vault),
 *   2. Enforces the key's IP allowlist + per-IP brute-force throttle,
 *   3. Lets the caller look up a customer by username OR user_code,
 *   4. On a match returns full name, mobile, current plan, expiry + remaining days,
 *   5. Returns ONLY the customer's ASSIGNED plan as the renew option (no catalogue).
 *
 * Read-only: it never writes, updates, or renews anything.
 *
 * Calling conventions (any of these to supply the key):
 *   GET  /isp-system/api/customer_lookup.php?api_key=KEY&q=USERNAME
 *   POST /isp-system/api/customer_lookup.php  (body: api_key=KEY&q=...)
 *   Any method with header:  Authorization: Bearer KEY
 *
 * Lookup parameters (first match wins):
 *   q         — search username OR user_code (recommended single field)
 *   username  — exact username
 *   user_code — exact numeric customer code
 *
 * Responses (application/json) — details only, no company name anywhere:
 *   No query:  200 {"found":false,"customer":null,"plans":[]}
 *   Match:     200 {"found":true,"customer":{username,user_code,full_name,mobile,
 *                 plan:{id,name,validity},expiry,remaining_days,expired,status,blocked},
 *                 plans:[{id,name,validity,price_1m,price_3m,price_6m,price_12m}]}
 *   No match:  200 {"found":false,"customer":null,"plans":[]}
 *   400 {"error":"missing_key","message":"..."}
 *   401 {"error":"invalid_key"|"ip_not_allowed","message":"..."}
 *   429 {"error":"too_many_attempts","message":"..."}
 *
 * Note: `plans` holds ONLY the customer's ASSIGNED plan (its duration prices are
 * the renew choices). `speed` is omitted and the customer's `mobile` is included.
 */

require_once '/var/www/db_credentials.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function ik_send(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    ik_send(500, ['error' => 'db_error', 'message' => 'Service unavailable.']);
}

require_once __DIR__ . '/../includes/integration_keys.php';

/* ── Extract the presented key (Bearer / Basic / ?api_key) ── */
$key = ik_extract_key();
if ($key === '') {
    ik_send(400, ['error' => 'missing_key', 'message' => 'No API key supplied.']);
}

/* ── Client IP (trust the rightmost X-Forwarded-For hop behind a proxy) ── */
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (($fwd = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '') {
    $parts = explode(',', $fwd);
    $ip = trim(end($parts));
}

/* ── Authenticate ── */
$res = ik_verify($conn, $key, $ip);
if (!$res['ok']) {
    $code = $res['reason'] === 'too_many_attempts' ? 429 : 401;
    ik_send($code, ['error' => $res['reason'], 'message' => $res['msg']]);
}

/* ── The renew options are the matched customer's ASSIGNED plan only (not the
   whole catalogue). Its duration prices come from the customer→plan JOIN below. ── */

/* ── Resolve the lookup term ── */
$q         = trim((string)($_REQUEST['q'] ?? ''));
$username  = trim((string)($_REQUEST['username'] ?? ''));
$user_code = trim((string)($_REQUEST['user_code'] ?? ''));

$by_user  = $username !== '' ? $username : null;
$by_code  = $user_code !== '' ? $user_code : null;
if ($by_user === null && $by_code === null && $q !== '') {
    if (ctype_digit($q)) {
        // Numeric term — could be a code; also try username (codes are unique).
        $by_code = $q;
        $by_user = $q;
    } else {
        $by_user = $q;
    }
}

if ($by_user === null && $by_code === null) {
    // No lookup term: return an empty shell (details only — the integration
    // supplies its own branding). No plan catalogue or customer data is sent
    // until a lookup is performed.
    ik_send(200, [
        'found'    => false,
        'customer' => null,
        'plans'    => [],
    ]);
}

/* Search response: the company name is omitted (it is already shown when the
   app opens) and the plan catalogue is attached ONLY when a customer matches,
   so it can be presented as the "renew package" choices. */
$out = [
    'found'    => false,
    'customer' => null,
    'plans'    => [],
];

/* ── Look up the customer (LEFT JOIN the assigned plan's prices) ── */
$sql = "SELECT c.username, c.user_code, c.full_name, c.phone, c.expiry, c.status, c.blocked, "
     . "p.id AS plan_id, p.name AS plan_name, p.validity AS plan_validity, "
     . "p.price_1m AS plan_price_1m, p.price_3m AS plan_price_3m, "
     . "p.price_6m AS plan_price_6m, p.price_12m AS plan_price_12m "
     . "FROM customers c LEFT JOIN plans p ON c.plan_id = p.id WHERE ";

if ($by_code !== null && $by_user !== null) {
    $sql .= "c.user_code = ? OR c.username = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ss', $by_code, $by_user);
} elseif ($by_code !== null) {
    $sql .= "c.user_code = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $by_code);
} else {
    $sql .= "c.username = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $by_user);
}

$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();

if ($row) {
    $expiry    = $row['expiry'] ?? '';
    $today     = date('Y-m-d');
    $remaining = 0;
    $expired   = false;
    if ($expiry !== '') {
        $remaining = (int)round((strtotime($expiry) - strtotime($today)) / 86400);
        $expired   = strtotime($expiry) < strtotime($today);
    }
    $out['found']    = true;
    $out['customer'] = [
        'username'      => $row['username'],
        'user_code'     => (int)$row['user_code'],
        'full_name'     => $row['full_name'],
        'mobile'        => $row['phone'],
        'plan'          => [
            'id'       => $row['plan_id'] !== null ? (int)$row['plan_id'] : null,
            'name'     => $row['plan_name'],
            'validity' => $row['plan_validity'] !== null ? (int)$row['plan_validity'] : null,
        ],
        'expiry'        => $expiry,
        'remaining_days'=> $remaining,
        'expired'       => $expired,
        'status'        => $row['status'],
        'blocked'       => (int)$row['blocked'],
    ];
    // Renew options = the user's ASSIGNED plan only, with its duration prices
    // (speed removed). The app presents these as the "renew package" choices.
    $out['plans'] = [
        [
            'id'        => $row['plan_id'] !== null ? (int)$row['plan_id'] : null,
            'name'      => $row['plan_name'],
            'validity'  => $row['plan_validity'] !== null ? (int)$row['plan_validity'] : null,
            'price_1m'  => $row['plan_price_1m'] !== null ? (float)$row['plan_price_1m'] : null,
            'price_3m'  => $row['plan_price_3m'] !== null ? (float)$row['plan_price_3m'] : null,
            'price_6m'  => $row['plan_price_6m'] !== null ? (float)$row['plan_price_6m'] : null,
            'price_12m' => $row['plan_price_12m'] !== null ? (float)$row['plan_price_12m'] : null,
        ],
    ];
}

ik_send(200, $out);
