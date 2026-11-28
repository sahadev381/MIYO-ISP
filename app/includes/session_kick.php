<?php
/**
 * session_kick.php — force a PPPoE customer to re-authenticate.
 *
 * Why this exists
 * ---------------
 * FreeRADIUS only evaluates Framed-Pool, Mikrotik-Rate-Limit and Expiration
 * at AUTHENTICATION time. A live session keeps whatever attributes it was
 * given when it came up. After a renewal the expiry moves into the future,
 * but the customer's existing session is still parked on the EXPIRED pool
 * address (10.10.10.x) and still on the old speed until they reconnect on
 * their own — which for an always-on ONT can be days.
 *
 * Dropping the session makes MikroTik re-auth immediately, so the customer
 * lands on the normal pool with the new rate limit.
 *
 * Why the RouterOS API and not RADIUS CoA
 * ---------------------------------------
 * disconnect_user.php sends a RADIUS Disconnect-Request to :3799, but
 * MikroTik's CoA/Disconnect listener is disabled by default
 * (/radius incoming set accept=yes), so that request is silently dropped.
 * /ppp/active/remove over the API is what actually works on this NAS.
 *
 * Safe by design: never throws, returns 0 when the customer is offline,
 * when the NAS is unknown, or when the API is unreachable. A failed kick
 * must never break a renewal that already took the customer's money.
 */

if (!function_exists('pppoe_kick')) {

    /**
     * @param mysqli      $conn
     * @param string      $username  customer username (raw, escaped inside)
     * @param string|null $detail    human-readable outcome, for logging
     * @return int  number of PPPoE sessions terminated
     */
    function pppoe_kick(mysqli $conn, string $username, ?string &$detail = null): int
    {
        $detail   = '';
        $username = trim($username);
        if ($username === '') { $detail = 'empty username'; return 0; }

        $u_s = $conn->real_escape_string($username);

        /* Which NAS is the live session on? radacct is authoritative. */
        $ar = $conn->query("SELECT nasipaddress FROM radacct
                            WHERE username='$u_s' AND acctstoptime IS NULL
                            ORDER BY radacctid DESC LIMIT 1");
        if (!$ar || $ar->num_rows === 0) {
            $detail = 'offline — no live session';
            return 0;
        }
        $nasIp = (string)$ar->fetch_assoc()['nasipaddress'];
        $n_s   = $conn->real_escape_string($nasIp);

        $nr = $conn->query("SELECT * FROM nas
                            WHERE (ip_address='$n_s' OR nasname='$n_s') AND status=1
                            LIMIT 1");
        if (!$nr || $nr->num_rows === 0) {
            $detail = "NAS $nasIp is not configured";
            return 0;
        }
        $nas = $nr->fetch_assoc();

        try {
            require_once __DIR__ . '/../api/routeros_api.class.php';

            $API = new RouterosAPI();
            $API->port = (int)($nas['api_port'] ?: 8728);

            if (!$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) {
                $detail = 'RouterOS API connect failed';
                return 0;
            }

            $kicked = 0;
            $active = $API->comm('/ppp/active/print', ['?name' => $username]);
            foreach ($active as $s) {
                if (empty($s['.id'])) continue;
                $API->comm('/ppp/active/remove', ['.id' => $s['.id']]);
                $kicked++;
            }
            $API->disconnect();

            $detail = $kicked
                ? "kicked $kicked session(s) on $nasIp"
                : "no PPPoE session on $nasIp";
            return $kicked;

        } catch (\Throwable $e) {
            $detail = 'error: ' . $e->getMessage();
            return 0;
        }
    }

    /**
     * Terminate many PPPoE sessions at once.
     *
     * Calls pppoe_kick() in a loop would open one RouterOS API connection per
     * customer. For a bulk edit touching hundreds of customers that is slow and
     * hammers the NAS. This resolves each live session's NAS from radacct,
     * groups by NAS, then connects once per NAS and reads /ppp/active a single
     * time, removing only the sessions in our set.
     *
     * @param mysqli  $conn
     * @param string[] $usernames
     * @param int     $cap  never remove more than this many sessions
     * @return array{kicked:int, offline:int, capped:bool, errors:string[]}
     */
    function pppoe_kick_batch(mysqli $conn, array $usernames, int $cap = 500): array
    {
        $out = ['kicked' => 0, 'offline' => 0, 'capped' => false, 'errors' => []];

        $clean = [];
        foreach ($usernames as $u) {
            $u = trim((string)$u);
            if ($u !== '') $clean[$u] = true;
        }
        $clean = array_keys($clean);
        if (!$clean) return $out;

        /* Live sessions only, grouped by the NAS they are on. */
        $byNas = [];
        foreach (array_chunk($clean, 500) as $chunk) {
            $in = implode(',', array_map(
                fn($u) => "'" . $conn->real_escape_string($u) . "'",
                $chunk
            ));
            $r = $conn->query("SELECT DISTINCT username, nasipaddress FROM radacct
                               WHERE acctstoptime IS NULL AND username IN ($in)");
            if (!$r) { $out['errors'][] = 'radacct: ' . $conn->error; continue; }
            while ($x = $r->fetch_assoc())
                $byNas[(string)$x['nasipaddress']][strtolower($x['username'])] = true;
        }

        $online = array_sum(array_map('count', $byNas));
        $out['offline'] = count($clean) - $online;
        if ($online === 0) return $out;

        require_once __DIR__ . '/../api/routeros_api.class.php';

        foreach ($byNas as $nasIp => $names) {
            $n_s = $conn->real_escape_string($nasIp);
            $nr  = $conn->query("SELECT * FROM nas
                                 WHERE (ip_address='$n_s' OR nasname='$n_s') AND status=1 LIMIT 1");
            if (!$nr || !$nr->num_rows) {
                $out['errors'][] = "NAS $nasIp is not configured";
                continue;
            }
            $nas = $nr->fetch_assoc();

            try {
                $API = new RouterosAPI();
                $API->port = (int)($nas['api_port'] ?: 8728);
                if (!$API->connect($nas['ip_address'], $nas['api_user'], $nas['api_pass'])) {
                    $out['errors'][] = "RouterOS API connect failed on $nasIp";
                    continue;
                }

                /* One read of the whole active table, then match locally. */
                $active = $API->comm('/ppp/active/print');
                $stop   = false;
                foreach ($active as $s) {
                    if (empty($s['.id']) || empty($s['name'])) continue;
                    if (!isset($names[strtolower($s['name'])])) continue;
                    if ($out['kicked'] >= $cap) { $out['capped'] = true; $stop = true; break; }
                    $API->comm('/ppp/active/remove', ['.id' => $s['.id']]);
                    $out['kicked']++;
                }
                $API->disconnect();
                if ($stop) break;

            } catch (\Throwable $e) {
                $out['errors'][] = "NAS $nasIp: " . $e->getMessage();
            }
        }

        return $out;
    }
}
