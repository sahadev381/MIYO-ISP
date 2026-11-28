<?php
/**
 * api/verify_key.php — machine-to-machine Integration Key verification.
 *
 * This is the endpoint your integrations call to authenticate. It intentionally
 * does NOT load the app bootstrap (no session, cookie, theme or license side
 * effects) — it just connects to the database, checks the presented key against
 * the api_keys vault, enforces the IP allowlist and increments the Hits counter.
 *
 * Calling conventions (any of these):
 *   GET  /isp-system/api/verify_key.php?api_key=KEY
 *   POST /isp-system/api/verify_key.php  (body: api_key=KEY)
 *   Any method with header:  Authorization: Bearer KEY
 *
 * Responses (application/json):
 *   200 {"valid":true,"title":"Customer App","hits":42}
 *   400 {"valid":false,"error":"missing_key","message":"..."}
 *   401 {"valid":false,"error":"invalid_key"|"ip_not_allowed","message":"..."}
 *   429 {"valid":false,"error":"too_many_attempts","message":"..."}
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
    ik_send(500, ['valid' => false, 'error' => 'db_error', 'message' => 'Service unavailable.']);
}

require_once __DIR__ . '/../includes/integration_keys.php';

/* ── Extract the presented key (Bearer / Basic / ?api_key) ── */
$key = ik_extract_key();
if ($key === '') {
    ik_send(400, ['valid' => false, 'error' => 'missing_key', 'message' => 'No API key supplied.']);
}

/* ── Client IP (adjust if you sit behind a trusted proxy / load balancer) ── */
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (($fwd = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') !== '') {
    // Only trust the rightmost (client) address when a proxy is configured.
    $parts = explode(',', $fwd);
    $ip = trim(end($parts));
}

$res = ik_verify($conn, $key, $ip);

if (!$res['ok']) {
    $code = $res['reason'] === 'too_many_attempts' ? 429 : 401;
    ik_send($code, ['valid' => false, 'error' => $res['reason'], 'message' => $res['msg']]);
}

ik_send(200, [
    'valid'  => true,
    'title'  => $res['title'],
    'hits'   => $res['hits'],
]);
