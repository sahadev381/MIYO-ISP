<?php
/**
 * includes/integration_keys.php
 * ---------------------------------------------------------------------------
 * Generic API-key vault for mobile-app / partner integrations.
 *
 * Model (mirrors how Payment API Keys are handled — secrets are never stored
 * in plaintext):
 *   - A key is a random URL-safe string (see ik_generate_key).
 *   - Only a SHA-256 hash is persisted (column `key_hash`).
 *   - The plaintext key is returned ONCE at creation / rotation and is never
 *     written to disk or the database.
 *   - Verification enforces an optional IP allowlist (`*` = any) and increments
 *     a usage counter so the "Hits" column in the admin table is meaningful.
 *
 * This module is intentionally gateway-agnostic: a key can be named
 * "Customer App", "KHALTI-API", "Esewa In-App Payment", "Prabhu Pay", etc. —
 * the key itself carries no gateway semantics; your integration code decides
 * what a valid key is allowed to do.
 */

if (!defined('IK_READY')) {
    define('IK_READY', true);
    define('IK_KEY_BYTES', 30);     // ~40 chars after base64url encode
    define('IK_MAX_FAIL', 25);      // throttle: max failed verifies per window
    define('IK_FAIL_WINDOW', 60);   // seconds

    /** Generate a random, URL-safe API key. */
    function ik_generate_key(): string
    {
        return strtr(rtrim(base64_encode(random_bytes(IK_KEY_BYTES)), '='), '+/', '-_');
    }

    /** Hash a key for storage / lookup (irreversible). */
    function ik_hash_key(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Stable, non-reversible display mask derived from the stored hash. */
    function ik_mask(string $hash): string
    {
        return substr($hash, 0, 6) . '…' . substr($hash, -4);
    }

    /** True if $ip falls inside CIDR $cidr (IPv4 or IPv6). */
    function ik_ip_in_cidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        $net   = inet_pton(trim($parts[0]));
        if ($net === false) return false;
        $bits  = isset($parts[1]) ? (int)$parts[1] : (strlen($net) === 16 ? 128 : 32);
        $ipb   = inet_pton($ip);
        if ($ipb === false || strlen($ipb) !== strlen($net)) return false;
        $bytes = intdiv($bits, 8);
        $rem   = $bits % 8;
        if ($bytes && substr_compare($net, $ipb, 0, $bytes) !== 0) return false;
        if ($rem === 0) return true;
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($net[$bytes]) & $mask) === (ord($ipb[$bytes]) & $mask);
    }

    /** Allowed-IPs rule: "*" or empty = any; supports exact IPs and CIDRs. */
    function ik_ip_allowed(string $allowed_ips, string $ip): bool
    {
        $allowed_ips = trim($allowed_ips);
        if ($allowed_ips === '' || $allowed_ips === '*') return true;
        $ip = trim($ip);
        if ($ip === '') return false;
        foreach (preg_split('/[\s,;]+/', $allowed_ips) as $rule) {
            $rule = trim($rule);
            if ($rule === '' || $rule === '*') return true;
            if (strpos($rule, '/') !== false) {
                if (ik_ip_in_cidr($ip, $rule)) return true;
            } elseif ($rule === $ip) {
                return true;
            }
        }
        return false;
    }

    /** List every key (newest first); each row carries a `masked` value. */
    function ik_list_all($conn): array
    {
        $rows = [];
        $r = $conn->query(
            "SELECT id, title, key_hash, allowed_ips, hits, remarks, status, "
          . "created_at, updated_at, created_by FROM api_keys ORDER BY id DESC"
        );
        while ($x = $r->fetch_assoc()) {
            $x['masked'] = ik_mask($x['key_hash']);
            $rows[] = $x;
        }
        return $rows;
    }

    /** Create a key; returns the plaintext key exactly once. */
    function ik_create($conn, string $title, string $allowed_ips, string $remarks, string $actor): array
    {
        $title = trim($title);
        if ($title === '') return ['ok' => false, 'msg' => 'Title is required.'];
        $key  = ik_generate_key();
        $kh   = ik_hash_key($key);
        $stmt = $conn->prepare(
            "INSERT INTO api_keys (title, key_hash, allowed_ips, remarks, status, created_by, created_at, updated_at) "
          . "VALUES (?, ?, ?, ?, 1, ?, NOW(), NOW())"
        );
        $stmt->bind_param('sssss', $title, $kh, $allowed_ips, $remarks, $actor);
        if (!$stmt->execute()) return ['ok' => false, 'msg' => 'Insert failed: ' . $conn->error];
        return ['ok' => true, 'msg' => 'Key created.', 'key' => $key, 'id' => $conn->insert_id];
    }

    /** Update metadata (never the key itself). */
    function ik_update($conn, int $id, string $title, string $allowed_ips, string $remarks, int $status): array
    {
        $title = trim($title);
        if ($title === '') return ['ok' => false, 'msg' => 'Title is required.'];
        $stmt = $conn->prepare(
            "UPDATE api_keys SET title=?, allowed_ips=?, remarks=?, status=?, updated_at=NOW() WHERE id=?"
        );
        $stmt->bind_param('sssii', $title, $allowed_ips, $remarks, $status, $id);
        if (!$stmt->execute()) return ['ok' => false, 'msg' => 'Update failed: ' . $conn->error];
        return ['ok' => true, 'msg' => 'Key updated.'];
    }

    /** Rotate: invalidate the old key, issue a new one (returned once). */
    function ik_rotate($conn, int $id, string $actor): array
    {
        $key  = ik_generate_key();
        $kh   = ik_hash_key($key);
        $stmt = $conn->prepare("UPDATE api_keys SET key_hash=?, updated_at=NOW() WHERE id=?");
        $stmt->bind_param('si', $kh, $id);
        if (!$stmt->execute() || $stmt->affected_rows === 0) {
            return ['ok' => false, 'msg' => 'Rotation failed (key not found).'];
        }
        return ['ok' => true, 'msg' => 'Key rotated — the previous key no longer works.', 'key' => $key];
    }

    function ik_delete($conn, int $id): array
    {
        $stmt = $conn->prepare("DELETE FROM api_keys WHERE id=?");
        $stmt->bind_param('i', $id);
        if (!$stmt->execute()) return ['ok' => false, 'msg' => 'Delete failed.'];
        return ['ok' => true, 'msg' => 'Key deleted.'];
    }

    /** Fetch an active key row by its plaintext value (hashed lookup). */
    function ik_find($conn, string $key): ?array
    {
        $stmt = $conn->prepare(
            "SELECT id, title, allowed_ips, hits, status FROM api_keys WHERE key_hash = ? AND status = 1 LIMIT 1"
        );
        $kh = ik_hash_key($key);
        $stmt->bind_param('s', $kh);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row ?: null;
    }

    function ik_throttle_file(): string
    {
        return __DIR__ . '/../logs/ik_throttle.json';
    }

    /** Light per-IP brute-force throttle on FAILED verifies only. */
    function ik_throttle_check(string $ip): bool
    {
        $f   = ik_throttle_file();
        $now = time();
        $data = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
        if (!is_array($data)) $data = [];
        $data = array_filter($data, fn($e) => ($e['t'] ?? 0) > $now - IK_FAIL_WINDOW);
        $hits = count($data[$ip] ?? []);
        if ($hits >= IK_MAX_FAIL) {
            @file_put_contents($f, json_encode($data));
            return false;
        }
        return true;
    }

    function ik_throttle_record(string $ip): void
    {
        $f   = ik_throttle_file();
        $now = time();
        $data = is_file($f) ? json_decode((string)@file_get_contents($f), true) : [];
        if (!is_array($data)) $data = [];
        $data[$ip][] = ['t' => $now];
        $data[$ip] = array_values(array_filter($data[$ip], fn($e) => ($e['t'] ?? 0) > $now - IK_FAIL_WINDOW));
        @file_put_contents($f, json_encode($data));
    }

    /**
     * Verify a presented key for a client IP.
     * Returns ['ok'=>true, id, title, hits] or ['ok'=>false, reason, msg].
     */
    function ik_verify($conn, string $key, string $ip): array
    {
        if (!ik_throttle_check($ip)) {
            return ['ok' => false, 'reason' => 'too_many_attempts', 'msg' => 'Too many failed attempts. Try again later.'];
        }
        $row = ik_find($conn, $key);
        if (!$row) {
            ik_throttle_record($ip);
            return ['ok' => false, 'reason' => 'invalid_key', 'msg' => 'Invalid or inactive key.'];
        }
        if (!ik_ip_allowed($row['allowed_ips'], $ip)) {
            ik_throttle_record($ip);
            return ['ok' => false, 'reason' => 'ip_not_allowed', 'msg' => 'Client IP is not in the allowed list.'];
        }
        $stmt = $conn->prepare("UPDATE api_keys SET hits = hits + 1, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param('i', $row['id']);
        $stmt->execute();
        return ['ok' => true, 'id' => $row['id'], 'title' => $row['title'], 'hits' => $row['hits'] + 1];
    }

    /**
     * Extract the presented API key from the request.
     *
     * Accepts, in priority order:
     *   - Authorization: Bearer KEY
     *   - Authorization: Basic base64(":KEY")   (empty username)
     *   - ?api_key=KEY  /  POST api_key=KEY
     *
     * IMPORTANT: under Apache mod_php the Authorization header is NOT exposed in
     * $_SERVER['HTTP_AUTHORIZATION'] — it is only available through
     * getallheaders(). We read that first, then fall back to the two $_SERVER
     * keys (the latter is populated when an .htaccess rewrite rule preserves
     * the header). This is the single source of truth for both API endpoints.
     */
    function ik_extract_key(): string
    {
        $h = '';
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                if (strcasecmp($k, 'Authorization') === 0) { $h = (string)$v; break; }
            }
        }
        if ($h === '' && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $h = (string)$_SERVER['HTTP_AUTHORIZATION'];
        }
        if ($h === '' && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $h = (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        $h = trim($h);
        if ($h !== '') {
            if (stripos($h, 'Bearer ') === 0) {
                return trim(substr($h, 7));
            }
            if (stripos($h, 'Basic ') === 0) {
                $dec = @base64_decode(substr($h, 6), true);
                if ($dec !== false && ($p = strpos($dec, ':')) !== false) {
                    return substr($dec, $p + 1);
                }
            }
            return $h;
        }
        return trim((string)($_REQUEST['api_key'] ?? ''));
    }
}
