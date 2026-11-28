<?php
/**
 * deploy/payment_api_keys_test.php
 * ----------------------------------------------------------------------------
 * CLI decision-table + end-to-end test for the Payment API Keys feature.
 * Run as www-data:  sudo -u www-data php deploy/payment_api_keys_test.php
 *
 * It uses the LIVE database but creates one clearly-named throwaway customer
 * and removes every row it creates in a finally block. The existing
 * system_config `payment_api_keys` blob (if any) is saved byte-for-byte and
 * restored at the end. No gateway network calls are made: pg_http_get/post
 * are stubbed below BEFORE the helpers are loaded.
 * ----------------------------------------------------------------------------
 */

/* ── Network stubs (must be declared before payment_verify.php) ─────────── */
$GLOBALS['PG_TEST_HTTP'] = ['get' => null, 'post' => null, 'calls' => []];

function pg_http_get(string $url): array
{
    $GLOBALS['PG_TEST_HTTP']['calls'][] = ['get', $url];
    $r = $GLOBALS['PG_TEST_HTTP']['get'];
    return is_array($r) ? $r : ['ok' => false, 'body' => '', 'error' => 'stub not set'];
}
function pg_http_post(string $url, array $fields, array $headers = [], bool $json = false): array
{
    $GLOBALS['PG_TEST_HTTP']['calls'][] = ['post', $url, $fields, $headers];
    $r = $GLOBALS['PG_TEST_HTTP']['post'];
    return is_array($r) ? $r : ['ok' => false, 'body' => '', 'error' => 'stub not set'];
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/payment_gateways.php';
require_once __DIR__ . '/../includes/payment_renewal.php';
require_once __DIR__ . '/../includes/payment_verify.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond, string $detail = ''): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  PASS  $name\n"; }
    else       { $FAIL++; echo "  FAIL  $name" . ($detail !== '' ? "  — $detail" : '') . "\n"; }
}

$testUser  = 'pgtest_' . strtolower(bin2hex(random_bytes(4)));
$origBlob  = null;
$hadBlob   = false;
$cleanup   = [];

/* Save the real configuration blob before touching anything. */
$r = $conn->query("SELECT config_value FROM system_config WHERE config_key='payment_api_keys' LIMIT 1");
if ($r && $r->num_rows) { $origBlob = $r->fetch_assoc()['config_value']; $hadBlob = true; }

