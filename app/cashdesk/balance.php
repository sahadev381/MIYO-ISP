<?php
require 'config.php';
requireAuth();

/* ── Superadmin only — verified against the DB, not just the session ── */
$st = $conn->prepare("SELECT id, role FROM admins WHERE username=? LIMIT 1");
$st->bind_param('s', $_SESSION['admin']); $st->execute();
$me = $st->get_result()->fetch_assoc();
if (!$me || $me['role'] !== 'superadmin') { http_response_code(403); die('Superadmin only.'); }

if (empty($_SESSION['bal_tok'])) $_SESSION['bal_tok'] = bin2hex(random_bytes(16));
$flash = $_SESSION['bal_flash'] ?? null; unset($_SESSION['bal_flash']);

/* ── Handle credit (deposit / cashback) ── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($_SESSION['bal_tok'], (string)($_POST['tok'] ?? '')))
            throw new Exception('Form expired or already submitted. Please check the history below.');

        $aid    = (int)($_POST['admin_id'] ?? 0);
        $type   = ($_POST['type'] ?? '') === 'cashback' ? 'cashback' : 'deposit';
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $note   = mb_substr(trim($_POST['note'] ?? ''), 0, 255);
        if ($aid < 1)                          throw new Exception('Select an admin.');
        if ($amount <= 0 || $amount > 1000000) throw new Exception('Amount must be between 0.01 and 1,000,000.');

        /* Optional cashback bonus on a deposit */
        $bonus = 0.0; $cbMode = $_POST['cb_mode'] ?? 'none'; $cbVal = (float)($_POST['cb_value'] ?? 0);
        if ($type === 'deposit' && in_array($cbMode, ['fixed','percent'], true) && $cbVal > 0) {
            if ($cbMode === 'percent') {
                if ($cbVal > 50) throw new Exception('Cashback percent cannot exceed 50%.');
                $bonus = round($amount * $cbVal / 100, 2);
            } else {
                if ($cbVal > $amount) throw new Exception('Fixed cashback cannot exceed the deposit amount.');
                $bonus = round($cbVal, 2);
            }
        }

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn->begin_transaction();
        try {
            /* Lock the row so a concurrent renewal can't interleave */
            $q = $conn->prepare("SELECT id, username, balance FROM admins WHERE id=? FOR UPDATE");
            $q->bind_param('i', $aid); $q->execute();
            $adm = $q->get_result()->fetch_assoc();
            if (!$adm) throw new Exception('Admin not found.');

            $by  = $_SESSION['admin'];
            $bal = (float)$adm['balance'];
            $ins = $conn->prepare("INSERT INTO admin_balance_log
                (admin_id, admin_username, type, amount, balance_before, balance_after, note, created_by)
                VALUES (?,?,?,?,?,?,?,?)");
            $up  = $conn->prepare("UPDATE admins SET balance = balance + ? WHERE id=?");

            $apply = function (string $t, float $amt, string $n) use (&$bal, $adm, $ins, $up, $by) {
                $before = $bal; $bal = round($bal + $amt, 2);
                $up->bind_param('di', $amt, $adm['id']); $up->execute();
                $u = $adm['username'];
                $ins->bind_param('issddsss', $adm['id'], $u, $t, $amt, $before, $bal, $n, $by);
                $ins->execute();
            };

            $apply($type, $amount, $note);
            if ($bonus > 0) $apply('cashback', $bonus,
                'Bonus on deposit' . ($cbMode === 'percent' ? " ({$cbVal}%)" : '') . ($note ? " — $note" : ''));

            $conn->commit();
        } catch (Throwable $e) { $conn->rollback(); throw $e; }

        $_SESSION['bal_tok']   = bin2hex(random_bytes(16));   /* one-time token: blocks double-submit */
        $_SESSION['bal_flash'] = ['ok', ucfirst($type) . ' of Rs ' . number_format($amount, 2)
            . ($bonus > 0 ? ' + cashback Rs ' . number_format($bonus, 2) : '')
            . ' credited to ' . $adm['username'] . '. New balance: Rs ' . number_format($bal, 2)];
    } catch (Throwable $e) {
        $_SESSION['bal_flash'] = ['err', $e->getMessage()];
    }
    header('Location: balance.php' . (!empty($_POST['admin_id']) ? '?admin=' . (int)$_POST['admin_id'] : '')); exit;
}

/* ── Data for page ── */
$admins = $conn->query("SELECT id, username, role, balance FROM admins ORDER BY username")->fetch_all(MYSQLI_ASSOC);
$fa  = (int)($_GET['admin'] ?? 0);
$sql = "SELECT * FROM admin_balance_log " . ($fa ? "WHERE admin_id=? " : "") . "ORDER BY id DESC LIMIT 100";
$hs  = $conn->prepare($sql); if ($fa) $hs->bind_param('i', $fa); $hs->execute();
$hist = $hs->get_result()->fetch_all(MYSQLI_ASSOC);

include 'header.php';
?>
<div class="cd-wrap">
<h2 style="font-size:18px;font-weight:700;margin-bottom:16px;"><i class="fa fa-wallet" style="color:var(--blue);"></i> Admin Balance — Deposit &amp; Cashback</h2>

