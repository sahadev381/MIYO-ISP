<?php
/**
 * includes/payment_verify.php
 * ----------------------------------------------------------------------------
 * Server-side verification of gateway callbacks for BOTH the renewal flow
 * (REN-... orders) and the legacy wallet top-up (WAL-... orders).
 *
 * Nothing in this file trusts the browser. Money is only credited when the
 * gateway itself confirms the exact order reference, the amount, and (where
 * supported) a valid HMAC signature. See includes/payment_renewal.php for the
 * idempotent renewal-completion step.
 *
 * pg_http_post()/pg_http_get() are wrapped in function_exists() so the CLI
 * test harness can install stubs and exercise the decision table without
 * making real network calls.
 * ----------------------------------------------------------------------------
 */

if (!function_exists('pg_http_post')) {
    /**
     * @param string $url
     * @param array  $fields  POST body (form-encoded unless $json is true)
     * @param array  $headers extra HTTP headers
     * @param bool   $json    send application/json instead of a form post
     * @return array {ok:bool, body:string, error:string}
     */
    function pg_http_post(string $url, array $fields, array $headers = [], bool $json = false): array
    {
        if (!function_exists('curl_init')) return ['ok' => false, 'body' => '', 'error' => 'curl extension missing'];
        $ch = curl_init();
        $body = $json ? json_encode($fields) : http_build_query($fields);
        $hdrs = array_merge($json ? ['Content-Type: application/json'] : ['Content-Type: application/x-www-form-urlencoded'], $headers);
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $hdrs,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $resp  = curl_exec($ch);
        $err   = curl_error($ch);
        $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $err !== '') return ['ok' => false, 'body' => '', 'error' => $err ?: 'HTTP ' . $code];
        if ($code < 200 || $code >= 300)   return ['ok' => false, 'body' => (string)$resp, 'error' => 'HTTP ' . $code];
        return ['ok' => true, 'body' => (string)$resp, 'error' => ''];
    }
}

if (!function_exists('pg_http_get')) {
    /** GET helper for status-check endpoints. Stubbable in CLI tests. */
    function pg_http_get(string $url): array
    {
        if (!function_exists('curl_init')) return ['ok' => false, 'body' => '', 'error' => 'curl extension missing'];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $err !== '') return ['ok' => false, 'body' => '', 'error' => $err ?: 'HTTP ' . $code];
        if ($code < 200 || $code >= 300)   return ['ok' => false, 'body' => (string)$resp, 'error' => 'HTTP ' . $code];
        return ['ok' => true, 'body' => (string)$resp, 'error' => ''];
    }
}

