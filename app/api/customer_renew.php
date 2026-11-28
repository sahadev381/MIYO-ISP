<?php
/**
 * api/customer_renew.php — two-step ONLINE RENEWAL for partner apps
 * (e.g. an eSewa / Khalti "internet section" widget).
 *
 * This is the WRITE counterpart to api/customer_lookup.php. It deliberately
 * does NOT load the app bootstrap (no session, cookie, theme or license gate).
 *
 * It reuses the EXACT renewal engine used by the in-app checkout:
 *   pg_order_create()     — creates a pending order, server-recomputes the
 *                           amount from the customer's plan (the caller can
 *                           never change what is charged or for how long).
 *   pg_verify_callback()  — SERVER-TO-SERVER confirms the payment with the
 *                           gateway (eSewa/Khalti amount + signature), then
 *   pg_order_complete()   — idempotently extends the subscription (expiry,
 *                           RADIUS, wallet/ledger rows).
 * Because the gateway itself confirms the charge, a leaked Integration Key
 * cannot grant free renewals.
 *
 * ── Flow (the gateway needs a reference BEFORE the charge) ──
 *   1. QUOTE:  POST {action:"quote", username|user_code, months, gateway}
 *              → 200 {ok, ref, username, months, gateway, amount, new_expiry}
 *              The partner charges the wallet for `amount`, using `ref` as the
 *              transaction / product identity.
 *   2. COMPLETE: POST {action:"complete", ref, gateway?, <gateway callback>}
 *              → 200 {ok, message, ref, new_expiry, amount, duplicate}
 *              The partner forwards the gateway's post-payment callback fields
 *              (eSewa: `data` base64; eSewa ePay v1: `pid`/`rid`/`amt`; Khalti:
 *              `token` + `amount` in paisa). We re-verify them server-side.
 *
 * Auth: Integration Key (api_keys vault) + IP allowlist + per-IP throttle.
 *
 * Lookup: username OR user_code (single `q` is also accepted on QUOTE).
 * Months: 1–36 (the priced durations are 1/3/6/12).
 *
 * Responses:
 *   200 {ok:true, ref, amount, new_expiry, ...}        (quote / complete)
 *   400 {ok:false, error:"missing_key"|"missing_user"|"bad_months"|...}
 *   401 {ok:false, error:"invalid_key"|"ip_not_allowed"}
 *   402 {ok:false, error:"payment_not_verified", message}
 *   404 {ok:false, error:"not_found"}                  (customer missing)
 *   422 {ok:false, error:"order_failed"}               (plan has no price)
 *   429 {ok:false, error:"too_many_attempts"}
 */

require_once '/var/www/db_credentials.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function cr_send(int $code, array $payload): void
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

/* Merge a JSON request body over $_REQUEST so the partner can POST either
   form fields or a JSON document. */
$raw  = (string)file_get_contents('php://input');
$json = $raw !== '' ? json_decode($raw, true) : null;
$input = is_array($json) ? array_merge($_REQUEST, $json) : $_REQUEST;

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
if ($conn->connect_error) {
    cr_send(500, ['ok' => false, 'error' => 'db_error', 'message' => 'Service unavailable.']);
}

require_once __DIR__ . '/../includes/integration_keys.php';

/* ── Authenticate (Bearer / Basic / ?api_key) + IP allowlist + throttle ── */
$key = ik_extract_key();
if ($key === '') {
    cr_send(400, ['ok' => false, 'error' => 'missing_key', 'message' => 'No API key supplied.']);
}