try {
    echo "\n=== 1. Encrypted blob (AES-256-CBC + HMAC-SHA256) ===\n";
    $sample = ['gateways' => ['esewa' => ['values' => ['secret_key' => 's3cr3t-••-value']]]];
    $blob = pg_encrypt($sample);
    t('blob has PG1: prefix', strncmp($blob, 'PG1:', 4) === 0);
    t('round-trip decodes', pg_decrypt($blob) === $sample);
    t('secret not visible in blob', strpos($blob, 's3cr3t') === false);
    $tampered = substr($blob, 0, -6) . 'AAAAAA';
    t('tampered blob rejected', pg_decrypt($tampered) === null);
    t('garbage rejected', pg_decrypt('PG1:not-base64!!') === null);
    t('wrong prefix rejected', pg_decrypt('XX:' . base64_encode('x')) === null);
    t('two encryptions differ (random IV)', pg_encrypt($sample) !== pg_encrypt($sample));
    t('mask keeps last 4 only', pg_mask('abcdef1234') === '••••••••1234');

    echo "\n=== 2. Registry + defaults ===\n";
    $reg = pg_registry();
    t('6 gateways registered', count($reg) === 6, (string)count($reg));
    t('esewa + khalti have checkout adapters', !empty($reg['esewa']['adapter']) && !empty($reg['khalti']['adapter']));
    t('other gateways are keys-only', empty($reg['fonepay']['adapter']) && empty($reg['connectips']['adapter']));
    t('defaults are all disabled', count(array_filter(pg_defaults(), fn($g) => $g['enabled'])) === 0);
    t('sandbox is the default environment', pg_defaults()['esewa']['environment'] === 'sandbox');

    echo "\n=== 3. Save / load / readiness (real DB) ===\n";
    $conn->query("DELETE FROM system_config WHERE config_key='payment_api_keys'");
    t('empty store -> no active gateways', pg_active($conn) === []);
    t('disabled -> pg_ready false', pg_ready($conn, 'esewa') === false);

    $saved = pg_save($conn, 'esewa', [
        'enabled' => 1, 'environment' => 'sandbox',
        'merchant_code' => 'EPAYTEST', 'secret_key' => 'test-esewa-secret',
        'api_version' => 'v2',
    ], 'cli-test');
    t('pg_save ok', $saved['ok'], $saved['msg']);
    $cfg = pg_credentials($conn, 'esewa');
    t('merchant code resolved', ($cfg['values']['merchant_code'] ?? '') === 'EPAYTEST');
    t('secret key resolved', ($cfg['values']['secret_key'] ?? '') === 'test-esewa-secret');
    t('environment sandbox', $cfg['environment'] === 'sandbox');
    t('pg_ready true when complete', pg_ready($conn, 'esewa') === true);
    t('pg_active includes esewa', isset(pg_active($conn)['esewa']));
    t('pg_status says Sandbox', pg_status($conn, 'esewa')['label'] === 'Sandbox');
    t('incomplete gateway excluded', !isset(pg_active($conn)['khalti']));

    /* Blank secret input must keep the stored value (write-only fields). */
    $r2 = pg_save($conn, 'esewa', ['enabled' => 1, 'environment' => 'live', 'secret_key' => ''], 'cli-test');
    t('blank secret keeps stored value',
        $r2['ok'] && pg_credentials($conn, 'esewa')['values']['secret_key'] === 'test-esewa-secret');
    t('environment switched to live', pg_status($conn, 'esewa')['label'] === 'Live');
    $r3 = pg_save($conn, 'esewa', ['enabled' => 0], 'cli-test');
    t('disable works', $r3['ok'] && pg_ready($conn, 'esewa') === false);
    $r4 = pg_clear($conn, 'esewa', 'cli-test');
    t('pg_clear removes credentials',
        $r4['ok'] && pg_credentials($conn, 'esewa')['values']['secret_key'] === '');
    t('pg_validate reports missing fields', count(pg_validate($conn, 'esewa')['issues']) > 0);

    echo "\n=== 4. eSewa signature verification ===\n";
    $secret = 'test-esewa-secret';
    $signable = [
        'transaction_code' => 'TX-1', 'status' => 'COMPLETE',
        'total_amount' => '1150.00', 'transaction_uuid' => 'REN-20261106-AAAAAAAAAAAA',
        'product_code' => 'EPAYTEST',
    ];
    $names = implode(',', array_keys($signable)) . ',signed_field_names,signature';
    $msg = [];
    foreach ($signable as $k => $v) $msg[] = "$k=$v";
    $signed = $signable + [
        'signed_field_names' => $names,
        'signature' => base64_encode(hash_hmac('sha256', implode(',', $msg), $secret, true)),
    ];
    t('valid signature accepted', pg_verify_signature($signed, $secret));
    $badSig = $signed; $badSig['signature'] = base64_encode('nope');
    t('bad signature rejected', !pg_verify_signature($badSig, $secret));
    $wrongKey = $signed;
    t('wrong secret rejected', !pg_verify_signature($wrongKey, 'other-secret'));
    $tamperedAmt = $signed; $tamperedAmt['total_amount'] = '1.00';
    t('tampered amount rejected', !pg_verify_signature($tamperedAmt, $secret));
    t('missing signature rejected', !pg_verify_signature(['signed_field_names' => 'x'], $secret));

    echo "\n=== 5. Quote (server-side price + expiry) ===\n";
    /* Throwaway customer uses an existing priced plan. */
    $plan = $conn->query("SELECT id, price_1m, validity, speed FROM plans WHERE price_1m > 0 ORDER BY id LIMIT 1")->fetch_assoc();
    t('found a priced plan', (bool)$plan);
    $planId = (int)$plan['id'];
    $ins = $conn->prepare("INSERT INTO customers (username, plan_id, expiry, status, branch_id, grace_used, grace_days_given)
                           VALUES (?, ?, DATE_ADD(CURDATE(), INTERVAL 5 DAY), 'active', 1, 0, 0)");
    $ins->bind_param('si', $testUser, $planId);
    $ins->execute(); $ins->close();
    $cleanup[] = 'customer';

    $q1 = pg_quote($conn, $testUser, 1);
    t('quote ok', $q1['ok'], $q1['error'] ?? '');
    t('amount equals plan price_1m', abs($q1['amount'] - (float)$plan['price_1m']) < 0.01,
        (string)$q1['amount'] . ' vs ' . $plan['price_1m']);
    t('new expiry is in the future', $q1['new_expiry'] > date('Y-m-d'));
    t('12-month quote costs more than 1 month', pg_quote($conn, $testUser, 12)['amount'] > $q1['amount']);
    t('0 months rejected', !pg_quote($conn, $testUser, 0)['ok']);
    t('37 months rejected', !pg_quote($conn, $testUser, 37)['ok']);
    t('unknown user rejected', !pg_quote($conn, 'no_such_user_zzz', 1)['ok']);

    /* Grace days must not be counted twice. */
    $conn->query("UPDATE customers SET grace_days_given=3 WHERE username='$testUser'");
    $qg = pg_quote($conn, $testUser, 1);
    t('grace days subtracted from base', $qg['new_expiry'] < $q1['new_expiry'],
        $qg['new_expiry'] . ' vs ' . $q1['new_expiry']);
    $conn->query("UPDATE customers SET grace_days_given=0 WHERE username='$testUser'");

    echo "\n=== 6. Order creation + verified completion (eSewa v2) ===\n";
    pg_save($conn, 'esewa', [
        'enabled' => 1, 'environment' => 'sandbox',
        'merchant_code' => 'EPAYTEST', 'secret_key' => $secret, 'api_version' => 'v2',
    ], 'cli-test');

    $order = pg_order_create($conn, $testUser, 1, 'esewa');
    t('order created', $order['ok'], $order['error'] ?? '');
    $ref = $order['ref'] ?? '';
    t('reference format REN-YYYYMMDD-HEX12', (bool)preg_match('/^REN-\d{8}-[A-F0-9]{12}$/', $ref), $ref);
    $cleanup[] = 'orders';
    $got = pg_order_get($conn, $ref);
    t('order is pending', ($got['status'] ?? '') === 'pending');
    t('invoice is unpaid', ($got['invoice']['status'] ?? '') === 'unpaid');
    t('amount locked at creation', abs((float)$got['amount'] - $q1['amount']) < 0.01);

    /** Build a signed eSewa v2 callback for a given reference/amount. */
    $mkEsewa = function (string $ref2, string $amt, string $code = 'EPAYTEST', string $sigSecret = null) use ($secret): array {
        $d = [
            'transaction_code' => 'ESEWA-TXN-TEST', 'status' => 'COMPLETE',
            'total_amount' => $amt, 'transaction_uuid' => $ref2, 'product_code' => $code,
        ];
        $names = implode(',', array_keys($d)) . ',signed_field_names,signature';
        $parts = []; foreach ($d as $k => $v) $parts[] = "$k=$v";
        $d['signed_field_names'] = $names;
        $d['signature'] = base64_encode(hash_hmac('sha256', implode(',', $parts), $sigSecret ?? $secret, true));
        return ['gateway' => 'esewa', 'ref' => $ref2, 'data' => base64_encode(json_encode($d))];
    };
    $amtStr = number_format((float)$got['amount'], 2, '.', '');

    /* Negative decision table — NONE of these may credit the account. */
    $GLOBALS['PG_TEST_HTTP']['get'] = ['ok' => true, 'body' => json_encode(['status' => 'COMPLETE']), 'error' => ''];
    t('invalid reference rejected', !pg_verify_callback($conn, 'esewa', 'BAD-REF', [])['ok']);
    t('amount mismatch rejected', !pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, '1.00'))['ok']);
    t('merchant mismatch rejected', !pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, $amtStr, 'OTHER'))['ok']);
    t('bad gateway signature rejected',
        !pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, $amtStr, 'EPAYTEST', 'wrong-key'))['ok']);
    t('gateway server rejection blocks', (function () use ($conn, $ref, $mkEsewa, $amtStr) {
        $GLOBALS['PG_TEST_HTTP']['get'] = ['ok' => false, 'body' => '', 'error' => 'timeout'];
        $r = pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, $amtStr));
        return !$r['ok'];
    })());
    t('gateway COMPLETE missing blocks', (function () use ($conn, $ref, $mkEsewa, $amtStr) {
        $GLOBALS['PG_TEST_HTTP']['get'] = ['ok' => true, 'body' => json_encode(['status' => 'PENDING']), 'error' => ''];
        return !pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, $amtStr))['ok'];
    })());
    t('still pending after 6 rejected callbacks', pg_order_get($conn, $ref)['status'] === 'pending');

    /* Positive path. */
    $GLOBALS['PG_TEST_HTTP']['get'] = ['ok' => true, 'body' => json_encode(['status' => 'COMPLETE', 'transaction_code' => 'ESEWA-TXN-TEST']), 'error' => ''];
    $before = $conn->query("SELECT expiry FROM customers WHERE username='$testUser'")->fetch_assoc()['expiry'];
    $done = pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, $amtStr));
    t('verified callback succeeds', !empty($done['ok']), $done['message'] ?? '');
    $after = $conn->query("SELECT expiry FROM customers WHERE username='$testUser'")->fetch_assoc()['expiry'];
    t('customer expiry extended', $after > $before, "$before -> $after");
    t('new expiry equals the quoted invoice expiry', $after === (string)$done['new_expiry']);
    t('order marked paid', pg_order_get($conn, $ref)['status'] === 'paid');
    $invPaid = $conn->query("SELECT COUNT(*) c FROM invoices WHERE txn_id='ESEWA-TXN-TEST' AND status='paid'")->fetch_assoc()['c'];
    t('invoice marked paid with gateway txn', (int)$invPaid === 1);
    $rad = $conn->query("SELECT COUNT(*) c FROM radcheck WHERE username='$testUser' AND attribute='Expiration'")->fetch_assoc()['c'];
    t('RADIUS Expiration written', (int)$rad === 1);
    $cleanup[] = 'radius';
    $rech = $conn->query("SELECT COUNT(*) c FROM recharge WHERE username='$testUser'")->fetch_assoc()['c'];
    t('recharge ledger written', (int)$rech === 1);
    $plog = $conn->query("SELECT COUNT(*) c FROM payments_log WHERE username='$testUser'")->fetch_assoc()['c'];
    t('payments_log written', (int)$plog === 1);

    $dup = pg_verify_callback($conn, 'esewa', $ref, $mkEsewa($ref, $amtStr));
    t('duplicate callback is a no-op', !empty($dup['ok']) && !empty($dup['duplicate']));
    $after2 = $conn->query("SELECT expiry FROM customers WHERE username='$testUser'")->fetch_assoc()['expiry'];
    t('duplicate did not extend twice', $after2 === $after);
    t('duplicate did not add a second recharge',
        (int)$conn->query("SELECT COUNT(*) c FROM recharge WHERE username='$testUser'")->fetch_assoc()['c'] === 1);

    echo "\n=== 7. Disabled / unknown gateway safety ===\n";
    pg_save($conn, 'esewa', ['enabled' => 0], 'cli-test');
    $ref2 = pg_order_create($conn, $testUser, 1, 'esewa')['ref'] ?? '';
    t('disabled gateway blocks verification',
        !pg_verify_callback($conn, 'esewa', $ref2, $mkEsewa($ref2, $amtStr))['ok']);
    pg_save($conn, 'esewa', ['enabled' => 1], 'cli-test');
    t('fonepay has no verification adapter',
        strpos(pg_gateway_confirm('fonepay', 'X', 1.0, [], [])['error'], 'No verification adapter') !== false);

    echo "\n=== 8. Khalti verification ===\n";
    pg_save($conn, 'khalti', [
        'enabled' => 1, 'environment' => 'sandbox',
        'public_key' => 'test_public_key', 'secret_key' => 'test_khalti_secret',
    ], 'cli-test');
    $kcfg = pg_credentials($conn, 'khalti');
    t('khalti uses sandbox verify URL', strpos($kcfg['status'], 'dev.khalti.com') !== false);
    $paisa = (int)round($q1['amount'] * 100);
    $GLOBALS['PG_TEST_HTTP']['post'] = ['ok' => true, 'body' => json_encode(['idx' => 'KH-TEST-IDX', 'amount' => $paisa]), 'error' => ''];
    t('khalti confirms valid token', pg_gateway_confirm('khalti', 'X', $q1['amount'], $kcfg,
        ['token' => 'tok', 'amount' => $paisa])['ok']);
    t('khalti rejects wrong amount', !pg_gateway_confirm('khalti', 'X', $q1['amount'], $kcfg,
        ['token' => 'tok', 'amount' => 100])['ok']);
    t('khalti rejects mismatched ref', !pg_gateway_confirm('khalti', 'X', $q1['amount'], $kcfg,
        ['token' => 'tok', 'amount' => $paisa, 'ref' => 'OTHER'])['ok']);
    t('khalti rejects missing idx', (function () use ($kcfg, $q1, $paisa) {
        $GLOBALS['PG_TEST_HTTP']['post'] = ['ok' => true, 'body' => '{}', 'error' => ''];
        return !pg_gateway_confirm('khalti', 'X', $q1['amount'], $kcfg,
            ['token' => 'tok', 'amount' => $paisa])['ok'];
    })());
    $calls = $GLOBALS['PG_TEST_HTTP']['calls'];
    $authOk = false;
    foreach ($calls as $c) {
        if ($c[0] === 'post' && is_array($c[3] ?? null)) {
            foreach ($c[3] as $h) if (strpos($h, 'Authorization: Key test_khalti_secret') === 0) $authOk = true;
        }
    }
    t('secret sent as Authorization header', $authOk);

    echo "\n=== 9. Legacy wallet order (WAL-) ===\n";
    /* Reuse the same verification helper with a WAL reference. */
    $walCfg = pg_credentials($conn, 'esewa');
    $walRef = 'WAL-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(6)));
    t('wallet ref format', (bool)preg_match('/^WAL-\d{8}-[A-F0-9]{12}$/', $walRef));
    t('gateway confirm works with WAL ref',
        pg_gateway_confirm('esewa', $walRef, $q1['amount'], $walCfg, $mkEsewa($walRef, $amtStr))['ok']);

    echo "\n=== 10. eSewa Token feature removed (regression guard) ===\n";
    $u = pg_callback_urls();
    t('esewa_token is not registered', !isset(pg_registry()['esewa_token']));
    t('pg_token_ready() no longer exists', !function_exists('pg_token_ready'));
    t('no token callback URLs', !isset($u['token_base']) && !isset($u['token_access_rest']));
    t('redirect callbacks are still exposed',
        isset($u['renew_success']) && isset($u['renew_failure']) && isset($u['khalti_verify']));
    t('token helper removed', !file_exists(__DIR__ . '/../includes/payment_token.php'));
    t('token endpoint directory removed', !is_dir(__DIR__ . '/../payment/token'));
    t('customer token page removed', !file_exists(__DIR__ . '/../customer/payment_token.php'));
    t('token migration removed', !file_exists(__DIR__ . '/migrate_esewa_token.php'));

} catch (Throwable $e) {
    $FAIL++;
    echo "  FAIL  UNCAUGHT EXCEPTION — " . get_class($e) . ': ' . $e->getMessage()
       . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    echo "\n=== Cleanup ===\n";
    try {
        foreach (["DELETE FROM wallet_transactions WHERE username='$testUser'",
                  "DELETE FROM invoices WHERE username='$testUser'",
                  "DELETE FROM recharge WHERE username='$testUser'",
                  "DELETE FROM payments_log WHERE username='$testUser'",
                  "DELETE FROM radcheck WHERE username='$testUser'",
                  "DELETE FROM radreply WHERE username='$testUser'",
                  "DELETE FROM customers WHERE username='$testUser'"] as $sql) {
            $conn->query($sql);
        }
        if ($hadBlob && $origBlob !== null) {
            $s = $conn->prepare("UPDATE system_config SET config_value=? WHERE config_key='payment_api_keys'");
            $s->bind_param('s', $origBlob); $s->execute(); $s->close();
        } else {
            $conn->query("DELETE FROM system_config WHERE config_key='payment_api_keys'");
        }
        echo "  Removed test customer '$testUser' and all related rows; restored payment_api_keys blob.\n";
    } catch (Throwable $e) {
        echo "  WARNING cleanup failed: " . $e->getMessage() . "\n";
    }
}

echo "\n========================================\n";
echo "  $PASS passed, $FAIL failed\n";
echo "========================================\n";
exit($FAIL > 0 ? 1 : 0);
