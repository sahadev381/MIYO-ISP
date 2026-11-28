<?php
/**
 * notify.php — customer notifications over email and SMS.
 *
 * One place that knows how to reach a customer, so the rest of the app only has
 * to say "this happened to this customer":
 *
 *     notify_event('welcome', $customerRow);
 *     notify_event('ticket',  $customerRow, ['ticket_id' => 12, 'ticket_subject' => 'No internet']);
 *
 * Design notes worth keeping:
 *
 *  - Nothing in here is allowed to throw into a page render. Every network call
 *    is wrapped, every failure is recorded in notification_log and returned, not
 *    raised. A dead SMS gateway must never break "Add Customer".
 *  - Config lives in system_config as notify_* keys. Missing key = a sane
 *    default, so the feature is inert until somebody configures it.
 *  - Dedupe is enforced by a unique index on
 *    (username, event, period_key) — a cron that runs twice cannot double-send.
 *  - SMTP is hand-rolled against stream_socket_client so there is no dependency
 *    on an MTA being installed. Twilio is called over plain cURL for the same
 *    reason: fewer moving parts than the SDK, and clearer error text.
 */

if (!function_exists('notify_defaults')) {

    /* ─────────────────────────────────────────────────────────────────────
       Configuration
    ───────────────────────────────────────────────────────────────────── */

    /** Every notify_* key with its default. One list, used by page and engine. */
    function notify_defaults(): array
    {
        return [
            'notify_enabled'       => '0',

            /* Email */
            'notify_email_on'      => '0',
            'notify_email_mode'    => 'smtp',        // smtp | mail
            'notify_smtp_host'     => '',
            'notify_smtp_port'     => '587',
            'notify_smtp_secure'   => 'tls',         // none | tls | ssl
            'notify_smtp_user'     => '',
            'notify_smtp_pass'     => '',
            'notify_from_email'    => '',
            'notify_from_name'     => '',

            /* SMS */
            'notify_sms_on'        => '0',
            'notify_sms_provider'  => 'twilio',      // twilio | sparrow | akash | http
            'notify_sms_token'     => '',            // Sparrow / Akash API token
            'notify_sms_sender'    => '',            // Sparrow sender identity
            'notify_sms_url_override' => '',         // optional: provider moved its endpoint
            'notify_twilio_sid'    => '',
            'notify_twilio_token'  => '',
            'notify_twilio_from'   => '',
            'notify_http_method'   => 'GET',
            'notify_http_url'      => '',
            'notify_http_body'     => '',
            'notify_http_headers'  => '',
            'notify_http_user'     => '',
            'notify_http_pass'     => '',
            'notify_http_expect'   => '',
            'notify_sms_prefix'    => '977',
            'notify_sms_strip0'    => '1',

            /* Which events fire, and over which channels */
            'notify_ev_welcome_on' => '1',
            'notify_ev_welcome_ch' => 'email,sms',
            'notify_ev_renew_on'   => '1',
            'notify_ev_renew_ch'   => 'email,sms',
            'notify_ev_expiry_on'  => '1',
            'notify_ev_expiry_ch'  => 'sms',
            'notify_ev_expired_on' => '1',
            'notify_ev_expired_ch' => 'sms',
            'notify_ev_ticket_on'  => '1',
            'notify_ev_ticket_ch'  => 'email,sms',
            'notify_expiry_days'   => '3',

            /* Templates — {placeholders} documented in notify_vars() */
            'notify_tpl_welcome_subject' => 'Welcome to {company}',
            'notify_tpl_welcome_body'    => 'Hi {name}, welcome to {company}! Your account {username} is active. Plan: {plan}, valid until {expiry}. — {company}',

            'notify_tpl_renew_subject'   => '{company}: payment received, subscription renewed',
            'notify_tpl_renew_body'      => 'Hi {name}, thank you — we received Rs {amount} for {months} month(s) of {plan}. Your account {username} is active until {expiry}. — {company}',

            'notify_tpl_expiry_subject'  => '{company}: your plan expires in {days} day(s)',
            'notify_tpl_expiry_body'     => 'Hi {name}, your {company} plan ({plan}) expires on {expiry} — {days} day(s) from now. Please renew to avoid interruption.',

            'notify_tpl_expired_subject' => '{company}: your account has expired',
            'notify_tpl_expired_body'    => 'Hi {name}, your account {username} expired on {expiry}. Renew to restore your connection.',

            'notify_tpl_ticket_subject'  => '{company}: ticket #{ticket_id} received',
            'notify_tpl_ticket_body'     => 'Hi {name}, we have received your ticket #{ticket_id} "{ticket_subject}". Our team will contact you shortly.',
        ];
    }

    /** All settings, memoised for the request. $reload after writing. */
    function notify_settings(bool $reload = false): array
    {
        static $cfg = null;
        if ($cfg !== null && !$reload) {
            return $cfg;
        }

        $cfg = notify_defaults();

        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) {
            return $cfg;
        }

        $keys = [];
        foreach (array_keys($cfg) as $k) {
            $keys[] = "'" . $conn->real_escape_string($k) . "'";
        }

        $res = @$conn->query(
            "SELECT config_key, config_value FROM system_config
              WHERE config_key IN (" . implode(',', $keys) . ")"
        );
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                if (array_key_exists($row['config_key'], $cfg) && $row['config_value'] !== null) {
                    $cfg[$row['config_key']] = (string)$row['config_value'];
                }
            }
        }

        return $cfg;
    }

    /** Write one notify_* key. */
    function notify_set(string $key, string $value): bool
    {
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) {
            return false;
        }
        $k = $conn->real_escape_string($key);
        $v = $conn->real_escape_string($value);
        $ok = $conn->query(
            "INSERT INTO system_config (config_key, config_value) VALUES ('$k','$v')
             ON DUPLICATE KEY UPDATE config_value='$v'"
        );
        if ($ok) {
            notify_settings(true);
        }
        return (bool)$ok;
    }

    /** The events the UI and the dispatcher agree on. */
    function notify_events(): array
    {
        return [
            'welcome' => [
                'label' => 'Welcome — new customer',
                'icon'  => 'fa-user-plus',
                'color' => '#16a34a',
                'when'  => 'Fires the moment a customer is created in Add Customer.',
                'vars'  => ['name', 'username', 'plan', 'expiry', 'company'],
            ],
            'renew' => [
                'label' => 'Renewal — payment received',
                'icon'  => 'fa-rotate',
                'color' => '#7c3aed',
                'when'  => 'Fires after a successful renewal, from Renew Customer or the Cashdesk.',
                'vars'  => ['name', 'username', 'plan', 'expiry', 'months', 'amount', 'company'],
            ],
            'expiry' => [
                'label' => 'Expiry reminder',
                'icon'  => 'fa-clock',
                'color' => '#f59e0b',
                'when'  => 'Daily cron, for accounts expiring in exactly N days.',
                'vars'  => ['name', 'username', 'plan', 'expiry', 'days', 'company'],
            ],
            'expired' => [
                'label' => 'Account expired',
                'icon'  => 'fa-user-xmark',
                'color' => '#dc2626',
                'when'  => 'Daily cron, once per customer on the day after expiry.',
                'vars'  => ['name', 'username', 'plan', 'expiry', 'company'],
            ],
            'ticket' => [
                'label' => 'Support ticket created',
                'icon'  => 'fa-headset',
                'color' => '#0891b2',
                'when'  => 'Fires when a ticket is opened from Create Support Ticket.',
                'vars'  => ['name', 'username', 'ticket_id', 'ticket_subject', 'company'],
            ],
        ];
    }

    /* ─────────────────────────────────────────────────────────────────────
       Templating
    ───────────────────────────────────────────────────────────────────── */

    /** Company name, so every message can sign itself. */
    function notify_company(): string
    {
        global $conn;
        static $name = null;
        if ($name !== null) return $name;

        $name = 'ISP';
        if (isset($conn) && $conn instanceof mysqli) {
            $r = @$conn->query("SELECT config_value FROM system_config WHERE config_key='company_name' LIMIT 1");
            if ($r && ($row = $r->fetch_assoc()) && trim((string)$row['config_value']) !== '') {
                $name = trim($row['config_value']);
            }
        }
        return $name;
    }

    /** Placeholder set for one customer. Missing values become an em dash, never "Array". */
    function notify_vars(array $customer, array $extra = []): array
    {
        $expiry = $customer['expiry'] ?? '';
        $vars = [
            '{name}'     => (string)($customer['full_name'] ?? $customer['username'] ?? ''),
            '{username}' => (string)($customer['username'] ?? ''),
            '{plan}'     => (string)($customer['plan_name'] ?? $customer['plan'] ?? '—'),
            '{expiry}'   => $expiry !== '' ? date('d M Y', strtotime((string)$expiry)) : '—',
            '{phone}'    => (string)($customer['phone'] ?? ''),
            '{company}'  => notify_company(),
            '{days}'     => (string)($extra['days'] ?? ''),
            '{ticket_id}'      => (string)($extra['ticket_id'] ?? ''),
            '{ticket_subject}' => (string)($extra['ticket_subject'] ?? ''),
            '{amount}'   => (string)($extra['amount'] ?? ''),
            '{months}'   => (string)($extra['months'] ?? ''),
            '{invoice_id}' => (string)($extra['invoice_id'] ?? ''),
        ];
        return $vars;
    }

    function notify_render(string $tpl, array $vars): string
    {
        return strtr($tpl, $vars);
    }

    /* ─────────────────────────────────────────────────────────────────────
       Email — minimal SMTP client (no MTA, no dependency)
    ───────────────────────────────────────────────────────────────────── */

    function notify_smtp_read($fp): string
    {
        $out = '';
        while (!feof($fp)) {
            $line = fgets($fp, 1024);
            if ($line === false) break;
            $out .= $line;
            /* A status line is "250 " or "250-"; only a space ends the reply. */
            if (preg_match('/^\d{3} /', $line)) break;
        }
        return $out;
    }

    /**
     * Send one command and return [ok, response]. $expect is a list of accepted
     * status codes.
     */
    function notify_smtp_cmd($fp, string $cmd, array $expect): array
    {
        if ($cmd !== '') {
            fwrite($fp, $cmd . "\r\n");
        }
        $resp = notify_smtp_read($fp);
        $code = (int)substr(ltrim($resp), 0, 3);
        return [in_array($code, $expect, true), $resp, $code];
    }

    /**
     * Send a plain-text email. Returns ['ok'=>bool, 'detail'=>string].
     */
    function notify_send_email(array $s, string $to, string $subject, string $body): array
    {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'detail' => 'invalid recipient address: ' . $to];
        }

        $fromEmail = trim($s['notify_from_email']);
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'detail' => 'notify_from_email is not a valid address'];
        }
        $fromName = trim($s['notify_from_name']) ?: notify_company();

        /* Header-safe encoding: the subject may contain an en dash or Nepali. */
        $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $encFrom    = '=?UTF-8?B?' . base64_encode($fromName) . '?= <' . $fromEmail . '>';

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $encFrom,
            'To: <' . $to . '>',
            'Subject: ' . $encSubject,
            'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . (parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST) ?: 'localhost') . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'X-Mailer: ISP-System',
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");

        /* ── PHP mail() — needs a working local MTA ── */
        if (($s['notify_email_mode'] ?? 'smtp') === 'mail') {
            $ok = @mail($to, $encSubject, chunk_split(base64_encode($body), 76, "\r\n"),
                        implode("\r\n", array_slice($headers, 1)));
            return ['ok' => (bool)$ok, 'detail' => $ok ? 'handed to local mail()' : 'mail() returned false'];
        }

        /* ── SMTP ── */
        $host   = trim($s['notify_smtp_host']);
        $port   = (int)($s['notify_smtp_port'] ?: 587);
        $secure = strtolower(trim($s['notify_smtp_secure'] ?: 'none'));
        if ($host === '') {
            return ['ok' => false, 'detail' => 'SMTP host is empty'];
        }

        $transport = ($secure === 'ssl') ? 'ssl://' : 'tcp://';
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);

        $errno = 0; $errstr = '';
        $fp = @stream_socket_client($transport . $host . ':' . $port, $errno, $errstr, 12,
                                   STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            return ['ok' => false, 'detail' => "connect failed: $errstr ($errno)"];
        }
        stream_set_timeout($fp, 12);

        $trace = [];
        [$ok, $resp] = notify_smtp_cmd($fp, '', [220]);
        $trace[] = trim($resp);
        if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'no SMTP greeting: ' . trim($resp)]; }

        $ehloHost = $_SERVER['SERVER_NAME'] ?? gethostname() ?: 'localhost';
        [$ok, $resp] = notify_smtp_cmd($fp, 'EHLO ' . $ehloHost, [250]);
        $trace[] = trim($resp);
        if (!$ok) {
            [$ok, $resp] = notify_smtp_cmd($fp, 'HELO ' . $ehloHost, [250]);
            $trace[] = trim($resp);
            if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'EHLO/HELO rejected: ' . trim($resp)]; }
        }

        if ($secure === 'tls') {
            [$ok, $resp] = notify_smtp_cmd($fp, 'STARTTLS', [220]);
            $trace[] = trim($resp);
            if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'STARTTLS rejected: ' . trim($resp)]; }
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                                                  | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                fclose($fp);
                return ['ok' => false, 'detail' => 'TLS handshake failed'];
            }
            [$ok, $resp] = notify_smtp_cmd($fp, 'EHLO ' . $ehloHost, [250]);
            $trace[] = trim($resp);
        }

        $user = trim($s['notify_smtp_user']);
        if ($user !== '') {
            [$ok, $resp] = notify_smtp_cmd($fp, 'AUTH LOGIN', [334]);
            $trace[] = trim($resp);
            if ($ok) {
                [$ok, $resp] = notify_smtp_cmd($fp, base64_encode($user), [334]);
                $trace[] = trim($resp);
            }
            if ($ok) {
                [$ok, $resp] = notify_smtp_cmd($fp, base64_encode((string)$s['notify_smtp_pass']), [235]);
                $trace[] = trim($resp);
            }
            if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'AUTH failed: ' . trim($resp)]; }
        }

        [$ok, $resp] = notify_smtp_cmd($fp, 'MAIL FROM:<' . $fromEmail . '>', [250]);
        $trace[] = trim($resp);
        if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'MAIL FROM rejected: ' . trim($resp)]; }

        [$ok, $resp] = notify_smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        $trace[] = trim($resp);
        if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'RCPT TO rejected: ' . trim($resp)]; }

        [$ok, $resp] = notify_smtp_cmd($fp, 'DATA', [354]);
        $trace[] = trim($resp);
        if (!$ok) { fclose($fp); return ['ok' => false, 'detail' => 'DATA rejected: ' . trim($resp)]; }

        /* Dot-stuffing: a body line of "." would end the message early. */
        $safe = preg_replace('/^\./m', '..', $data);
        fwrite($fp, $safe . "\r\n.\r\n");
        [$ok, $resp] = notify_smtp_cmd($fp, '', [250]);
        $trace[] = trim($resp);
        notify_smtp_cmd($fp, 'QUIT', [221]);
        fclose($fp);

        if (!$ok) {
            return ['ok' => false, 'detail' => 'message rejected: ' . trim($resp)];
        }
        return ['ok' => true, 'detail' => 'smtp accepted'];
    }

    /* ─────────────────────────────────────────────────────────────────────
       SMS
    ───────────────────────────────────────────────────────────────────── */

    /** 9856060283 -> 9779856060283 (configurable prefix, optional 0-strip). */
    function notify_normalize_phone(string $phone, array $s): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === '') return '';

        if (($s['notify_sms_strip0'] ?? '1') === '1') {
            $digits = ltrim($digits, '0');
        }

        $prefix = trim((string)($s['notify_sms_prefix'] ?? ''));
        if ($prefix !== '' && strpos($digits, $prefix) !== 0) {
            $digits = $prefix . $digits;
        }
        return $digits;
    }

    /* ─────────────────────────────────────────────────────────────────────
       SMS providers

       A named provider is only a preset for the same HTTP call the generic
       gateway already makes — one transport to trust, not four. `check` is the
       part that differs: every gateway answers success its own way.
    ───────────────────────────────────────────────────────────────────── */

    function notify_sms_providers(): array
    {
        return [
            'sparrow' => [
                'label'  => 'Sparrow SMS — Nepal',
                'docs'   => 'https://docs.sparrowsms.com/sms/outgoing_sendsms/',
                'hint'   => 'Token and sender identity from web.sparrowsms.com. Numbers leave as 10 digits.',
                'fields' => ['token', 'sender'],
                'method' => 'POST',
                'url'    => 'https://api.sparrowsms.com/v2/sms/',
                'type'   => 'application/x-www-form-urlencoded',
                'params' => ['token' => '{token}', 'from' => '{sender}', 'to' => '{to}', 'text' => '{message}'],
                'phone'  => 'local',                     // 9856060283, never 977…
                'check'  => ['json_code', 'response_code', 200],
            ],
            'akash' => [
                'label'  => 'Akash SMS — Nepal',
                'docs'   => 'https://sms.aakashsms.com/',
                'hint'   => 'Auth token from your Akash dashboard. The sender name is registered on their side.',
                'fields' => ['token'],
                'method' => 'POST',
                'url'    => 'https://sms.aakashsms.com/sms/v3/send/',
                'type'   => 'application/x-www-form-urlencoded',
                'params' => ['auth_token' => '{token}', 'to' => '{to}', 'text' => '{message}'],
                'phone'  => 'local',
                'check'  => ['json_no_error'],
            ],
            'twilio' => [
                'label'  => 'Twilio — global',
                'docs'   => 'https://console.twilio.com/',
                'hint'   => 'Account SID, auth token and a Twilio number in +977 form.',
                'fields' => ['sid', 'token', 'sender'],
                'method' => 'POST',
                'url'    => '',                          // built from the account SID
                'type'   => 'application/x-www-form-urlencoded',
                'body'   => '',
                'phone'  => 'intl',                      // +977…
                'check'  => ['http'],
            ],
            'http' => [
                'label'  => 'Generic HTTP gateway',
                'docs'   => '',
                'hint'   => 'Any gateway. Put {to} and {message} where they belong; {to_url} and {message_url} arrive pre-encoded.',
                'fields' => ['http'],
                'method' => '',
                'url'    => '',
                'type'   => '',
                'body'   => '',
                'phone'  => 'intl',
                'check'  => ['contains'],
            ],
        ];
    }

    /**
     * Turn settings into a ready-to-send request.
     *
     * Kept apart from the transport so the request shape can be asserted without
     * touching the network — which is the only way to test a provider you do not
     * have credentials for.
     *
     * @return array{ok:bool,detail:string,req?:array}
     */
    function notify_sms_build(array $s, string $to, string $message): array
    {
        $key = (string)($s['notify_sms_provider'] ?? 'twilio');
        $all = notify_sms_providers();
        if (!isset($all[$key])) {
            return ['ok' => false, 'detail' => "unknown SMS provider '$key'"];
        }
        $p = $all[$key];

        /* Nepali gateways expect the local 10-digit form and reject 977… */
        if ($p['phone'] === 'local') {
            $to = preg_replace('/^977/', '', $to);
        }

        $vars = [
            '{token}'       => trim((string)($s['notify_sms_token'] ?? '')),
            '{sender}'      => trim((string)($s['notify_sms_sender'] ?? '')),
            '{to}'          => $to,
            '{message}'     => $message,
            '{to_url}'      => rawurlencode($to),
            '{message_url}' => rawurlencode($message),
        ];

        /* ── Twilio ── */
        if ($key === 'twilio') {
            $sid   = trim((string)($s['notify_twilio_sid'] ?? ''));
            $token = trim((string)($s['notify_twilio_token'] ?? ''));
            $from  = trim((string)($s['notify_twilio_from'] ?? ''));
            if ($sid === '' || $token === '' || $from === '') {
                return ['ok' => false, 'detail' => 'Twilio SID / token / from number incomplete'];
            }
            return ['ok' => true, 'detail' => '', 'req' => [
                'label'   => $p['label'],
                'method'  => 'POST',
                'url'     => 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json',
                'body'    => http_build_query(['To' => '+' . $to, 'From' => $from, 'Body' => $message]),
                'type'    => 'application/x-www-form-urlencoded',
                'headers' => [],
                'userpwd' => $sid . ':' . $token,
                'check'   => ['json_created'],
            ]];
        }

        /* ── Generic HTTP gateway ── */
        if ($key === 'http') {
            $url = trim((string)($s['notify_http_url'] ?? ''));
            if ($url === '') {
                return ['ok' => false, 'detail' => 'SMS gateway URL is empty'];
            }
            $method  = strtoupper((string)($s['notify_http_method'] ?? 'GET')) === 'POST' ? 'POST' : 'GET';
            $headers = [];
            foreach (preg_split('/\r\n|\n/', (string)($s['notify_http_headers'] ?? '')) as $line) {
                if (trim($line) !== '') $headers[] = trim($line);
            }
            $user = trim((string)($s['notify_http_user'] ?? ''));
            return ['ok' => true, 'detail' => '', 'req' => [
                'label'   => $p['label'],
                'method'  => $method,
                'url'     => strtr($url, $vars),
                'body'    => strtr((string)($s['notify_http_body'] ?? ''), $vars),
                'type'    => 'application/x-www-form-urlencoded',
                'headers' => $headers,
                'userpwd' => $user !== '' ? $user . ':' . (string)($s['notify_http_pass'] ?? '') : null,
                'check'   => ['contains', trim((string)($s['notify_http_expect'] ?? ''))],
            ]];
        }

        /* ── Named Nepali provider ── */
        if ($vars['{token}'] === '') {
            return ['ok' => false, 'detail' => $p['label'] . ': API token is empty'];
        }
        if (in_array('sender', $p['fields'], true) && $vars['{sender}'] === '') {
            return ['ok' => false, 'detail' => $p['label'] . ': sender identity is empty'];
        }

        $url = trim((string)($s['notify_sms_url_override'] ?? ''));
        if ($url === '') $url = $p['url'];

        /* Build the body with http_build_query rather than string substitution:
         * a message containing & or + would otherwise corrupt the form. */
        $body = '';
        if (!empty($p['params'])) {
            $params = [];
            foreach ($p['params'] as $k => $v) {
                $params[$k] = strtr((string)$v, $vars);
            }
            $body = http_build_query($params);
        }

        return ['ok' => true, 'detail' => '', 'req' => [
            'label'   => $p['label'],
            'method'  => $p['method'],
            'url'     => $url,
            'body'    => $body,
            'type'    => $p['type'],
            'headers' => [],
            'userpwd' => null,
            'check'   => $p['check'],
        ]];
    }

    /** Send a built request and judge the answer. */
    function notify_sms_dispatch(array $req): array
    {
        $label = (string)($req['label'] ?? 'gateway');
        $opts  = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
        ];

        $headers = (array)($req['headers'] ?? []);

        if (($req['method'] ?? 'GET') === 'POST') {
            $opts[CURLOPT_POST]       = true;
            $opts[CURLOPT_POSTFIELDS] = (string)($req['body'] ?? '');
            if ($opts[CURLOPT_POSTFIELDS] !== '' && !preg_grep('/^content-type:/i', $headers)) {
                $type = (string)($req['type'] ?? '');
                if ($type === '') $type = 'application/x-www-form-urlencoded';
                $headers[] = 'Content-Type: ' . $type;
            }
        }
        if ($headers) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        if (!empty($req['userpwd'])) {
            $opts[CURLOPT_USERPWD] = (string)$req['userpwd'];
        }

        $ch = curl_init((string)$req['url']);
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'detail' => "$label curl: $err"];
        }

        $raw = trim(preg_replace('/\s+/', ' ', (string)$body));
        if (strlen($raw) > 150) $raw = substr($raw, 0, 150) . '…';

        /* Transport failure first. A 403 from Sparrow still carries a readable
         * body, so keep it — that body is usually the actual reason. */
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'detail' => "$label HTTP $code: $raw"];
        }

        $check = (array)($req['check'] ?? ['http']);

        switch ($check[0] ?? 'http') {

            case 'json_created':            // Twilio: 201 + sid
                $j   = json_decode((string)$body, true);
                $sid = is_array($j) ? (string)($j['sid'] ?? '') : '';
                return ['ok' => true, 'detail' => $sid !== ''
                    ? "$label accepted sid=$sid"
                    : "$label HTTP $code"];

            case 'json_code':               // Sparrow: {"response_code":200,…}
                $j = json_decode((string)$body, true);
                if (!is_array($j)) {
                    return ['ok' => false, 'detail' => "$label: expected JSON, got: $raw"];
                }
                $field = (string)($check[1] ?? 'response_code');
                $want  = (string)($check[2] ?? '200');
                $got   = (string)($j[$field] ?? '');
                if ($got !== $want) {
                    $msg = (string)($j['response'] ?? $j['message'] ?? $raw);
                    return ['ok' => false, 'detail' => "$label $field=$got: $msg"];
                }
                $count = (string)($j['count'] ?? '');
                return ['ok' => true, 'detail' => "$label $field=$got" . ($count !== '' ? " count=$count" : '')];

            case 'json_no_error':           // Akash: {"error":false,…}
                $j = json_decode((string)$body, true);
                if (!is_array($j)) {
                    return ['ok' => false, 'detail' => "$label: expected JSON, got: $raw"];
                }
                if (!empty($j['error'])) {
                    $msg = (string)($j['message'] ?? $j['response'] ?? $raw);
                    return ['ok' => false, 'detail' => "$label rejected: $msg"];
                }
                return ['ok' => true, 'detail' => "$label accepted"];

            case 'contains':
                $needle = (string)($check[1] ?? '');
                if ($needle !== '' && stripos((string)$body, $needle) === false) {
                    return ['ok' => false, 'detail' => "$label HTTP $code but response lacked \"$needle\": $raw"];
                }
                return ['ok' => true, 'detail' => "$label HTTP $code"];

            default:
                return ['ok' => true, 'detail' => "$label HTTP $code"];
        }
    }

    function notify_send_sms(array $s, string $phone, string $message): array
    {
        $to = notify_normalize_phone($phone, $s);
        if ($to === '') {
            return ['ok' => false, 'detail' => 'no usable phone number'];
        }

        $built = notify_sms_build($s, $to, $message);
        if (empty($built['ok'])) {
            return ['ok' => false, 'detail' => (string)($built['detail'] ?? 'could not build SMS request')];
        }

        return notify_sms_dispatch($built['req']);
    }

    /* ─────────────────────────────────────────────────────────────────────
       Log + dispatch
    ───────────────────────────────────────────────────────────────────── */

    function notify_log_write(array $row): void
    {
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli)) return;

        $stmt = @$conn->prepare(
            "INSERT INTO notification_log
                (customer_id, username, event, channel, recipient, subject, body, status, detail, period_key)
             VALUES (?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE status=VALUES(status), detail=VALUES(detail), created_at=NOW()"
        );
        if (!$stmt) return;

        $cid  = (int)($row['customer_id'] ?? 0);
        $user = (string)($row['username'] ?? '');
        $ev   = (string)($row['event'] ?? '');
        $ch   = (string)($row['channel'] ?? '');
        $rcpt = (string)($row['recipient'] ?? '');
        $subj = (string)($row['subject'] ?? '');
        $body = (string)($row['body'] ?? '');
        $stat = (string)($row['status'] ?? '');
        $det  = (string)($row['detail'] ?? '');
        $pk   = isset($row['period_key']) ? (string)$row['period_key'] : null;

        $stmt->bind_param("isssssssss", $cid, $user, $ev, $ch, $rcpt, $subj, $body, $stat, $det, $pk);
        @$stmt->execute();
        $stmt->close();
    }

    /** Has this exact event already gone out for this period? */
    function notify_already_sent(string $username, string $event, string $periodKey): bool
    {
        global $conn;
        if (!isset($conn) || !($conn instanceof mysqli) || $periodKey === '') return false;

        $stmt = @$conn->prepare(
            "SELECT id FROM notification_log
              WHERE username=? AND event=? AND period_key=? AND status='sent' LIMIT 1"
        );
        if (!$stmt) return false;
        $stmt->bind_param("sss", $username, $event, $periodKey);
        $stmt->execute();
        $hit = (bool)$stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $hit;
    }

    /**
     * Fire one event for one customer.
     *
     * $extra may carry: days, ticket_id, ticket_subject, amount, period_key
     * (period_key enables dedupe — the same event+period never sends twice).
     *
     * Returns ['sent'=>int,'failed'=>int,'skipped'=>int,'results'=>array].
     */
    function notify_event(string $event, array $customer, array $extra = []): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'results' => []];

        $s = notify_settings();
        $events = notify_events();
        if (!isset($events[$event])) {
            $out['results'][] = ['channel' => '-', 'ok' => false, 'detail' => "unknown event '$event'"];
            $out['failed']++;
            return $out;
        }
        if (($s['notify_enabled'] ?? '0') !== '1') {
            $out['skipped']++;
            $out['results'][] = ['channel' => '-', 'ok' => false, 'detail' => 'notifications are switched off'];
            return $out;
        }
        if (($s['notify_ev_' . $event . '_on'] ?? '0') !== '1') {
            $out['skipped']++;
            $out['results'][] = ['channel' => '-', 'ok' => false, 'detail' => "event '$event' is switched off"];
            return $out;
        }

        $username = (string)($customer['username'] ?? '');
        $periodKey = (string)($extra['period_key'] ?? '');

        if ($periodKey !== '' && notify_already_sent($username, $event, $periodKey)) {
            $out['skipped']++;
            $out['results'][] = ['channel' => '-', 'ok' => false, 'detail' => 'already sent for this period'];
            return $out;
        }

        $channels = array_filter(array_map('trim', explode(',', (string)($s['notify_ev_' . $event . '_ch'] ?? ''))));
        $vars     = notify_vars($customer, $extra);

        $subject = notify_render((string)($s['notify_tpl_' . $event . '_subject'] ?? $event), $vars);
        $body    = notify_render((string)($s['notify_tpl_' . $event . '_body'] ?? ''), $vars);

        foreach ($channels as $channel) {

            if ($channel === 'email') {
                if (($s['notify_email_on'] ?? '0') !== '1') {
                    $out['skipped']++;
                    $out['results'][] = ['channel' => 'email', 'ok' => false, 'detail' => 'email channel is off'];
                    continue;
                }
                $to = trim((string)($customer['email'] ?? ''));
                if ($to === '') {
                    $out['skipped']++;
                    $out['results'][] = ['channel' => 'email', 'ok' => false, 'detail' => 'customer has no email address'];
                    continue;
                }
                $res = notify_send_email($s, $to, $subject, $body);
                notify_log_write([
                    'customer_id' => $customer['id'] ?? 0, 'username' => $username,
                    'event' => $event, 'channel' => 'email', 'recipient' => $to,
                    'subject' => $subject, 'body' => $body,
                    'status' => $res['ok'] ? 'sent' : 'failed', 'detail' => $res['detail'],
                    'period_key' => $periodKey ?: null,
                ]);
                $out[$res['ok'] ? 'sent' : 'failed']++;
                $out['results'][] = ['channel' => 'email', 'ok' => $res['ok'], 'detail' => $res['detail']];
                continue;
            }

            if ($channel === 'sms') {
                if (($s['notify_sms_on'] ?? '0') !== '1') {
                    $out['skipped']++;
                    $out['results'][] = ['channel' => 'sms', 'ok' => false, 'detail' => 'SMS channel is off'];
                    continue;
                }
                $to = trim((string)($customer['phone'] ?? ''));
                if ($to === '') {
                    $out['skipped']++;
                    $out['results'][] = ['channel' => 'sms', 'ok' => false, 'detail' => 'customer has no phone number'];
                    continue;
                }
                $res = notify_send_sms($s, $to, $body);
                notify_log_write([
                    'customer_id' => $customer['id'] ?? 0, 'username' => $username,
                    'event' => $event, 'channel' => 'sms', 'recipient' => $to,
                    'subject' => $subject, 'body' => $body,
                    'status' => $res['ok'] ? 'sent' : 'failed', 'detail' => $res['detail'],
                    'period_key' => $periodKey ?: null,
                ]);
                $out[$res['ok'] ? 'sent' : 'failed']++;
                $out['results'][] = ['channel' => 'sms', 'ok' => $res['ok'], 'detail' => $res['detail']];
                continue;
            }
        }

        return $out;
    }

    /** Settings-page "send a test" button. Does not consult event toggles. */
    function notify_test(string $channel, string $to): array
    {
        $s = notify_settings();
        $subject = notify_company() . ' — test notification';
        $body    = 'This is a test message from ' . notify_company()
                 . ' sent at ' . date('d M Y H:i') . '. If you can read this, the '
                 . $channel . ' channel is configured correctly.';

        return $channel === 'email'
            ? notify_send_email($s, $to, $subject, $body)
            : notify_send_sms($s, $to, $body);
    }
}
