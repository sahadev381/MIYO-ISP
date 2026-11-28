<?php
/**
 * includes/payment_gateways.php
 * ----------------------------------------------------------------------------
 * Payment gateway credentials for the CUSTOMER RENEWAL online-payment flow.
 *
 * Purpose
 * -------
 * Settings -> Payment API Keys stores the merchant / API keys for Nepali
 * wallets (eSewa, Khalti, Fonepay, IME Pay, connectIPS) and one custom
 * gateway. The renewal form (renew.php / cashdesk) reads them through
 * pg_active() + pg_credentials() to render the "Pay online" options, and
 * payment/renew_pay.php + payment/renew_verify.php use them to start and
 * verify a real charge. Nothing is hardcoded in the checkout scripts.
 *
 * Persistence
 * -----------
 * One JSON blob in the existing `system_config` table, under
 * config_key = 'payment_api_keys'. No schema migration is needed. The blob is
 * encrypted (AES-256-CBC, random IV, encrypt-then-MAC with HMAC-SHA256) using
 * a key derived from LICENSE_SECRET_KEY, which already lives outside the web
 * root in /var/www/db_credentials.php. Secrets are therefore never stored in
 * clear text, and a tampered blob is rejected rather than partially decoded.
 *
 * Backward compatibility
 * ----------------------
 * Each field falls back to its old environment variable (ESEWA_MERCHANT_CODE,
 * KHALTI_SECRET_KEY, ...) when the stored value is blank. A gateway is only
 * offered at checkout when it is explicitly enabled AND every required field
 * resolves, so saving no configuration can never accidentally expose a
 * half-configured payment button.
 * ----------------------------------------------------------------------------
 */

