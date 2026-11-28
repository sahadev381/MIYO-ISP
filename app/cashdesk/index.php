<?php
require 'config.php';
requireAuth();

$adm  = $conn->query("SELECT id,balance FROM admins WHERE username='".$conn->real_escape_string($_SESSION['admin'])."' LIMIT 1")->fetch_assoc();
$bal  = (float)($adm['balance'] ?? 0);

$plans = $conn->query("
    SELECT id, name, price,
           COALESCE(price_1m,  price) price_1m,
           COALESCE(price_3m,  0)     price_3m,
           COALESCE(price_6m,  0)     price_6m,
           COALESCE(price_12m, 0)     price_12m,
           validity
    FROM plans ORDER BY price ASC
")->fetch_all(MYSQLI_ASSOC);

include 'header.php';
?>
<div class="cd-wrap">

<!-- Balance -->
<div style="background:linear-gradient(135deg,<?= $bal<2000?'#dc2626,#b91c1c':'#16a34a,#15803d' ?>);color:#fff;
     border-radius:13px;padding:16px 20px;margin-bottom:16px;display:flex;align-items:center;
     justify-content:space-between;flex-wrap:wrap;gap:10px;box-shadow:0 4px 15px rgba(0,0,0,.15);">
  <div>
    <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:.5px;">Your CashDesk Balance</div>
    <div style="font-size:26px;font-weight:900;">Rs <span id="balDisp"><?= number_format($bal) ?></span></div>
  </div>
  <?php if ($bal<2000): ?>
  <div style="background:rgba(0,0,0,.15);padding:8px 14px;border-radius:9px;font-size:12.5px;font-weight:600;">
    <i class="fa fa-triangle-exclamation"></i> Low — contact manager to recharge
  </div>
  <?php endif; ?>
  <a href="report.php" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:9px;
     background:rgba(255,255,255,.15);color:#fff;text-decoration:none;font-size:12.5px;font-weight:600;">
    <i class="fa fa-chart-line"></i> My Report
  </a>
</div>

<div style="display:grid;grid-template-columns:1fr 1.5fr;gap:16px;margin-bottom:16px;">

  <!-- Search -->
  <div class="cd-card">
    <div class="cd-head"><i class="fa fa-magnifying-glass" style="color:var(--blue);"></i> Search Customer</div>
    <div class="cd-body">
      <div class="cd-field">
        <input type="text" id="srch" class="cd-inp" placeholder="Username / name / phone…"
               oninput="doSearch(this.value)" autocomplete="off">
        <div id="srchRes"></div>
      </div>
      <div id="custInfo" style="display:none;">
        <div class="cd-cust">
          <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
            <div id="cavatar" style="width:40px;height:40px;border-radius:50%;background:linear-gradient(135deg,#2563eb,#7c3aed);
                 color:#fff;font-size:18px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;">?</div>
            <div>
              <div id="cname" style="font-size:15px;font-weight:700;">—</div>
              <div id="cuser" style="font-size:12px;color:var(--muted);">—</div>
            </div>
          </div>
          <div class="cd-crow"><span>Plan</span><span id="cplan">—</span></div>
          <div class="cd-crow"><span>Expiry</span><span id="cexpiry">—</span></div>
          <div class="cd-crow"><span>Status</span><span id="cstatus">—</span></div>
          <div class="cd-crow"><span>Phone</span><span id="cphone">—</span></div>
        </div>
      </div>
    </div>
  </div>

  <!-- Renew -->
  <div class="cd-card">
    <div class="cd-head"><i class="fa fa-rotate-right" style="color:var(--green);"></i> Renew Subscription</div>
    <div class="cd-body">
      <div id="noUser" style="text-align:center;padding:30px;color:var(--muted);">
        <i class="fa fa-arrow-left" style="font-size:22px;display:block;margin-bottom:8px;"></i>
        Select a customer first
      </div>
      <div id="rForm" style="display:none;">
        <input type="hidden" id="selUser">

        <div class="cd-field">
          <label class="cd-lbl">Plan</label>
          <select id="planSel" class="cd-inp" onchange="recalc()">
            <?php foreach ($plans as $p): ?>
            <option value="<?= $p['id'] ?>"
              data-p1="<?= $p['price_1m'] ?>" data-p3="<?= $p['price_3m'] ?>"
              data-p6="<?= $p['price_6m'] ?>" data-p12="<?= $p['price_12m'] ?>"
              data-price="<?= $p['price'] ?>" data-val="<?= $p['validity']??30 ?>">
              <?= htmlspecialchars($p['name']) ?> — Rs <?= number_format($p['price']) ?>/mo
            </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="cd-field">
          <label class="cd-lbl">Period</label>
          <div class="cd-periods">
            <button type="button" class="cd-per on" onclick="setPer(1,this)">1 Month</button>
            <button type="button" class="cd-per"    onclick="setPer(3,this)">3 Months</button>
            <button type="button" class="cd-per"    onclick="setPer(6,this)">6 Months</button>
            <button type="button" class="cd-per"    onclick="setPer(12,this)">12 Months</button>
            <button type="button" class="cd-per"    onclick="setPer('c',this)">Custom</button>
          </div>
          <input type="number" id="customMo" class="cd-inp" min="1" max="36" placeholder="Months"
                 style="display:none;margin-top:6px;" oninput="recalc()">
        </div>

        <div class="cd-amtbox">
          <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--muted);margin-bottom:3px;">Total Amount</div>
          <div style="font-size:30px;font-weight:900;color:var(--green);" id="tAmt">Rs 0</div>
          <div style="font-size:12px;color:var(--muted);margin-top:2px;" id="aNote">—</div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;" class="cd-field">
          <div>
            <label class="cd-lbl">Discount</label>
            <select id="dType" class="cd-inp" onchange="recalc()">
              <option value="none">None</option>
              <option value="fixed">Fixed (Rs)</option>
              <option value="percent">Percent (%)</option>
            </select>
          </div>
          <div>
            <label class="cd-lbl">Value</label>
            <input type="number" id="dVal" class="cd-inp" value="0" min="0" oninput="recalc()">
          </div>
        </div>

        <div class="cd-field">
          <label class="cd-lbl">Payment Method</label>
          <div class="cd-methods">
            <button type="button" class="cd-m on" onclick="setM('cash',this)">💵 Cash</button>
            <button type="button" class="cd-m"    onclick="setM('bank',this)">🏦 Bank</button>
            <button type="button" class="cd-m"    onclick="setM('khalti',this)">🔵 Khalti</button>
            <button type="button" class="cd-m"    onclick="setM('esewa',this)">🟢 eSewa</button>
            <button type="button" class="cd-m"    onclick="setM('cheque',this)">📄 Cheque</button>
          </div>
          <input type="hidden" id="payM" value="cash">
        </div>

        <div class="cd-field">
          <label class="cd-lbl">Invoice Status</label>
          <div class="cd-statuses">
            <button type="button" class="cd-s on" onclick="setSt('paid',this)">✅ Paid</button>
            <button type="button" class="cd-s"    onclick="setSt('unpaid',this)">⏳ Unpaid</button>
            <button type="button" class="cd-s"    onclick="setSt('credit',this)">📋 Credit</button>
          </div>
          <input type="hidden" id="invSt" value="paid">
        </div>

        <div class="cd-warn" id="bWarn" style="display:none;">
          <i class="fa fa-triangle-exclamation"></i><span id="bWarnTxt"></span>
        </div>

        <button class="cd-btn" id="renewBtn" onclick="doRenew()" disabled>
          <i class="fa fa-check-circle"></i> Renew Now
        </button>
      </div>
    </div>
  </div>

