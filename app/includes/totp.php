<?php
/* includes/totp.php — RFC 6238 TOTP (no external dependency).
   Used by the admin 2FA flow (admin_2fa_setup.php / admin_2fa_verify.php
   and the login gate in index.php). */
if (!function_exists('totp_base32_encode')) {
    function totp_base32_encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        foreach (str_split($data) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        for ($i = 0; $i < strlen($bits); $i += 5) {
            $chunk = substr($bits, $i, 5);
            if (strlen($chunk) < 5) $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= $alphabet[bindec($chunk)];
        }
        return $out;
    }

    function totp_base32_decode(string $b32): string
    {
        $b32 = strtoupper(str_replace([' ', '-'], '', $b32));
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        for ($i = 0; $i < strlen($b32); $i++) {
            $pos = strpos($alphabet, $b32[$i]);
            if ($pos === false) continue;
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $out .= chr(bindec(substr($bits, $i, 8)));
        }
        return $out;
    }

    function totp_generate_secret(int $bytes = 20): string
    {
        return totp_base32_encode(random_bytes($bytes));
    }

    function totp_code(string $secret, ?int $time = null): string
    {
        $time = $time ?? time();
        $counter = (int)floor($time / 30);
        $key = totp_base32_decode($secret);
        $msg = pack('N*', 0) . pack('N*', $counter);
        // 8-byte big-endian counter
        $msg = str_pad(pack('J', $counter), 8, "\0", STR_PAD_LEFT);
        $hmac = hash_hmac('sha1', $msg, $key, true);
        $offset = ord($hmac[19]) & 0x0f;
        $code = (
            ((ord($hmac[$offset])   & 0x7f) << 24) |
            ((ord($hmac[$offset+1]) & 0xff) << 16) |
            ((ord($hmac[$offset+2]) & 0xff) << 8)  |
            (ord($hmac[$offset+3]) & 0xff)
        ) % 1000000;
        return str_pad((string)$code, 6, '0', STR_PAD_LEFT);
    }

    function totp_verify(string $secret, string $code, int $window = 1): bool
    {
        $code = trim($code);
        if (!preg_match('/^\d{6}$/', $code)) return false;
        $now = time();
        for ($i = -$window; $i <= $window; $i++) {
            if (hash_equals(totp_code($secret, $now + ($i * 30)), $code)) return true;
        }
        return false;
    }

    function totp_otpauth_uri(string $secret, string $account, string $issuer = 'ISP System'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
             . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30';
    }
}