$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (($fwd = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '') {
    $parts = explode(',', $fwd);
    $ip = trim(end($parts));
}

$res = ik_verify($conn, $key, $ip);
if (!$res['ok']) {
    $code = $res['reason'] === 'too_many_attempts' ? 429 : 401;
    cr_send($code, ['ok' => false, 'error' => $res['reason'], 'message' => $res['msg']]);
}

/* The renewal engine (function-only includes; no app bootstrap needed). */
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_renewal.php';
require_once __DIR__ . '/../includes/payment_verify.php';

$action = strtolower(trim((string)($input['action'] ?? '')));

/* ── STEP 1 — QUOTE: create a pending order, return ref + amount ── */
if ($action === 'quote') {
    $username  = trim((string)($input['username'] ?? ''));
    $user_code = trim((string)($input['user_code'] ?? ''));
    $q         = trim((string)($input['q'] ?? ''));
    $months    = (int)($input['months'] ?? 0);
    $gateway   = trim((string)($input['gateway'] ?? ''));

    if ($username === '' && $user_code === '' && $q !== '') {
        // Treat a numeric q as a code; otherwise as a username.
        if (ctype_digit($q)) { $user_code = $q; } else { $username = $q; }
    }
    if ($username === '' && $user_code === '') {
        cr_send(400, ['ok' => false, 'error' => 'missing_user', 'message' => 'username or user_code is required.']);
    }
    if ($months < 1 || $months > 36) {
        cr_send(400, ['ok' => false, 'error' => 'bad_months', 'message' => 'months must be between 1 and 36.']);
    }
    if ($gateway === '') {
        cr_send(400, ['ok' => false, 'error' => 'missing_gateway', 'message' => 'gateway is required.']);
    }
    if (!isset(pg_active($conn)[$gateway])) {
        cr_send(400, ['ok' => false, 'error' => 'bad_gateway', 'message' => 'That payment gateway is not available.']);
    }

    $resolved = null;
    if ($username !== '') {
        $s = $conn->prepare("SELECT username FROM customers WHERE username = ? LIMIT 1");
        $s->bind_param('s', $username);
    } else {
        $s = $conn->prepare("SELECT username FROM customers WHERE user_code = ? LIMIT 1");
        $s->bind_param('s', $user_code);
    }
    if ($s->execute()) {
        $row = $s->get_result()->fetch_assoc();
        $resolved = $row ? (string)$row['username'] : null;
    }
    $s->close();
    if ($resolved === null) {
        cr_send(404, ['ok' => false, 'error' => 'not_found', 'message' => 'Customer not found.']);
    }

    $order = pg_order_create($conn, $resolved, $months, $gateway);
    if (!$order['ok']) {
        cr_send(422, ['ok' => false, 'error' => 'order_failed', 'message' => $order['error']]);
    }

    cr_send(200, [
        'ok'         => true,
        'ref'        => $order['ref'],
        'username'   => $resolved,
        'months'     => $months,
        'gateway'    => $gateway,
        'amount'     => $order['amount'],
        'new_expiry' => $order['new_expiry'],
        'plan_name'  => $order['plan_name'],
    ]);
}

/* ── STEP 2 — COMPLETE: verify the gateway payment and extend the subscription ── */
if ($action === 'complete') {
    $ref = trim((string)($input['ref'] ?? ''));
    if ($ref === '') {
        cr_send(400, ['ok' => false, 'error' => 'missing_ref', 'message' => 'ref is required.']);
    }
    $gateway = trim((string)($input['gateway'] ?? ''));

    /* Hand the caller's fields straight to the gateway verifier (it reads
       `data` for eSewa v2, `pid`/`rid`/`amt` for eSewa ePay v1, `token` +
       `amount` for Khalti). */
    $result = pg_verify_callback($conn, $gateway, $ref, $input);
    if (!$result['ok']) {
        /* Leave the order pending so a retry after a transient gateway blip is
           safe (matches the in-app callback behaviour). */
        cr_send(402, ['ok' => false, 'error' => 'payment_not_verified', 'message' => $result['message']]);
    }

    cr_send(200, [
        'ok'         => true,
        'message'    => $result['message'],
        'ref'        => $ref,
        'new_expiry' => $result['new_expiry'] ?? null,
        'amount'     => $result['amount'] ?? null,
        'duplicate'  => !empty($result['duplicate']),
    ]);
}

cr_send(400, ['ok' => false, 'error' => 'bad_action', 'message' => 'action must be "quote" or "complete".']);
