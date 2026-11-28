<?php
/**
 * includes/portal.php — Portal / multi-domain / SSL configuration store + helpers.
 * ---------------------------------------------------------------------------
 * Single source of truth for:
 *   - per-portal domain + access mode (admin / cashdesk / customer)
 *   - global "Force HTTPS" toggle
 *   - self-signed SSL certificate generation + Apache activation
 *
 * Everything is persisted as ONE JSON blob in system_config (config_key='portals').
 * Enforcement (portal_enforce) is wired into the bootstrap of each portal and
 * runs on every request, but is a no-op until an admin explicitly sets a domain
 * and a restrictive access mode — defaults are permissive, so nothing breaks.
 */

if (!function_exists('portal_defaults')) {

    function portal_defaults(): array
    {
        return [
            'admin'    => ['domain' => '', 'mode' => 'both', 'location' => '/var/www/html/isp-system'],
            'cashdesk' => ['domain' => '', 'mode' => 'both', 'location' => '/var/www/html/isp-system/cashdesk'],
            'customer' => ['domain' => '', 'mode' => 'both', 'location' => '/var/www/html/isp-system/customer'],
            'acs'      => ['domain' => '', 'mode' => 'both', 'location' => '/var/www/html/isp-system/acs'],
            'force_https' => false,
            'ssl' => [
                'installed' => false,
                'provider'  => '',   // 'self' | 'letsencrypt'
                'cn'       => '',
                'san'      => '',
                'issued'   => '',
                'expires'  => '',
                'cert'     => '',
                'key'      => '',
            ],
        ];
    }

    /* ── Read merged config ──────────────────────────────────────────────── */
    function portal_get(): array
    {
        global $conn;
        $def = portal_defaults();
        try {
            if (!empty($conn) && is_object($conn)) {
                $r = $conn->query("SELECT config_value FROM system_config WHERE config_key='portals' LIMIT 1");
                if ($r && $row = $r->fetch_assoc()) {
                    $stored = json_decode($row['config_value'], true);
                    if (is_array($stored)) {
                    foreach (['admin', 'cashdesk', 'customer', 'acs'] as $p) {
                        if (isset($stored[$p]) && is_array($stored[$p])) {
                            $def[$p]['domain']   = trim((string)($stored[$p]['domain'] ?? ''));
                            $def[$p]['mode']     = in_array($stored[$p]['mode'] ?? 'both', ['both', 'ip', 'domain'], true)
                                ? $stored[$p]['mode'] : 'both';
                            $def[$p]['location'] = trim((string)($stored[$p]['location'] ?? $def[$p]['location']));
                        }
                    }
                        $def['force_https'] = !empty($stored['force_https']);
                        if (isset($stored['ssl']) && is_array($stored['ssl'])) {
                            $def['ssl'] = array_merge($def['ssl'], $stored['ssl']);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('portal_get: ' . $e->getMessage());
        }
        return $def;
    }

    /* ── Persist (generic) ───────────────────────────────────────────────── */
    function portal_persist(array $cfg): void
    {
        global $conn;
        $json = $conn->real_escape_string(json_encode($cfg, JSON_UNESCAPED_SLASHES));
        $conn->query("INSERT INTO system_config (config_key, config_value) VALUES ('portals','$json')
                      ON DUPLICATE KEY UPDATE config_value='$json'");
    }

    /* ── Save posted settings (validated) ───────────────────────────────── */
    function portal_save(array $post): array
    {
        global $conn;
        if (empty($conn) || !is_object($conn)) {
            return ['ok' => false, 'msg' => 'Database unavailable.'];
        }
        $cur  = portal_get();
        $next = portal_defaults();
        $modes = ['both', 'ip', 'domain'];

        foreach (['admin', 'cashdesk', 'customer', 'acs'] as $p) {
            $src = $post[$p] ?? [];
            $d = trim((string)($src['domain'] ?? $cur[$p]['domain'] ?? ''));
            $d = preg_replace('#^https?://#i', '', $d);
            $d = rtrim($d, '/');
            $m = strtolower(trim((string)($src['mode'] ?? $cur[$p]['mode'] ?? 'both')));
            if (!in_array($m, $modes, true)) {
                $m = 'both';
            }
            if ($d !== '' && !preg_match('/^[a-z0-9\-\.]+$/i', $d)) {
                return ['ok' => false, 'msg' => "Invalid domain for $p: $d"];
            }
            // Guard against self-lockout: a restrictive mode needs a domain.
            if ($m !== 'both' && $d === '') {
                $m = 'both';
            }
            $loc = trim((string)($src['location'] ?? $cur[$p]['location'] ?? ''));
            if ($loc === '') {
                $loc = portal_defaults()[$p]['location'] ?? '';
            }
            if ($loc !== '' && !preg_match('#^/[a-zA-Z0-9_./\-]+$#', $loc)) {
                return ['ok' => false, 'msg' => "Invalid access location for $p: $loc"];
            }
            $next[$p]['domain']   = $d;
            $next[$p]['mode']     = $m;
            $next[$p]['location'] = $loc;
        }

        $next['force_https'] = !empty($post['force_https']);
        $next['ssl']         = $cur['ssl']; // preserved across saves

        portal_persist($next);
        if ($conn->error) {
            return ['ok' => false, 'msg' => 'DB error: ' . $conn->error];
        }
        return ['ok' => true, 'msg' => 'Portal configuration saved.'];
    }

    function portal_reset(): array
    {
        global $conn;
        if (empty($conn) || !is_object($conn)) {
            return ['ok' => false, 'msg' => 'Database unavailable.'];
        }
        $conn->query("DELETE FROM system_config WHERE config_key='portals'");
        return ['ok' => true, 'msg' => 'Portal configuration reset to defaults.'];
    }

    /* ── Host / IP helpers ──────────────────────────────────────────────── */
    function portal_current_host(): string
    {
        return $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
    }

    function portal_is_ip_host(string $host): bool
    {
        $h = preg_replace('/:\d+$/', '', (string)$host);
        return filter_var($h, FILTER_VALIDATE_IP) !== false;
    }

    function portal_server_ip(): string
    {
        static $ip = null;
        if ($ip !== null) {
            return $ip;
        }
        $ip = $_SERVER['SERVER_ADDR'] ?? '';
        if (!$ip || $ip === '127.0.0.1' || $ip === '::1') {
            $ip = gethostbyname(gethostname());
        }
        return $ip ?: '127.0.0.1';
    }

    /* ── Auto-detect which portal is being served ───────────────────────── */
    function portal_detect(): string
    {
        $f = $_SERVER['SCRIPT_FILENAME'] ?? '';
        $u = $_SERVER['REQUEST_URI'] ?? '';
        if (stripos($f, '/cashdesk/') !== false || stripos($u, '/cashdesk/') !== false) {
            return 'cashdesk';
        }
        if (stripos($f, '/customer/') !== false || stripos($u, '/customer/') !== false) {
            return 'customer';
        }
        if (stripos($f, '/acs/') !== false || stripos($u, '/acs/') !== false) {
            return 'acs';
        }
        return 'admin';
    }

    /* ── Enforcement (call from each portal bootstrap) ──────────────────── */
    function portal_enforce(string $portal = null): void
    {
        /* CLI guard — force-HTTPS / domain access rules are browser concerns
           only. In CLI there is no HTTPS superglobal, so with force_https=ON
           the redirect branch below used to `exit` on EVERY cron script that
           requires config.php, silently killing cron_mac_lock.php, cron_fup.php,
           cron_backup.php, etc. Never apply HTTP redirects to CLI runs. */
        if (PHP_SAPI === 'cli') {
            return;
        }

        if ($portal === null) {
            $portal = portal_detect();
        }

        // Safety valve: never block login, the config page itself, or logout.
        $script = strtolower(basename($_SERVER['SCRIPT_NAME'] ?? ''));
        $safe = ['index.php', 'login.php', 'portal.php', 'logout.php'];
        if (in_array($script, $safe, true)) {
            return;
        }
        if (isset($_GET['__portal_bypass'])) {
            return;
        }

        $cfg    = portal_get();
        $entry  = $cfg[$portal] ?? ['domain' => '', 'mode' => 'both'];
        $mode   = $entry['mode'] ?? 'both';
        $domain = strtolower(trim((string)($entry['domain'] ?? '')));
        $host   = strtolower(trim(portal_current_host()));

        // Force-HTTPS redirect — only when SSL is actually installed.
        if (!empty($cfg['force_https']) && !empty($cfg['ssl']['installed'])
            && empty($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] ?? 'off') === 'off') {
            $url = 'https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/');
            header('Location: ' . $url, true, 301);
            exit;
        }

        if ($mode === 'both' || $domain === '') {
            return;
        }

        $isIp = portal_is_ip_host($host);
        if ($mode === 'domain' && $isIp) {
            portal_deny("This portal is configured for <strong>domain access only</strong>: <code>"
                . htmlspecialchars($domain) . "</code>. Please open it using that domain URL.");
        }
        if ($mode === 'ip' && !$isIp) {
            portal_deny("This portal is configured for <strong>IP access only</strong>: <code>"
                . htmlspecialchars(portal_server_ip()) . "</code>.");
        }
    }

    function portal_deny(string $msg): void
    {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Access restricted</title>'
           . '<style>body{font-family:system-ui,sans-serif;background:#f8fafc;display:flex;align-items:center;'
           . 'justify-content:center;height:100vh;margin:0}div{background:#fff;padding:40px;border-radius:12px;'
           . 'box-shadow:0 2px 10px rgba(0,0,0,.1);max-width:520px;text-align:center}'
           . 'h2{color:#dc2626;margin:0 0 10px}code{background:#f1f5f9;padding:2px 6px;border-radius:5px}'
           . 'p{color:#64748b;font-size:14px}.hint{color:#94a3b8;font-size:12px;margin-top:18px}</style></head>'
           . '<body><div><h2>Access restricted</h2><p>' . $msg . '</p>'
           . '<p class="hint">If you were locked out by mistake, append <code>?__portal_bypass=1</code> to the URL to reach Settings.</p>'
           . '</div></body></html>';
        exit;
    }

    /* ── SSL generation (PHP openssl — no root required) ────────────────── */
    function portal_ssl_dir(): string
    {
        $d = __DIR__ . '/../storage/ssl';
        if (!is_dir($d)) {
            @mkdir($d, 0755, true);
        }
        return $d;
    }

    function portal_resolves_here(string $domain): bool
    {
        $ip  = portal_server_ip();
        $out = [];
        if (function_exists('exec')) {
            exec('getent hosts ' . escapeshellarg($domain) . ' 2>/dev/null', $out);
        }
        foreach ($out as $ln) {
            $parts = preg_split('/\s+/', trim((string)$ln));
            if (!empty($parts) && filter_var($parts[0], FILTER_VALIDATE_IP) && $parts[0] === $ip) {
                return true;
            }
        }
        return false;
    }

    /**
     * Install a real Let's Encrypt certificate for every configured portal domain
     * that actually resolves to THIS server. Domains whose DNS points elsewhere are
     * skipped (with a warning) rather than failing the whole request.
     *
     * The ACME HTTP-01 challenge is served from the Apache DocumentRoot of the :80
     * vhost (where /.well-known/acme-challenge/ is reachable) — independent of each
     * portal's "access location" (its own app directory).
     */
    function portal_install_letsencrypt(): array
    {
        $cfg = portal_get();
        $ip  = portal_server_ip();

        // Webroot = Apache DocumentRoot of the :80 vhost.
        $webroot = '/var/www/html';
        $vhost   = '/etc/apache2/sites-available/isp-system.conf';
        if (is_readable($vhost) && preg_match('/DocumentRoot\s+(\S+)/', (string)file_get_contents($vhost), $m)) {
            $webroot = $m[1];
        }

        $included = [];
        $skipped  = [];
        foreach (['admin', 'cashdesk', 'customer', 'acs'] as $p) {
            $d = trim((string)($cfg[$p]['domain'] ?? ''));
            if ($d === '') {
                continue;
            }
            if (portal_resolves_here($d)) {
                $included[] = $d;
            } else {
                $skipped[] = $d;
            }
        }

        if (empty($included)) {
            return [
                'ok'  => false,
                'msg' => 'No configured domain currently resolves to this server (' . $ip . '). '
                       . 'Let\'s Encrypt requires each domain to point here and be reachable on port 80. '
                       . 'Skipped: ' . implode(', ', $skipped),
            ];
        }

        // Account email: prefer the system notification address, else derive one.
        $email = '';
        try {
            if (!empty($GLOBALS['conn']) && is_object($GLOBALS['conn'])) {
                $r = $GLOBALS['conn']->query("SELECT config_value FROM system_config WHERE config_key='notify_from_email' LIMIT 1");
                if ($r && $row = $r->fetch_assoc()) {
                    $email = trim((string)$row['config_value']);
                }
            }
        } catch (Throwable $e) { /* ignore */ }
        $unsafe = false;
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $unsafe = true;
            $email  = 'admin@' . (preg_match('/\.([a-z0-9\-]+)$/i', $included[0], $mm) ? $included[0] : 'example.com');
        }

        $req = [
            'email'   => $email,
            'unsafe'  => $unsafe,
            'webroot' => $webroot,
            'domains' => $included,
        ];
        $dir = portal_ssl_dir();
        file_put_contents($dir . '/le_request.json', json_encode($req, JSON_UNESCAPED_SLASHES));

        $script = '/var/www/html/isp-system/deploy/le_install.sh';
        if (!file_exists($script)) {
            return ['ok' => false, 'msg' => 'Let\'s Encrypt install script is missing.'];
        }
        exec('sudo -n ' . escapeshellarg($script) . ' 2>&1', $out, $rc);
        $outStr = implode("\n", $out);
        if ($rc !== 0 || stripos($outStr, 'LE_OK') === false) {
            return ['ok' => false, 'msg' => 'Let\'s Encrypt installation failed: ' . $outStr];
        }

        // Read back the issued certificate details.
        $first = $included[0];

        // IMPORTANT: certbot does NOT always name the live/ directory after the
        // first requested domain. On a fresh install it does, but when we --expand
        // an existing cert, certbot KEEPS THE OLD certificate name — so the real
        // cert can live under a different directory (e.g. the previous first
        // domain). We therefore locate it by scanning each live cert and choosing
        // the one whose CN/SAN actually covers our first requested domain, rather
        // than assuming the path equals /etc/letsencrypt/live/<first>.
        $live = null;
        $baseLive = '/etc/letsencrypt/live';
        if (is_dir($baseLive)) {
            foreach (glob($baseLive . '/*') as $cand) {
                if (!is_dir($cand)) {
                    continue;
                }
                $fc = $cand . '/fullchain.pem';
                if (!is_file($fc)) {
                    continue;
                }
                $p = @openssl_x509_parse(@file_get_contents($fc));
                if (!$p) {
                    continue;
                }
                $names = [strtolower((string)($p['subject']['CN'] ?? ''))];
                if (!empty($p['extensions']['subjectAltName'])) {
                    foreach (preg_split('/,\s*/', (string)$p['extensions']['subjectAltName']) as $s) {
                        $s = trim($s);
                        if (stripos($s, 'DNS:') === 0) {
                            $names[] = strtolower(substr($s, 4));
                        }
                    }
                }
                if (in_array(strtolower($first), $names, true)) {
                    $live = $cand;
                    break;
                }
            }
        }
        if ($live === null) {
            $live = $baseLive . '/' . $first; // legacy fallback (fresh install)
        }

        $cert = $live . '/fullchain.pem';
        $key  = $live . '/privkey.pem';
        $cn = $first; $san = ''; $issued = ''; $expires = '';
        if (file_exists($cert) && ($pem = @file_get_contents($cert)) && ($x = @openssl_x509_parse($pem))) {
            $cn     = $x['subject']['CN'] ?? $first;
            $san    = $x['extensions']['subjectAltName'] ?? implode(', ', $included);
            $dt     = DateTime::createFromFormat('ymdHis\Z', (string)($x['validFrom'] ?? ''));
            $issued = $dt ? $dt->format('Y-m-d H:i:s') : '';
            $dt2    = DateTime::createFromFormat('ymdHis\Z', (string)($x['validTo'] ?? ''));
            $expires= $dt2 ? $dt2->format('Y-m-d H:i:s') : '';
        }

        $cfg['ssl'] = [
            'installed' => true,
            'provider'  => 'letsencrypt',
            'cn'        => $cn,
            'san'       => $san,
            'issued'    => $issued,
            'expires'   => $expires,
            'cert'      => $cert,
            'key'       => $key,
        ];
        portal_persist($cfg);

        $warn = $skipped
            ? ' NOTE: these domains were skipped because their DNS does not point to this server ('
              . implode(', ', $skipped) . '). Fix their DNS and re-run to include them.'
            : '';
        return [
            'ok'  => true,
            'msg' => 'Let\'s Encrypt certificate installed for: ' . implode(', ', $included)
                   . '. HTTPS (port 443) is now active.' . $warn,
        ];
    }

    function portal_apply_ssl(): array
    {
        $script = '/var/www/html/isp-system/deploy/ssl_apply.sh';
        if (!file_exists($script)) {
            return ['ok' => false, 'msg' => 'apply script missing'];
        }
        $cmd = 'sudo -n ' . escapeshellarg($script) . ' 2>&1';
        exec($cmd, $out, $rc);
        $outStr = implode("\n", $out);
        if ($rc === 0 && stripos($outStr, 'APPLIED') !== false) {
            return ['ok' => true, 'msg' => $outStr];
        }
        return ['ok' => false, 'msg' => $outStr ?: 'sudo denied (no NOPASSWD grant)'];
    }
}