if (!function_exists('pg_verify_signature')) {

    /** Verify a signature over the gateway's signed_field_names list. */
    function pg_verify_signature(array $data, string $secret): bool
    {
        $names = trim((string)($data['signed_field_names'] ?? ''));
        $sig   = (string)($data['signature'] ?? '');
        if ($names === '' || $sig === '') return false;
        $parts = [];
        foreach (explode(',', $names) as $name) {
            $name = trim($name);
            if ($name === '' || $name === 'signed_field_names' || $name === 'signature') continue;
            if (!array_key_exists($name, $data)) return false;
            $parts[] = $name . '=' . (string)$data[$name];
        }
        if (!$parts) return false;
        $expected = base64_encode(hash_hmac('sha256', implode(',', $parts), $secret, true));
        return hash_equals($expected, $sig);
    }

    /**
     * Ask the GATEWAY (not the browser) whether $ref was really paid for
     * exactly $amount. Shared by renewal orders and legacy wallet top-ups.
     *
     * @return array {ok:bool, txn:string, error:string}
     */
    function pg_gateway_confirm(string $gateway, string $ref, float $amount, array $cfg, array $req): array
    {
        $bad = static fn(string $m): array => ['ok' => false, 'txn' => '', 'error' => $m];
        $ok  = static fn(string $t): array => ['ok' => true, 'txn' => $t, 'error' => ''];

        /* ── eSewa ───────────────────────────────────────────────────────── */
        if ($gateway === 'esewa') {
            $version = ($cfg['values']['api_version'] ?? 'v2') === 'v1' ? 'v1' : 'v2';
            $code    = (string)($cfg['values']['merchant_code'] ?? '');
            $secret  = (string)($cfg['values']['secret_key'] ?? '');

            if ($version === 'v2') {
                $raw = (string)($req['data'] ?? '');
                $dec = json_decode((string)base64_decode($raw, true), true);
                if (!is_array($dec)) return $bad('eSewa response could not be decoded.');
                if (($dec['transaction_uuid'] ?? '') !== $ref) return $bad('eSewa transaction does not match this payment.');
                if (strtoupper((string)($dec['status'] ?? '')) !== 'COMPLETE') return $bad('eSewa did not report a completed payment.');
                if (abs((float)($dec['total_amount'] ?? 0) - $amount) > 0.01) return $bad('eSewa amount does not match this payment.');
                if (($dec['product_code'] ?? '') !== $code) return $bad('eSewa merchant code mismatch.');
                if (!pg_verify_signature($dec, $secret)) return $bad('eSewa signature verification failed.');

                /* Double-check with eSewa's server — never rely only on the
                   browser payload when crediting money or a subscription. */
                $status = pg_http_get(
                    rtrim((string)$cfg['status'], '/') . '?' . http_build_query([
                        'product_code'     => $code,
                        'total_amount'     => number_format($amount, 2, '.', ''),
                        'transaction_uuid' => $ref,
                    ])
                );
                if (!$status['ok']) return $bad('Could not confirm the payment with eSewa. Please contact support with reference ' . $ref . '.');
                $check = json_decode($status['body'], true);
                if (!is_array($check) || strtoupper((string)($check['status'] ?? '')) !== 'COMPLETE') {
                    return $bad('eSewa did not confirm this transaction.');
                }
                return $ok((string)($dec['transaction_code'] ?? $check['transaction_code'] ?? ''));
            }

            /* ePay v1: transrec server-to-server check. */
            $pid = (string)($req['pid'] ?? '');
            $rid = (string)($req['oid'] ?? $req['rid'] ?? '');
            $amt = (string)($req['amt'] ?? $req['amount'] ?? '');
            if ($pid !== $ref) return $bad('eSewa transaction does not match this payment.');
            if (abs((float)$amt - $amount) > 0.01) return $bad('eSewa amount does not match this payment.');
            $verifyUrl = ($cfg['environment'] === 'live')
                ? 'https://esewa.com.np/epay/transrec'
                : 'https://rc.esewa.com.np/epay/transrec';
            $res = pg_http_post($verifyUrl, ['amt' => $amt, 'pid' => $pid, 'scd' => $code, 'rid' => $rid]);
            if (!$res['ok']) return $bad('Could not confirm the payment with eSewa. Please contact support with reference ' . $ref . '.');
            if (!preg_match('/Success/i', $res['body'])) return $bad('eSewa did not confirm this transaction.');
            return $ok($rid);
        }

        /* ── Khalti ──────────────────────────────────────────────────────── */
        if ($gateway === 'khalti') {
            $token = (string)($req['token'] ?? '');
            $paisa = (int)($req['amount'] ?? 0);
            $ref2  = (string)($req['ref'] ?? '');
            if ($token === '' || $paisa <= 0) return $bad('Khalti response is incomplete.');
            if ($ref2 !== '' && $ref2 !== $ref) return $bad('Khalti response does not match this payment.');
            if (abs(($paisa / 100) - $amount) > 0.01) return $bad('Khalti amount does not match this payment.');

            $res = pg_http_post(
                (string)$cfg['status'],
                ['token' => $token, 'amount' => $paisa],
                ['Authorization: Key ' . $cfg['values']['secret_key']],
                true
            );
            if (!$res['ok']) return $bad('Could not confirm the payment with Khalti. Please contact support with reference ' . $ref . '.');
            $check = json_decode($res['body'], true);
            if (!is_array($check) || empty($check['idx'])) return $bad('Khalti did not confirm this transaction.');
            if (isset($check['amount']) && (int)$check['amount'] !== $paisa) return $bad('Khalti amount mismatch.');
            return $ok((string)$check['idx']);
        }

        return $bad('No verification adapter is installed for this gateway.');
    }

    /**
     * Verify a callback and complete a RENEWAL order.
     *
     * @param array $req request data (GET+POST merged), already decoded
     * @return array {ok:bool, message:string, order?:array, duplicate?:bool}
     */
    function pg_verify_callback($conn, string $gateway, string $ref, array $req): array
    {
        require_once __DIR__ . '/payment_gateways.php';
        require_once __DIR__ . '/payment_renewal.php';

        $bad = static fn(string $m): array => ['ok' => false, 'message' => $m];
        $ref = trim($ref);
        if ($ref === '' || !preg_match('/^REN-\d{8}-[A-F0-9]{12}$/', $ref)) return $bad('Invalid payment reference.');

        $order = pg_order_get($conn, $ref);
        if (!$order) return $bad('Payment reference not found.');
        if ($gateway === '' || $gateway !== $order['gateway']) {
            $gateway = (string)$order['gateway'];
        }
        if ($order['status'] === 'paid') {
            return ['ok' => true, 'message' => 'This payment was already applied.', 'duplicate' => true, 'order' => $order];
        }
        if ($order['status'] !== 'pending') return $bad('This payment was cancelled or failed.');
        if (!pg_ready($conn, $gateway))     return $bad('This payment gateway is not enabled.');

        $cfg    = pg_credentials($conn, $gateway);
        $amount = (float)$order['amount'];

        $confirmed = pg_gateway_confirm($gateway, $ref, $amount, $cfg, $req);
        if (!$confirmed['ok']) return $bad($confirmed['error']);

        $done = pg_order_complete($conn, $ref, $gateway, $confirmed['txn']);
        if (!$done['ok']) return $bad($done['message']);
        $done['order'] = $order;
        return $done;
    }
}
