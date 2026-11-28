<?php
require 'config.php';
if (!moduleEnabled('cashdesk')) { header("Location: login.php?err=moduleoff"); exit; }
if (!isLoggedIn()) { header("Location: login.php"); exit; }
$id  = (int)($_GET['id']??0);
$inv = $conn->query("SELECT i.*,c.full_name,c.phone FROM invoices i LEFT JOIN customers c ON i.username=c.username WHERE i.id=$id LIMIT 1")->fetch_assoc();
if (!$inv) die('<h3 style="text-align:center;padding:60px;color:#dc2626;">Invoice not found</h3>');
$company   = getCompany($conn);
$comp_addr = $conn->query("SELECT config_value FROM system_config WHERE config_key='company_address' LIMIT 1")->fetch_assoc()['config_value']??'';
$comp_tel  = $conn->query("SELECT config_value FROM system_config WHERE config_key='company_phone'   LIMIT 1")->fetch_assoc()['config_value']??'';
function n2w($n){$d=[0=>'zero',1=>'one',2=>'two',3=>'three',4=>'four',5=>'five',6=>'six',7=>'seven',8=>'eight',9=>'nine',10=>'ten',11=>'eleven',12=>'twelve',13=>'thirteen',14=>'fourteen',15=>'fifteen',16=>'sixteen',17=>'seventeen',18=>'eighteen',19=>'nineteen',20=>'twenty',30=>'thirty',40=>'forty',50=>'fifty',60=>'sixty',70=>'seventy',80=>'eighty',90=>'ninety',100=>'hundred',1000=>'thousand',100000=>'lakh'];$n=(int)$n;if($n<0)return'negative '.n2w(-$n);if($n<21)return $d[$n];if($n<100){$t=((int)($n/10))*10;$u=$n%10;return $d[$t].($u?'-'.$d[$u]:'');}if($n<1000){$h=(int)($n/100);$r=$n%100;return $d[$h].' '.$d[100].($r?' and '.n2w($r):'');}if($n<100000){$th=(int)($n/1000);$r=$n%1000;return n2w($th).' '.$d[1000].($r?' '.n2w($r):'');}$lk=(int)($n/100000);$r=$n%100000;return n2w($lk).' '.$d[100000].($r?' '.n2w($r):'');}
$fname = $inv['full_name']?:ucwords(str_replace('_',' ',$inv['username']));
/* Money formatting: whole rupees print without decimals, anything with
   paisa keeps its two decimals — "Rs 667" for a Rs 666.67 collection is
   not a rounding note, it is wrong money on a legal-ish document. */
$famt   = (float)$inv['final_amount'];
$f_disp = number_format($famt, $famt != floor($famt) ? 2 : 0);
/* Amount in words: rupees + paisa when there are paisa. */
$f_int = (int)floor($famt); $f_ps = (int)round(($famt - $f_int) * 100);
$words = ucwords(n2w($f_int)) . ' only';
if ($f_ps > 0) $words = ucwords(n2w($f_int)) . ' and ' . $f_ps . '/100 only';
$status  = strtolower($inv['status'] ?? 'paid');
$status_cls = in_array($status, ['paid','unpaid','credit'], true) ? 'st-' . $status : 'st-paid';
/* The billed amount and the collected total only differ when something
   (discount, installation/device charge) modified it — show the flow
   then, otherwise the big number alone is the cleanest receipt. */