</div>

<!-- Recent -->
<div class="cd-card">
  <div class="cd-head"><i class="fa fa-clock-rotate-left" style="color:#8b5cf6;"></i> My Renewals Today</div>
  <div style="overflow-x:auto;">
  <table class="cd-t">
    <thead><tr>
      <th>Time</th><th>Customer</th><th>Plan</th><th>Period</th>
      <th>Amount</th><th>Method</th><th>Status</th><th></th>
    </tr></thead>
    <tbody>
    <?php
    $adm_s  = $conn->real_escape_string($_SESSION['admin']);
    $today  = $conn->query("
        SELECT i.*, c.full_name FROM invoices i
        LEFT JOIN customers c ON i.username=c.username
        WHERE i.admin='$adm_s' AND DATE(i.created_at)=CURDATE()
        ORDER BY i.id DESC LIMIT 20
    ");
    if ($today && $today->num_rows > 0): while ($r=$today->fetch_assoc()):
        $sc = $r['status']==='paid'?'#16a34a':($r['status']==='unpaid'?'#dc2626':'#92400e');
    ?>
    <tr>
      <td style="font-size:12px;white-space:nowrap;"><?= date('H:i',strtotime($r['created_at'])) ?></td>
      <td><strong style="color:var(--blue);"><?= htmlspecialchars($r['username']) ?></strong>
          <?php if($r['full_name']): ?><div style="font-size:11px;color:var(--muted);"><?= htmlspecialchars($r['full_name']) ?></div><?php endif; ?></td>
      <td style="font-size:12px;"><?= htmlspecialchars($r['plan_name']??'—') ?></td>
      <td><span class="cd-badge cdb-b"><?= $r['months'] ?>mo</span></td>
      <td style="font-weight:700;color:var(--green);">Rs <?= number_format($r['final_amount']) ?></td>
      <td style="font-size:12px;"><?= ucfirst($r['payment_method']??'—') ?></td>
      <td><span style="font-size:11px;font-weight:700;color:<?= $sc ?>;"><?= ucfirst($r['status']??'—') ?></span></td>
      <td><a href="invoice.php?id=<?= $r['id'] ?>" target="_blank" class="cd-badge cdb-gr" style="text-decoration:none;"><i class="fa fa-print" style="font-size:9px;"></i> Print</a></td>
    </tr>
    <?php endwhile; else: ?>
    <tr><td colspan="8" style="padding:24px;text-align:center;color:var(--muted);">No renewals today.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
</div>

<script>
const BAL=<?= $bal ?>;
const CD_CSRF=<?= json_encode(csrf_token(), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
let mo=1,base=0,fin=0;

let st;
function doSearch(q){
  clearTimeout(st); const box=document.getElementById('srchRes');
  if(!q.trim()){box.innerHTML='';return;}
  st=setTimeout(()=>{
    fetch('search.php?q='+encodeURIComponent(q)).then(r=>r.json()).then(d=>{
      if(!d.length){box.innerHTML='<div class="cd-results"><div class="cd-result" style="color:var(--muted);">No results</div></div>';return;}
      let h='<div class="cd-results">';
      d.forEach(c=>{h+='<div class="cd-result" onclick=\'pick('+JSON.stringify(c)+')\'><div class="cd-rn">'+(c.full_name||c.username)+'</div><div class="cd-rm">'+c.username+' · '+c.phone+' · <span class="s-'+c.status+'">'+c.status+'</span> · Exp: '+c.expiry+'</div></div>';});
      box.innerHTML=h+'</div>';
    });
  },250);
}
function pick(c){
  document.getElementById('selUser').value=c.username;
  document.getElementById('srchRes').innerHTML='';
  document.getElementById('srch').value='';
  document.getElementById('cavatar').textContent=(c.full_name||c.username).charAt(0).toUpperCase();
  document.getElementById('cname').textContent=c.full_name||c.username;
  document.getElementById('cuser').textContent=c.username;
  document.getElementById('cplan').textContent=c.plan_name||'—';
  document.getElementById('cexpiry').textContent=c.expiry||'—';
  document.getElementById('cphone').textContent=c.phone||'—';
  const st=document.getElementById('cstatus'); st.textContent=c.status; st.className='s-'+c.status;
  document.getElementById('custInfo').style.display='block';
  document.getElementById('noUser').style.display='none';
  document.getElementById('rForm').style.display='block';
  if(c.plan_id){const s=document.getElementById('planSel');for(let i=0;i<s.options.length;i++)if(s.options[i].value==c.plan_id){s.selectedIndex=i;break;}}
  recalc();
}
function getOpt(){const s=document.getElementById('planSel');return s.options[s.selectedIndex];}
function setPer(m,btn){document.querySelectorAll('.cd-per').forEach(b=>b.classList.remove('on'));btn.classList.add('on');const cm=document.getElementById('customMo');if(m==='c'){cm.style.display='block';mo=parseInt(cm.value)||1;}else{cm.style.display='none';mo=m;}recalc();}
function recalc(){
  const opt=getOpt();
  const p={1:parseFloat(opt.dataset.p1)||parseFloat(opt.dataset.price),3:parseFloat(opt.dataset.p3)||0,6:parseFloat(opt.dataset.p6)||0,12:parseFloat(opt.dataset.p12)||0};
  base=p[mo]||(parseFloat(opt.dataset.price)*mo);
  const dt=document.getElementById('dType').value, dv=parseFloat(document.getElementById('dVal').value)||0;
  const disc=dt==='percent'?base*dv/100:(dt==='fixed'?dv:0);
  fin=Math.max(0,base-disc);
  document.getElementById('tAmt').textContent='Rs '+fin.toLocaleString('en-IN',{minimumFractionDigits:0});
  document.getElementById('aNote').textContent=mo+' month'+(mo>1?'s':'')+(disc>0?' · Disc: Rs '+disc.toLocaleString():'');
  const w=document.getElementById('bWarn'),btn=document.getElementById('renewBtn'),u=document.getElementById('selUser').value;
  if(fin>BAL){w.style.display='flex';document.getElementById('bWarnTxt').textContent='Insufficient balance. Have Rs '+BAL.toLocaleString()+', need Rs '+fin.toLocaleString();btn.disabled=true;}
  else if(!u){w.style.display='none';btn.disabled=true;}
  else{w.style.display='none';btn.disabled=false;}
}
function setM(m,btn){document.querySelectorAll('.cd-methods .cd-m').forEach(b=>b.classList.remove('on'));btn.classList.add('on');document.getElementById('payM').value=m;}
function setSt(s,btn){document.querySelectorAll('.cd-statuses .cd-s').forEach(b=>b.classList.remove('on'));btn.classList.add('on');document.getElementById('invSt').value=s;}
function doRenew(){
  const btn=document.getElementById('renewBtn');
  btn.disabled=true;btn.innerHTML='<i class="fa fa-spinner fa-spin"></i> Processing…';
  fetch('renew.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({csrf_token:CD_CSRF,
      username:document.getElementById('selUser').value,plan_id:document.getElementById('planSel').value,
      months:mo,amount:base,final_amount:fin,disc_type:document.getElementById('dType').value,
      disc_value:document.getElementById('dVal').value,method:document.getElementById('payM').value,
      inv_status:document.getElementById('invSt').value})})
  .then(r=>r.json()).then(d=>{
    if(d.status==='success'){
      btn.innerHTML='<i class="fa fa-check-circle"></i> Done!';
      window.open('invoice.php?id='+d.invoice_id,'_blank');
      document.getElementById('balDisp').textContent=parseFloat(d.balance).toLocaleString('en-IN',{minimumFractionDigits:0});
      setTimeout(()=>location.reload(),1200);
    }else{alert('Error: '+d.message);btn.disabled=false;btn.innerHTML='<i class="fa fa-check-circle"></i> Renew Now';}
  }).catch(e=>{alert('Error: '+e.message);btn.disabled=false;btn.innerHTML='<i class="fa fa-check-circle"></i> Renew Now';});
}
</script>
</body></html>