if (!function_exists('pg_registry')) {

    /** Gateway catalogue. Order here is the order used in the UI + checkout. */
    function pg_registry(): array
    {
        return [
            'esewa' => [
                'label'   => 'eSewa',
                'icon'    => 'fa-wallet',
                'color'   => '#16a34a',
                'tagline' => 'eSewa wallet / ePay — Nepal',
                'docs'    => 'https://developer.esewa.com.np/',
                'adapter' => true,
                'checkout' => [
                    'sandbox'    => 'https://rc-epay.esewa.com.np/api/epay/main/v2/form',
                    'live'       => 'https://epay.esewa.com.np/api/epay/main/v2/form',
                    'sandbox_v1' => 'https://rc.esewa.com.np/epay/main',
                    'live_v1'    => 'https://esewa.com.np/epay/main',
                ],
                'status' => [
                    'sandbox' => 'https://rc.esewa.com.np/api/epay/transaction/status/',
                    'live'    => 'https://esewa.com.np/api/epay/transaction/status/',
                ],
                'fields' => [
                    'api_version' => [
                        'label' => 'ePay API Version', 'type' => 'select', 'secret' => false,
                        'required' => true, 'default' => 'v2',
                        /* Keep these short: the field sits in a narrow 3-column
                           card and long option labels get clipped by ds-select.
                           The hint below explains what each version needs. */
                        'options' => ['v2' => 'v2 (HMAC)', 'v1' => 'v1 (legacy)'],
                        'hint' => 'v2 is recommended: product code + secret key. v1 uses a merchant code only.',
                    ],
                    'merchant_code' => [
                        'label' => 'Merchant / Product Code', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'EPAYTEST or your product code',
                        'hint' => 'The merchant code (ePay v1) or product code (ePay v2) issued by eSewa.',
                    ],
                    'secret_key' => [
                        'label' => 'Secret Key', 'type' => 'password', 'secret' => true,
                        'required' => true, 'placeholder' => 'eSewa secret key',
                        'hint' => 'Used to sign the v2 request (HMAC-SHA256) and validate responses.',
                    ],
                ],
            ],

            'khalti' => [
                'label'   => 'Khalti',
                'icon'    => 'fa-mobile-screen-button',
                'color'   => '#5b21b6',
                'tagline' => 'Khalti wallet — Nepal',
                'docs'    => 'https://docs.khalti.com/khalti-epayment/',
                'adapter' => true,
                'checkout' => [
                    'sandbox' => 'https://test-pay.khalti.com/',
                    'live'    => 'https://pay.khalti.com/',
                ],
                'status' => [
                    'sandbox' => 'https://dev.khalti.com/api/v2/payment/verify/',
                    'live'    => 'https://khalti.com/api/v2/payment/verify/',
                ],
                'fields' => [
                    'public_key' => [
                        'label' => 'Public Key', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'test_public_key_... / live_public_key_...',
                        'hint' => 'Safe to expose to the browser; identifies your merchant account.',
                    ],
                    'secret_key' => [
                        'label' => 'Secret Key', 'type' => 'password', 'secret' => true,
                        'required' => true, 'placeholder' => 'Khalti secret key',
                        'hint' => 'Server-side Authorization: Key <secret> for /payment/verify/.',
                    ],
                ],
            ],

            'fonepay' => [
                'label'   => 'Fonepay',
                'icon'    => 'fa-qrcode',
                'color'   => '#b45309',
                'tagline' => 'Fonepay QR / wallet network',
                'docs'    => 'https://fonepay.com/',
                'checkout' => ['sandbox' => '', 'live' => ''],
                'status'   => ['sandbox' => '', 'live' => ''],
                'fields' => [
                    'merchant_code' => [
                        'label' => 'Merchant Code', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'Fonepay merchant code',
                        'hint' => 'Merchant identifier supplied by your bank / Fonepay.',
                    ],
                    'secret_key' => [
                        'label' => 'Secret / Private Key', 'type' => 'password', 'secret' => true,
                        'required' => true, 'placeholder' => 'Fonepay secret key',
                        'hint' => 'Used to sign the payment request hash.',
                    ],
                ],
            ],

            'imepay' => [
                'label'   => 'IME Pay',
                'icon'    => 'fa-mobile',
                'color'   => '#0369a1',
                'tagline' => 'IME Pay wallet — Nepal',
                'docs'    => 'https://imepay.com.np/',
                'checkout' => ['sandbox' => '', 'live' => ''],
                'status'   => ['sandbox' => '', 'live' => ''],
                'fields' => [
                    'merchant_code' => [
                        'label' => 'Merchant Code', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'IME Pay merchant code',
                        'hint' => 'Merchant code issued with your IME Pay onboarding.',
                    ],
                    'api_key' => [
                        'label' => 'API Key', 'type' => 'password', 'secret' => true,
                        'required' => true, 'placeholder' => 'IME Pay API key',
                        'hint' => 'Token used on the server-to-server calls.',
                    ],
                    'password' => [
                        'label' => 'API Password', 'type' => 'password', 'secret' => true,
                        'required' => false, 'placeholder' => 'Optional API password',
                        'hint' => 'Only if your IME Pay account uses one.',
                    ],
                ],
            ],

            'connectips' => [
                'label'   => 'connectIPS',
                'icon'    => 'fa-building-columns',
                'color'   => '#0f766e',
                'tagline' => 'connectIPS — direct bank payment',
                'docs'    => 'https://connectips.com/',
                'checkout' => ['sandbox' => '', 'live' => ''],
                'status'   => ['sandbox' => '', 'live' => ''],
                'fields' => [
                    'merchant_id' => [
                        'label' => 'Merchant ID', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'connectIPS merchant id',
                        'hint' => 'Provided by NCHL / your bank.',
                    ],
                    'app_id' => [
                        'label' => 'App ID', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'connectIPS app id',
                        'hint' => 'Application id registered for this portal.',
                    ],
                    'password' => [
                        'label' => 'API Password', 'type' => 'password', 'secret' => true,
                        'required' => true, 'placeholder' => 'connectIPS password',
                        'hint' => 'Used together with your private key to sign requests.',
                    ],
                ],
            ],

            'custom' => [
                'label'   => 'Other / Custom Gateway',
                'icon'    => 'fa-plug',
                'color'   => '#475569',
                'tagline' => 'Any other wallet or payment provider',
                'docs'    => '',
                'checkout' => ['sandbox' => '', 'live' => ''],
                'status'   => ['sandbox' => '', 'live' => ''],
                'fields' => [
                    'display_name' => [
                        'label' => 'Display Name', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'e.g. Prabhu Pay',
                        'hint' => 'Shown to the customer on the renewal form.',
                    ],
                    'checkout_url' => [
                        'label' => 'Checkout URL', 'type' => 'text', 'secret' => false,
                        'required' => true, 'placeholder' => 'https://provider.example/pay',
                        'hint' => 'HTTPS endpoint the renewal form redirects the customer to.',
                    ],
                    'api_key' => [
                        'label' => 'API Key', 'type' => 'password', 'secret' => true,
                        'required' => true, 'placeholder' => 'API key / client id',
                        'hint' => 'Credential sent to your provider by the adapter.',
                    ],
                    'secret_key' => [
                        'label' => 'Secret Key', 'type' => 'password', 'secret' => true,
                        'required' => false, 'placeholder' => 'Optional secret',
                        'hint' => 'Second credential, if your provider requires one.',
                    ],
                ],
            ],
        ];
    }

    /** Old env vars kept as a fallback for individual blank fields. */
    function pg_env_map(): array
    {
        return [
            'esewa'       => ['merchant_code' => 'ESEWA_MERCHANT_CODE', 'secret_key' => 'ESEWA_SECRET_KEY'],
            'khalti'     => ['public_key'    => 'KHALTI_PUBLIC_KEY',    'secret_key' => 'KHALTI_SECRET_KEY'],
            'fonepay'    => ['merchant_code' => 'FONEPAY_MERCHANT_CODE', 'secret_key' => 'FONEPAY_SECRET_KEY'],
            'imepay'     => ['merchant_code' => 'IMEPAY_MERCHANT_CODE', 'api_key'    => 'IMEPAY_API_KEY', 'password' => 'IMEPAY_PASSWORD'],
            'connectips' => ['merchant_id'   => 'CONNECTIPS_MERCHANT_ID', 'app_id'  => 'CONNECTIPS_APP_ID', 'password' => 'CONNECTIPS_PASSWORD'],
            'custom'     => ['api_key'       => 'PAYMENT_API_KEY', 'secret_key' => 'PAYMENT_SECRET_KEY'],
        ];
    }

    /* ── Crypto ─────────────────────────────────────────────────────────── */

    /** 32 raw bytes, domain-separated from the license key's own secret. */
    function pg_key(): string
    {
        $base = defined('LICENSE_SECRET_KEY') ? (string)LICENSE_SECRET_KEY : '';
        if ($base === '' && defined('DB_PASS')) $base = (string)DB_PASS;
        return hash('sha256', 'isp-system|payment-gateways|v1|' . $base, true);
    }

    /** @return string "PG1:" + base64(iv[16] || mac[32] || ciphertext) */
    function pg_encrypt(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) throw new RuntimeException('Payment settings could not be encoded.');
        $key = pg_key();
        $iv  = random_bytes(16);
        $ct  = openssl_encrypt($json, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($ct === false) throw new RuntimeException('Payment settings could not be encrypted.');
        $mac = hash_hmac('sha256', $iv . $ct, $key, true);
        return 'PG1:' . base64_encode($iv . $mac . $ct);
    }

    /** @return array|null null on a missing / tampered / undecodable blob. */
    function pg_decrypt(string $blob): ?array
    {
        if (strncmp($blob, 'PG1:', 4) !== 0) return null;
        $raw = base64_decode(substr($blob, 4), true);
        if ($raw === false || strlen($raw) < 49) return null;   // 16 iv + 32 mac + >=1 ct
        $key = pg_key();
        $iv  = substr($raw, 0, 16);
        $mac = substr($raw, 16, 32);
        $ct  = substr($raw, 48);
        if (!hash_equals(hash_hmac('sha256', $iv . $ct, $key, true), $mac)) return null;
        $json = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($json === false) return null;
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    /* ── Defaults / storage ─────────────────────────────────────────────── */

    function pg_defaults(): array
    {
        $out = [];
        foreach (array_keys(pg_registry()) as $key) {
            $out[$key] = [
                'enabled'     => 0,
                'environment' => 'sandbox',
                'values'      => [],
                'updated_at'  => null,
                'updated_by'  => null,
            ];
        }
        return $out;
    }

    /** All gateway settings, defaults merged with the decrypted stored blob. */
    function pg_load($conn): array
    {
        $out  = pg_defaults();
        $meta = [];
        try {
            if (!($conn instanceof mysqli)) return $out;
            $res = $conn->query("SELECT config_value, updated_at FROM system_config WHERE config_key='payment_api_keys' LIMIT 1");
            if (!$res || !$res->num_rows) return $out;
            $row  = $res->fetch_assoc();
            $data = pg_decrypt((string)$row['config_value']);
            if ($data === null) {
                error_log('payment_gateways: stored blob failed integrity check; ignoring it.');
                return $out;
            }
            foreach ($out as $key => $def) {
                if (!isset($data['gateways'][$key]) || !is_array($data['gateways'][$key])) continue;
                $g = $data['gateways'][$key];
                $out[$key] = [
                    'enabled'     => !empty($g['enabled']) ? 1 : 0,
                    'environment' => ($g['environment'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox',
                    'values'      => (isset($g['values']) && is_array($g['values'])) ? $g['values'] : [],
                    'updated_at'  => $g['updated_at'] ?? ($row['updated_at'] ?? null),
                    'updated_by'  => $g['updated_by'] ?? null,
                ];
            }
            $meta = $data['meta'] ?? [];
        } catch (Throwable $e) {
            error_log('payment_gateways: pg_load failed — ' . $e->getMessage());
            return $out;
        }
        $out['_meta'] = is_array($meta) ? $meta : [];
        return $out;
    }

    /**
     * Persist one gateway. $values is a field=>value map; an EMPTY value means
     * "keep the previously stored value" (secrets are never echoed to HTML).
     * Returns ['ok'=>bool, 'msg'=>string]. Verifies the write by decrypting it
     * back; on mismatch the previous blob is restored.
     */
    function pg_save($conn, string $gateway, array $patch, string $actor = ''): array
    {
        $reg = pg_registry();
        if (!isset($reg[$gateway])) return ['ok' => false, 'msg' => 'Unknown gateway.'];

        $all     = pg_load($conn);
        $previous = $all['_meta']['blob'] ?? null;
        unset($all['_meta']);

        /* Re-read the raw blob so a failed verify can restore byte-for-byte. */
        try {
            $res = $conn->query("SELECT config_value FROM system_config WHERE config_key='payment_api_keys' LIMIT 1");
            $previous = ($res && $res->num_rows) ? $res->fetch_assoc()['config_value'] : null;
        } catch (Throwable $e) {
            $previous = null;
        }

        $cur = $all[$gateway];
        $val = $cur['values'];
        foreach ($reg[$gateway]['fields'] as $field => $def) {
            if (!array_key_exists($field, $patch)) continue;
            $v = trim((string)$patch[$field]);
            if ($v === '') continue;                 /* blank = keep stored value */
            if (strlen($v) > 4096) return ['ok' => false, 'msg' => 'A credential is too long (max 4096 characters).'];
            $val[$field] = $v;
        }

        $all[$gateway] = [
            'enabled'     => !empty($patch['enabled']) ? 1 : 0,
            'environment' => (($patch['environment'] ?? '') === 'live') ? 'live' : 'sandbox',
            'values'      => $val,
            'updated_at'  => date('Y-m-d H:i:s'),
            'updated_by'  => $actor,
        ];

        $blob = pg_encrypt(['version' => 1, 'meta' => ['updated_at' => date('c'), 'updated_by' => $actor], 'gateways' => $all]);

        try {
            $stmt = $conn->prepare("INSERT INTO system_config (config_key, config_value, updated_at)
                                    VALUES ('payment_api_keys', ?, NOW())
                                    ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_at = NOW()");
            if (!$stmt) return ['ok' => false, 'msg' => 'Database error: ' . $conn->error];
            $stmt->bind_param('s', $blob);
            if (!$stmt->execute()) { $stmt->close(); return ['ok' => false, 'msg' => 'Save failed: ' . $conn->error]; }
            $stmt->close();

            $check = $conn->query("SELECT config_value FROM system_config WHERE config_key='payment_api_keys' LIMIT 1");
            $saved = ($check && $check->num_rows) ? $check->fetch_assoc()['config_value'] : '';
            $rt    = pg_decrypt((string)$saved);
            if ($rt === null || empty($rt['gateways'][$gateway]) || ($rt['gateways'][$gateway]['enabled'] ?? null) != $all[$gateway]['enabled']) {
                pg_restore_blob($conn, $previous);
                return ['ok' => false, 'msg' => 'Saved data could not be verified. Nothing was changed.'];
            }
        } catch (Throwable $e) {
            pg_restore_blob($conn, $previous);
            return ['ok' => false, 'msg' => 'Save failed: ' . $e->getMessage()];
        }
        return ['ok' => true, 'msg' => 'Saved. ' . $reg[$gateway]['label'] . ' settings updated.'];
    }

    /** Internal rollback helper used by pg_save(). */
    function pg_restore_blob($conn, ?string $previous): void
    {
        try {
            if ($previous === null) {
                $conn->query("DELETE FROM system_config WHERE config_key='payment_api_keys'");
            } else {
                $stmt = $conn->prepare("UPDATE system_config SET config_value=? WHERE config_key='payment_api_keys'");
                if ($stmt) { $stmt->bind_param('s', $previous); $stmt->execute(); $stmt->close(); }
            }
        } catch (Throwable $e) {
            error_log('payment_gateways: rollback failed — ' . $e->getMessage());
        }
    }

    /** Remove every saved credential for one gateway and disable it. */
    function pg_clear($conn, string $gateway, string $actor = ''): array
    {
        if (!isset(pg_registry()[$gateway])) return ['ok' => false, 'msg' => 'Unknown gateway.'];
        $all = pg_load($conn);
        unset($all['_meta']);
        $all[$gateway] = pg_defaults()[$gateway];
        $all[$gateway]['updated_at'] = date('Y-m-d H:i:s');
        $all[$gateway]['updated_by'] = $actor;
        $blob = pg_encrypt(['version' => 1, 'meta' => ['updated_at' => date('c'), 'updated_by' => $actor], 'gateways' => $all]);
        try {
            $stmt = $conn->prepare("INSERT INTO system_config (config_key, config_value, updated_at)
                                    VALUES ('payment_api_keys', ?, NOW())
                                    ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_at = NOW()");
            if (!$stmt) return ['ok' => false, 'msg' => 'Database error.'];
            $stmt->bind_param('s', $blob);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            return ['ok' => false, 'msg' => 'Could not clear: ' . $e->getMessage()];
        }
        return ['ok' => true, 'msg' => pg_registry()[$gateway]['label'] . ' credentials removed and gateway disabled.'];
    }

    /* ── Read API used by checkout / verification ───────────────────────── */

    /**
     * Resolved configuration for one gateway:
     *   enabled, environment, values (stored -> env fallback), checkout, status
     */
    function pg_credentials($conn, string $gateway): array
    {
        $reg = pg_registry();
        if (!isset($reg[$gateway])) return [];
        $all = pg_load($conn);
        $cfg = $all[$gateway] ?? pg_defaults()[$gateway];
        $env = pg_env_map()[$gateway] ?? [];

        $values = [];
        foreach ($reg[$gateway]['fields'] as $field => $def) {
            $v = (string)($cfg['values'][$field] ?? '');
            if ($v === '' && isset($env[$field])) {
                $e = getenv($env[$field]);
                $v = ($e === false) ? '' : (string)$e;
            }
            if ($v === '' && ($def['type'] ?? '') === 'select') {
                $v = (string)($def['default'] ?? '');
            }
            $values[$field] = $v;
        }
        $environment = $cfg['environment'];
        return [
            'key'         => $gateway,
            'label'       => ($gateway === 'custom' && ($values['display_name'] ?? '') !== '')
                                ? $values['display_name'] : $reg[$gateway]['label'],
            'icon'        => $reg[$gateway]['icon'],
            'color'       => $reg[$gateway]['color'],
            'adapter'     => !empty($reg[$gateway]['adapter']),
            'enabled'     => (int)$cfg['enabled'],
            'environment' => $environment,
            'values'      => $values,
            'checkout'    => $reg[$gateway]['checkout'][$environment] ?? '',
            'checkout_v1' => $reg[$gateway]['checkout'][$environment . '_v1'] ?? '',
            'status'      => $reg[$gateway]['status'][$environment] ?? '',
            'fields'      => $reg[$gateway]['fields'],
            'updated_at'  => $cfg['updated_at'] ?? null,
            'updated_by'  => $cfg['updated_by'] ?? null,
        ];
    }

    /** All required fields resolve AND the gateway is switched on. */
    function pg_ready($conn, string $gateway): bool
    {
        $cfg = pg_credentials($conn, $gateway);
        if (!$cfg || !$cfg['enabled']) return false;
        foreach ($cfg['fields'] as $field => $def) {
            if (!empty($def['required']) && trim((string)$cfg['values'][$field]) === '') return false;
        }
        return true;
    }

    /**
     * Gateways that may be offered on the renewal form: enabled, fully
     * configured AND with a working checkout adapter. Gateways whose keys are
     * saved but whose adapter is not installed yet are deliberately excluded —
     * a dead "Pay" button is worse than no button.
     */
    function pg_active($conn): array
    {
        $out = [];
        foreach (array_keys(pg_registry()) as $key) {
            if (pg_ready($conn, $key)) {
                $cfg = pg_credentials($conn, $key);
                if (!empty($cfg['adapter'])) $out[$key] = $cfg;
            }
        }
        return $out;
    }

    /** Human-readable state for the settings cards. */
    function pg_status($conn, string $gateway): array
    {
        $cfg = pg_credentials($conn, $gateway);
        if (!$cfg['enabled']) {
            return ['label' => 'Disabled', 'mod' => 'warning', 'ready' => false];
        }
        if (!pg_ready($conn, $gateway)) {
            return ['label' => 'Incomplete', 'mod' => 'danger', 'ready' => false];
        }
        if (empty($cfg['adapter'])) {
            return ['label' => 'Keys only', 'mod' => 'info', 'ready' => false];
        }
        return [
            'label' => $cfg['environment'] === 'live' ? 'Live' : 'Sandbox',
            'mod'   => $cfg['environment'] === 'live' ? 'success' : 'info',
            'ready' => true,
        ];
    }

    /** Safe last-4 preview, e.g. "••••••••ab12". */
    function pg_mask(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        $tail = substr($value, -4);
        return str_repeat('•', 8) . $tail;
    }

    /* ── URLs the merchant dashboard needs ──────────────────────────────── */

    function pg_base_url(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        /* Only allow a plain host[:port]; never reflect arbitrary input. */
        if (!preg_match('/^[A-Za-z0-9.\-]+(?::\d{1,5})?$/', $host)) $host = 'localhost';
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /** Callback / return URLs to paste into each gateway's merchant panel. */
    function pg_callback_urls(): array
    {
        $p = pg_base_url() . '/isp-system/payment';
        return [
            'base'            => $p,
            'renew_success'   => $p . '/renew_verify.php?status=success',
            'renew_failure'   => $p . '/renew_verify.php?status=failed',
            'renew_return'    => $p . '/renew_verify.php',
            'esewa_success'   => $p . '/esewa_verify.php?status=success',
            'esewa_failure'   => $p . '/esewa_verify.php?status=failed',
            'khalti_verify'   => $p . '/khalti_verify.php',
        ];
    }

    /** eSewa checkout action for the selected environment + API version. */
    function pg_esewa_action(array $cfg): string
    {
        $v1 = (($cfg['values']['api_version'] ?? 'v2') === 'v1');
        if ($v1) {
            return $cfg['checkout_v1'] ?: 'https://esewa.com.np/epay/main';
        }
        return $cfg['checkout'] ?: 'https://epay.esewa.com.np/api/epay/main/v2/form';
    }

    /**
     * Build the signed eSewa form fields. v2 is HMAC-SHA256 signed over
     * total_amount,transaction_uuid,product_code; v1 carries the merchant
     * service code (scd). Values here MUST match what pg_verify_callback()
     * later checks.
     */
    function pg_esewa_fields(array $cfg, float $amount, string $ref, string $success, string $failure): array
    {
        $total = number_format($amount, 2, '.', '');
        $code  = (string)($cfg['values']['merchant_code'] ?? '');

        if (($cfg['values']['api_version'] ?? 'v2') === 'v1') {
            return [
                'amt'   => $total,
                'pdc'   => '0',
                'psc'   => '0',
                'txAmt' => '0',
                'tAmt'  => $total,
                'pid'   => $ref,
                'scd'   => $code,
                'su'    => $success,
                'fu'    => $failure,
            ];
        }

        $secret = (string)($cfg['values']['secret_key'] ?? '');
        $signed = 'total_amount,transaction_uuid,product_code';
        $message = 'total_amount=' . $total . ',transaction_uuid=' . $ref . ',product_code=' . $code;
        return [
            'amount'                  => $total,
            'tax_amount'              => '0',
            'total_amount'            => $total,
            'transaction_uuid'        => $ref,
            'product_code'            => $code,
            'product_service_charge'  => '0',
            'product_delivery_charge' => '0',
            'success_url'             => $success,
            'failure_url'             => $failure,
            'signed_field_names'      => $signed,
            'signature'               => base64_encode(hash_hmac('sha256', $message, $secret, true)),
        ];
    }

    /** Validate without any network call — used by the "Check" button. */
    function pg_validate($conn, string $gateway): array
    {
        $cfg    = pg_credentials($conn, $gateway);
        $issues = [];
        if (!$cfg['enabled']) $issues[] = 'Gateway is disabled.';

        foreach ($cfg['fields'] as $field => $def) {
            if (!empty($def['required']) && trim((string)$cfg['values'][$field]) === '') {
                $issues[] = $def['label'] . ' is missing.';
            }
        }
        if ($gateway === 'custom' && !empty($cfg['values']['checkout_url'])
            && !preg_match('#^https://#i', $cfg['values']['checkout_url'])) {
            $issues[] = 'Checkout URL must use https://.';
        }
        return ['ok' => count($issues) === 0, 'issues' => $issues, 'label' => $cfg['label']];
    }
}
