<?php
/**
 * payment/_common.php — shared bootstrap for the legacy WALLET top-up
 * endpoints. The renewal form uses renew_pay.php / renew_verify.php; these
 * helpers keep the older entry points safe and connected to the same stored
 * API keys (Settings -> Payment API Keys) instead of hardcoded placeholders.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_verify.php';

if (!function_exists('pg_legacy_page')) {

    function pg_legacy_page(string $title, string $body): void
    {
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
           . '<meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<title>' . htmlspecialchars($title) . '</title>'
           . '<link rel="stylesheet" href="/isp-system/assets/css/theme.css">'
           . '<style>body{font-family:Inter,system-ui,sans-serif;background:#f3f6fa;color:#16233a;'
           . 'margin:0;padding:44px 16px}.pg-box{max-width:520px;margin:0 auto;background:#fff;'
           . 'border:1px solid #dce3ec;border-radius:14px;padding:28px}h1{font-size:19px;margin:0 0 10px}'
           . 'p{font-size:13.5px;line-height:1.6;color:#48586e}a{color:#1e4e8c;font-weight:700}</style>'
           . '</head><body><div class="pg-box"><h1>' . htmlspecialchars($title) . '</h1>'
           . $body . '</div></body></html>';
    }

    /** Die with a useful message instead of posting to a placeholder key. */
    function pg_require_gateway($conn, string $gateway): array
    {
        if (!pg_ready($conn, $gateway)) {
            http_response_code(503);
            pg_legacy_page('Online payment is not configured',
                '<p>This payment gateway has not been set up yet. A super administrator must '
                . 'add its API keys under <strong>Settings &rarr; Payment API Keys</strong>.</p>'
                . '<p><a href="/isp-system/api_keys.php">Open Payment API Keys</a></p>');
            exit;
        }
        return pg_credentials($conn, $gateway);
    }

    /** Resolve the signed-in account from a customer OR admin session. */
    function pg_legacy_username($conn): string
    {
        if (!empty($_SESSION['customer_id'])) {
            $s = $conn->prepare("SELECT username FROM customers WHERE id=? LIMIT 1");
            if ($s) {
                $cid = (int)$_SESSION['customer_id'];
                $s->bind_param('i', $cid);
                if ($s->execute()) {
                    $r = $s->get_result()->fetch_assoc();
                    $s->close();
                    return (string)($r['username'] ?? '');
                }
                $s->close();
            }
            return '';
        }
        return (string)($_SESSION['username'] ?? '');
    }

    /** A unique wallet-top-up reference. */
    function pg_legacy_ref(): string
    {
        return 'WAL-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
    }

    /** Create a pending wallet top-up row. Returns the reference or ''. */
    function pg_legacy_order($conn, string $username, float $amount, string $gateway): string
    {
        $ref = pg_legacy_ref();
        $t = $conn->prepare(
            "INSERT INTO wallet_transactions (username, amount, gateway, status, txn_id, created_at)
             VALUES (?, ?, ?, 'pending', ?, NOW())"
        );
        if (!$t) return '';
        $t->bind_param('sds', $username, $amount, $gateway, $ref);
        $ok = $t->execute();
        $t->close();
        return $ok ? $ref : '';
    }

    /**
     * Verify a WAL-... top-up with the gateway and credit the wallet.
     * Idempotent: a second callback reports 'duplicate' and credits nothing.
     * The network check happens BEFORE the write transaction so the row lock
     * is never held during an HTTP round-trip.
     */
    function pg_legacy_complete($conn, string $gateway, string $ref, array $req): array
    {
        $bad = static fn(string $m): array => ['ok' => false, 'duplicate' => false, 'message' => $m];
        $ref = trim($ref);
        if (!preg_match('/^WAL-\d{8}-[A-F0-9]{12}$/', $ref)) return $bad('Invalid payment reference.');

        $s = $conn->prepare(
            "SELECT id, username, amount, gateway, status
               FROM wallet_transactions WHERE txn_id = ? LIMIT 1"
        );
        if (!$s) return $bad('Payment reference not found.');
        $s->bind_param('s', $ref);
        if (!$s->execute()) { $s->close(); return $bad('Payment reference not found.'); }
        $order = $s->get_result()->fetch_assoc();
        $s->close();
        if (!$order) return $bad('Payment reference not found.');
        if ($order['status'] === 'paid') {
            return ['ok' => true, 'duplicate' => true, 'message' => 'This payment was already credited.', 'amount' => (float)$order['amount']];
        }
        if ($order['status'] !== 'pending') return $bad('This payment was cancelled or failed.');

        $gateway = (string)$order['gateway'];
        if (!pg_ready($conn, $gateway)) return $bad('This payment gateway is not enabled.');

        $cfg      = pg_credentials($conn, $gateway);
        $amount   = (float)$order['amount'];
        $confirmed = pg_gateway_confirm($gateway, $ref, $amount, $cfg, $req);
        if (!$confirmed['ok']) return $bad($confirmed['error']);

        try {
            $conn->begin_transaction();

            $lock = $conn->prepare(
                "SELECT id, status FROM wallet_transactions WHERE txn_id = ? LIMIT 1 FOR UPDATE"
            );
            if (!$lock) throw new RuntimeException('lock failed');
            $lock->bind_param('s', $ref);
            $lock->execute();
            $row = $lock->get_result()->fetch_assoc();
            $lock->close();
            if (!$row || $row['status'] !== 'pending') {
                $conn->commit();
                return ['ok' => true, 'duplicate' => true, 'message' => 'This payment was already credited.', 'amount' => $amount];
            }

            $w = $conn->prepare("UPDATE customers SET wallet = wallet + ? WHERE username = ?");
            if (!$w) throw new RuntimeException('wallet update failed');
            $username = (string)$order['username'];
            $w->bind_param('ds', $amount, $username);
            $w->execute();
            $w->close();

            $u = $conn->prepare("UPDATE wallet_transactions SET status='paid' WHERE id=? AND status='pending'");
            if (!$u) throw new RuntimeException('ledger update failed');
            $id = (int)$order['id'];
            $u->bind_param('i', $id);
            $u->execute();
            $u->close();

            $conn->commit();
            return ['ok' => true, 'duplicate' => false, 'message' => 'Wallet credited successfully.', 'amount' => $amount];
        } catch (Throwable $e) {
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            error_log('payment/_common: credit failed — ' . $e->getMessage());
            return $bad('Could not credit the wallet. Please contact support with reference ' . $ref . '.');
        }
    }

    /** Mark a cancelled/failed wallet order as failed. */
    function pg_legacy_fail($conn, string $ref): void
    {
        if (!preg_match('/^WAL-\d{8}-[A-F0-9]{12}$/', $ref)) return;
        $s = $conn->prepare("UPDATE wallet_transactions SET status='failed' WHERE txn_id=? AND status='pending'");
        if ($s) { $s->bind_param('s', $ref); $s->execute(); $s->close(); }
    }

    /** Recover the order reference from a gateway callback. */
    function pg_legacy_ref_from(array $req, string $gateway): string
    {
        if (isset($req['ref']) && $req['ref'] !== '') return (string)$req['ref'];
        if (!empty($req['data'])) {
            $dec = json_decode((string)base64_decode((string)$req['data'], true), true);
            if (is_array($dec) && !empty($dec['transaction_uuid'])) return (string)$dec['transaction_uuid'];
        }
        foreach (['pid', 'oid', 'txn_id'] as $k) {
            if (!empty($req[$k])) return (string)$req[$k];
        }
        return '';
    }

    /** Render a consistent success / failure result page. */
    function pg_legacy_result(array $r, string $back): void
    {
        $ok  = !empty($r['ok']);
        $msg = (string)($r['message'] ?? 'Payment could not be verified.');
        $body = '<p>' . htmlspecialchars($msg) . '</p>';
        if ($ok && !empty($r['amount'])) {
            $body .= '<p><strong>Rs ' . htmlspecialchars(number_format((float)$r['amount'], 2))
                   . '</strong> has been credited to your wallet.</p>';
        }
        $body .= '<p><a href="' . htmlspecialchars($back, ENT_QUOTES) . '">Return to my account</a></p>';
        pg_legacy_page($ok ? 'Payment successful' : 'Payment not completed', $body);
    }
}