$billed = (float)($inv['amount'] ?? 0);
$disc   = (float)($inv['discount_value'] ?? 0);
$extra  = (float)($inv['installation_charge'] ?? 0) + (float)($inv['device_charge'] ?? 0);
$show_flow = $disc > 0 || $extra > 0 || ($billed > 0 && abs($billed - $famt) > 0.009);
?>
<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Receipt #<?=$inv['id']?></title>
<style>
body{font-family:Arial,sans-serif;background:#f1f5f9;margin:0;padding:20px;-webkit-print-color-adjust:exact;print-color-adjust:exact;}
.r{width:460px;max-width:100%;margin:0 auto;background:#fff;border:1.5px solid #000;padding:24px;}
.rh{text-align:center;border-bottom:1px dashed #000;padding-bottom:12px;margin-bottom:14px;}
.rh h2{font-size:16px;margin:0 0 4px;}.rh p{font-size:12px;margin:2px 0;color:#444;}
.rt{text-align:center;font-size:20px;font-weight:800;letter-spacing:1px;margin:10px 0 16px;text-transform:uppercase;}
.row{display:flex;justify-content:space-between;margin-bottom:8px;font-size:13px;}
.row .l{color:#666;}.row .v{font-weight:600;max-width:60%;text-align:right;}
.div{border-top:1px dashed #000;margin:12px 0;}
.st{display:inline-block;font-size:11px;font-weight:800;letter-spacing:.5px;text-transform:uppercase;border-radius:20px;padding:3px 12px;margin-bottom:10px;}
.st-paid{background:#e7f4ed;color:#1e7a52;}
.st-unpaid{background:#fbe9e9;color:#b43535;}
.st-credit{background:#fef4e6;color:#a86412;}
.ab{text-align:center;font-size:28px;font-weight:900;color:#16a34a;margin:12px 0 4px;}
.aw{text-align:center;font-size:12px;color:#444;font-style:italic;margin-bottom:16px;}
.ft{display:flex;justify-content:space-between;margin-top:24px;padding-top:16px;border-top:1px dashed #000;font-size:12px;}
.sl{border-top:1px solid #000;width:120px;text-align:center;padding-top:4px;}
.cg{text-align:center;font-size:10.5px;color:#8a93a3;margin-top:14px;}
.np{text-align:center;margin-top:16px;}
.np button{padding:10px 24px;background:#2563eb;color:#fff;border:none;border-radius:8px;font-size:14px;font-weight:600;cursor:pointer;margin:0 4px;}
/* Print as a receipt, not a letter: A5 portrait with tight margins fits the
   460px slip without shrinking, and one receipt = one page. */
@page{size:A5 portrait;margin:10mm;}
@media print{.np{display:none;}body{background:#fff;padding:0;}.r{width:auto;max-width:none;border-width:1.5px;}}
</style></head><body>
<div class="r">
  <div class="rh"><h2><?=htmlspecialchars($company)?></h2><?php if($comp_addr):?><p><?=htmlspecialchars($comp_addr)?></p><?php endif;?><?php if($comp_tel):?><p>Tel: <?=htmlspecialchars($comp_tel)?></p><?php endif;?></div>
  <div class="rt">Payment Receipt</div>
  <div class="row"><span class="l">Receipt No.</span><span class="v">#<?=$inv['id']?></span></div>
  <div class="row"><span class="l">Date</span><span class="v"><?=date('d M Y',strtotime($inv['created_at']))?></span></div>
  <div class="row"><span class="l">Time</span><span class="v"><?=date('H:i',strtotime($inv['created_at']))?></span></div>
  <div class="div"></div>
  <div class="row"><span class="l">Customer</span><span class="v"><?=htmlspecialchars($fname)?></span></div>
  <div class="row"><span class="l">Username</span><span class="v"><?=htmlspecialchars($inv['username'])?></span></div>
  <?php if($inv['phone']):?><div class="row"><span class="l">Phone</span><span class="v"><?=htmlspecialchars($inv['phone'])?></span></div><?php endif;?>
  <div class="div"></div>
  <div class="row"><span class="l">Plan</span><span class="v"><?=htmlspecialchars($inv['plan_name']??'—')?></span></div>
  <div class="row"><span class="l">Period</span><span class="v"><?=$inv['months']?> month<?=$inv['months']!=1?'s':''?></span></div>
  <div class="row"><span class="l">Valid Until</span><span class="v"><?=$inv['expiry_date']?date('d M Y',strtotime($inv['expiry_date'])):'—'?></span></div>
  <div class="row"><span class="l">Payment</span><span class="v"><?=ucfirst($inv['payment_method']??'—')?></span></div>
  <div class="div"></div>
  <?php if ($show_flow): ?>
  <div class="row"><span class="l">Amount</span><span class="v">Rs <?=number_format($billed, $billed != floor($billed) ? 2 : 0)?></span></div>
  <?php if($disc>0):?><div class="row"><span class="l">Discount</span><span class="v" style="color:#dc2626;">- Rs <?=number_format($disc, $disc != floor($disc) ? 2 : 0)?></span></div><?php endif;?>
  <?php if($extra>0):?><div class="row"><span class="l">Charges</span><span class="v">+ Rs <?=number_format($extra, $extra != floor($extra) ? 2 : 0)?></span></div><?php endif;?>
  <?php endif; ?>
  <div class="ab">Rs <?=$f_disp?>/-</div>
  <div class="aw"><?=$words?></div>
  <div class="ft">
    <div>
      <span class="st <?=$status_cls?>"><?=ucfirst($status)?></span>
      <div style="font-size:11px;color:#666;">Collected by <?=htmlspecialchars($inv['admin']??'—')?></div>
    </div>
    <div><div class="sl">Authorized Sign</div></div>
  </div>
</div>
<p class="cg">This is a computer-generated receipt and does not require a physical stamp.</p>
<div class="np">
  <button onclick="window.print()"><i>🖨</i> Print</button>
  <button onclick="window.close()" style="background:#64748b;">Close</button>
</div>
</body></html>