<?php if ($flash): ?>
<div class="cd-warn" style="<?= $flash[0]==='ok' ? 'background:rgba(22,163,74,.08);border-color:rgba(22,163,74,.25);color:#15803d;' : '' ?>">
  <i class="fa fa-<?= $flash[0]==='ok' ? 'circle-check' : 'triangle-exclamation' ?>"></i><span><?= htmlspecialchars($flash[1]) ?></span>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1.4fr;gap:16px;">
  <div class="cd-card">
    <div class="cd-head"><i class="fa fa-plus-circle" style="color:var(--green);"></i> Credit an admin</div>
    <div class="cd-body">
      <form method="post" onsubmit="return confirm('Credit this balance? This cannot be undone from this screen.');">
        <input type="hidden" name="tok" value="<?= $_SESSION['bal_tok'] ?>">
        <div class="cd-field"><label class="cd-lbl">Admin</label>
          <select name="admin_id" class="cd-inp" required>
            <option value="">— select —</option>
            <?php foreach ($admins as $a): ?>
            <option value="<?= $a['id'] ?>" <?= $fa===(int)$a['id']?'selected':'' ?>><?= htmlspecialchars($a['username']) ?> — Rs <?= number_format($a['balance']) ?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="cd-field"><label class="cd-lbl">Type</label>
          <select name="type" id="type" class="cd-inp" onchange="tg()">
            <option value="deposit">Deposit (top-up)</option>
            <option value="cashback">Cashback (standalone credit)</option>
          </select></div>
        <div class="cd-field"><label class="cd-lbl">Amount (Rs)</label>
          <input type="number" name="amount" id="amt" class="cd-inp" step="0.01" min="0.01" max="1000000" required oninput="pv()"></div>
        <div id="cbBox" style="display:grid;grid-template-columns:1fr 1fr;gap:8px;" class="cd-field">
          <div><label class="cd-lbl">Bonus cashback</label>
            <select name="cb_mode" id="cbm" class="cd-inp" onchange="pv()">
              <option value="none">None</option><option value="percent">Percent (%)</option><option value="fixed">Fixed (Rs)</option></select></div>
          <div><label class="cd-lbl">Value</label>
            <input type="number" name="cb_value" id="cbv" class="cd-inp" step="0.01" min="0" value="0" oninput="pv()"></div>
        </div>
        <div class="cd-field"><label class="cd-lbl">Note / reference</label>
          <input type="text" name="note" class="cd-inp" maxlength="255" placeholder="e.g. bank slip #1234"></div>
        <div class="cd-amtbox"><div style="font-size:11px;color:var(--muted);">TOTAL CREDITED</div>
          <div style="font-size:24px;font-weight:900;color:var(--green);" id="tot">Rs 0</div></div>
        <button class="cd-btn" type="submit"><i class="fa fa-check-circle"></i> Credit Balance</button>
      </form>
    </div>
  </div>

  <div class="cd-card">
    <div class="cd-head"><i class="fa fa-clock-rotate-left" style="color:#8b5cf6;"></i> History
      <form method="get" style="margin-left:auto;"><select name="admin" class="cd-inp" style="width:auto;padding:4px 8px;" onchange="this.form.submit()">
        <option value="0">All admins</option>
        <?php foreach ($admins as $a): ?><option value="<?= $a['id'] ?>" <?= $fa===(int)$a['id']?'selected':'' ?>><?= htmlspecialchars($a['username']) ?></option><?php endforeach; ?>
      </select></form></div>
    <div style="overflow-x:auto;"><table class="cd-t">
      <thead><tr><th>Date</th><th>Admin</th><th>Type</th><th>Amount</th><th>Balance</th><th>By / Note</th></tr></thead><tbody>
      <?php if (!$hist): ?><tr><td colspan="6" style="text-align:center;padding:24px;color:var(--muted);">No entries yet.</td></tr><?php endif; ?>
      <?php foreach ($hist as $h): $pos = $h['amount'] >= 0; ?>
      <tr>
        <td style="font-size:12px;white-space:nowrap;"><?= date('d M H:i', strtotime($h['created_at'])) ?></td>
        <td><strong><?= htmlspecialchars($h['admin_username']) ?></strong></td>
        <td><span class="cd-badge <?= $h['type']==='deposit'?'cdb-b':($h['type']==='cashback'?'cdb-g':'cdb-gr') ?>"><?= $h['type'] ?></span></td>
        <td style="font-weight:700;color:<?= $pos?'#16a34a':'#dc2626' ?>;"><?= $pos?'+':'' ?><?= number_format($h['amount'],2) ?></td>
        <td style="font-size:12px;"><?= number_format($h['balance_before']) ?> → <?= number_format($h['balance_after']) ?></td>
        <td style="font-size:12px;"><?= htmlspecialchars($h['created_by']) ?><div style="color:var(--muted);font-size:11px;"><?= htmlspecialchars($h['note'] ?? '') ?></div></td>
      </tr><?php endforeach; ?>
      </tbody></table></div>
  </div>
</div>
</div>
<script>
function tg(){document.getElementById('cbBox').style.display=document.getElementById('type').value==='deposit'?'grid':'none';pv();}
function pv(){
  const a=parseFloat(document.getElementById('amt').value)||0,m=document.getElementById('cbm').value,v=parseFloat(document.getElementById('cbv').value)||0;
  let b=0; if(document.getElementById('type').value==='deposit'){b=m==='percent'?a*v/100:(m==='fixed'?v:0);}
  document.getElementById('tot').textContent='Rs '+(a+b).toLocaleString('en-IN',{maximumFractionDigits:2})+(b>0?'  (incl. Rs '+b.toLocaleString('en-IN',{maximumFractionDigits:2})+' cashback)':'');
}
tg();
</script>
</body></html>
