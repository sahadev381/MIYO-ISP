/* verify_tickets.js — e2e verification of the ticketing rebuild.
 *
 *   node deploy/verify_tickets.js
 *
 * Covers:
 *   • static source guarantees (CSRF, 5-verb gates, escaping, PRG, no GET delete)
 *   • live MySQL schema (additive nullable assignment columns + index, no FK)
 *   • direct model probes (assign / unassign / claim / branch denial)
 *   • browser flows: customer search, create, inline assign, claim, reply,
 *     status change, filters, CSRF rejection, delete, dashboard workload
 *   • view-only + branch-scoped admin permission enforcement
 *   • screenshots in deploy/shots and strict fixture cleanup
 *
 * Fixtures are created and removed through inline PHP over the deploy SSH
 * channel; no diagnostic PHP is written into the web root.
 */
const { chromium } = require('C:/Users/Anumesh Shrestha/AppData/Local/Temp/pw/node_modules/playwright');
const { execFileSync } = require('child_process');
const fs   = require('fs');
const path = require('path');

const ROOT  = 'E:/claude-test/isp-system';
const BASE  = 'http://127.0.0.1/isp-system';
const RDIR  = '/var/www/html/isp-system';
const HOST  = 'ultranet@127.0.0.1';
const KEY   = path.join(process.env.USERPROFILE, '.ssh', 'isp_deploy');
const SHOTS = path.join(ROOT, 'deploy', 'shots');

const ADMU = 'zztix_sa';
const ADMP = 'TicketsE2E#2026';
const VIEWU = 'zztix_view';
const VIEWP = 'TicketsE2E#2026';
const PREFIX = 'ZZ TICKET';
const SUBJECT = PREFIX + ' E2E ' + Date.now().toString().slice(-8);

const results = [];
let n = 0;
function check(name, ok, detail) {
  const label = String(++n).padStart(3, '0') + ' ' + name;
  results.push({ name: label, ok: !!ok });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (detail !== undefined ? '  [' + detail + ']' : ''));
}
const src = f => fs.readFileSync(path.join(ROOT, f), 'utf8');
/* Static checks must look at executable code, not explanatory comments that
   quote the very anti-patterns being tested for. */
const strip = s => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/[^\n]*/gm, '');
const has = (s, re) => re.test(s);

/* ── remote helpers ───────────────────────────────────────────────────── */
function sshCmd(cmd) {
  return execFileSync('ssh', [
    '-i', KEY, '-o', 'StrictHostKeyChecking=no', '-o', 'ConnectTimeout=25', HOST, cmd
  ], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: 8 * 1024 * 1024 });
}
function remotePhp(code) {
  const php = 'require "' + RDIR + '/config.php"; ' + code;
  const b64 = Buffer.from(php).toString('base64');
  const cmd = "cd " + RDIR + " && echo 'Enter!@#$' | sudo -S php -r "
            + '\'eval(base64_decode("' + b64 + '"));\' 2>/dev/null';
  return sshCmd(cmd);
}
function lastJson(out) { return JSON.parse(out.trim().split('\n').filter(Boolean).pop()); }
function probe(code) { return lastJson(remotePhp('echo json_encode(' + code + '),PHP_EOL;')); }
function state() {
  return lastJson(remotePhp(`
$o=[];
foreach (['admins','tickets','ticket_replies','ticket_subjects','customers','nas','olts','splitters','branches','plans'] as $t) {
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
}
$o['zz_tickets']=(int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE subject LIKE '${PREFIX}%'")->fetch_assoc()['c'];
$o['zz_admins']=(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username IN ('${ADMU}','${VIEWU}','zzticket_sa')")->fetch_assoc()['c'];
echo json_encode($o),PHP_EOL;
`));
}
function ticketRow(subject) {
  const q = subject.replace(/'/g, "\\'");
  return lastJson(remotePhp(`
$r=$conn->query("SELECT * FROM tickets WHERE subject='${q}' ORDER BY id DESC LIMIT 1");
echo json_encode($r && $r->num_rows ? $r->fetch_assoc() : null),PHP_EOL;
`));
}
function cleanup() {
  return remotePhp(`
$ids=[];
$r=$conn->query("SELECT id FROM tickets WHERE subject LIKE '${PREFIX}%'");
while($r && $x=$r->fetch_assoc()) $ids[]=(int)$x['id'];
if($ids){ $in=implode(',',$ids);
  $conn->query("DELETE FROM ticket_replies WHERE ticket_id IN ($in)");
  $conn->query("DELETE FROM tickets WHERE id IN ($in)");
}
$conn->query("DELETE FROM admins WHERE username IN ('${ADMU}','${VIEWU}','zzticket_sa')");
echo "cleaned ".count($ids)." tickets",PHP_EOL;
`).trim();
}

/* ── A. Static source guarantees ──────────────────────────────────────── */
const helper  = strip(src('includes/ticket_assignment.php'));
const ui      = strip(src('includes/ticket_ui.php'));
const list    = strip(src('tickets.php'));
const add     = strip(src('ticket_new.php'));
const view    = strip(src('ticket_view.php'));
const dash    = strip(src('ticket_dashboard.php'));
const legacy  = strip(src('ticket_detail.php'));
const side    = strip(src('includes/sidebar.php'));
const search  = strip(src('search_customers.php'));
const migr    = strip(src('deploy/migrate_ticket_assignment.php'));

check('assignment helper exists', helper.length > 1000);
check('schema self-heal function defined', has(helper, /function ticket_ensure_assignment_schema/));
check('additive assigned_to INT NULL', has(helper, /ADD COLUMN assigned_to INT NULL DEFAULT NULL/));
check('additive assigned_by INT NULL', has(helper, /ADD COLUMN assigned_by INT NULL DEFAULT NULL/));
check('additive assigned_at DATETIME NULL', has(helper, /ADD COLUMN assigned_at DATETIME NULL DEFAULT NULL/));
check('assignment index added', has(helper, /ADD INDEX idx_tickets_assigned_to \(assigned_to\)/));
check('schema check is idempotent (static guard)', has(helper, /static \$done = false/));
check('no foreign key added', !has(helper, /FOREIGN KEY|REFERENCES/));
check('assignee existence validated in PHP', has(helper, /SELECT id FROM admins WHERE id = \?/));
check('assignment enforces branch scope', has(helper, /_ticket_branch_clause\(\)/));
check('unassign sets assigned_to NULL', has(helper, /SET assigned_to = NULL/));
check('claim only advances Open -> In Progress', has(helper, /CASE WHEN status = 'Open' THEN 'In Progress'/));
check('claim delegates to ticket_assign(..., true)', /ticket_assign\(\$conn, \$ticketId, \$actorId, \$actorId, true\)/.test(helper));
check('assignable admins branch-filtered', has(helper, /AND \(branch_id = \? OR \(branch_id IS NULL AND role = 'superadmin'\)\)/));
check('assignable admins ordered by role', has(helper, /FIELD\(role,'superadmin','manager','support'\)/));
check('admin display map has no branch filter', has(helper, /SELECT id, username, role, branch_id FROM admins/));

check('ts- design-token CSS helper exists', ui.length > 5000 && has(ui, /function ticket_ui_css/));
check('escaping helper ticket_h defined', has(ui, /function ticket_h\(\$value\)/));
check('status/priority class helpers', has(ui, /ticket_status_class/) && has(ui, /ticket_priority_class/));
check('UI uses --bg-card / --text-primary tokens', has(ui, /var\(--bg-card\)/) && has(ui, /var\(--text-primary\)/));

check('list loads assignment + UI helpers', has(list, /includes\/ticket_assignment\.php/) && has(list, /includes\/ticket_ui\.php/));
check('list requires view permission', has(list, /requireView\('tickets'\)/));
check('list verifies CSRF', has(list, /csrf_verify\(\)/));
check('list gates assign with edit verb', /if \(isset\(\$_POST\['assign_ticket'\]\)\) \{\s*requireEdit\('tickets'\)/.test(list));
check('list gates claim with edit verb', /if \(isset\(\$_POST\['claim_ticket'\]\)\) \{\s*requireEdit\('tickets'\)/.test(list));
check('list gates delete with delete verb', /if \(isset\(\$_POST\['delete_ticket'\]\)\) \{\s*requireDelete\('tickets'\)/.test(list));
const listForms = (list.match(/<form method="post"/g) || []).length;
const listCsrf  = (list.match(/csrf_field\(\)/g) || []).length;
check('every list POST form carries a CSRF field', listForms > 0 && listCsrf >= listForms, 'forms=' + listForms + ' csrf=' + listCsrf);
check('no GET-based delete endpoint', !has(list, /\$_GET\['delete'\]|\?delete=/));
check('delete is POST button not link', has(list, /name="delete_ticket" value="1"/));
check('delete removes replies in a transaction', has(list, /begin_transaction\(\)/) && has(list, /DELETE FROM ticket_replies/));
check('add button gated by canAdd', has(list, /canAdd\('tickets'\)/));
check('take button gated by canEdit', has(list, /canEdit\('tickets'\) && !\$meta\['is_me'\]/));
check('delete button gated by canDelete', has(list, /canDelete\('tickets'\)/));
check('assign select gated by canEdit', has(list, /if \(canEdit\('tickets'\)\):/));
check('queue supports me / unassigned filters', has(list, /assigneeFilter === 'me'/) && has(list, /assigneeFilter === 'unassigned'/));
check('queue supports status/priority/search filters', has(list, /\$statusFilter/) && has(list, /\$priorityFilter/) && has(list, /\$q/));
check('queue supports subject filter', has(list, /\$subjectFilter/) && has(list, /t\.subject_id = /) && has(list, /name="subject"/));
check('queue is branch scoped', has(list, /branchWhere\('t'\)/) && has(list, /branchWhere\(''\)/));
check('queue outputs are escaped', (list.match(/ticket_h\(/g) || []).length > 10);
check('queue includes footer', has(list, /includes\/footer\.php/));
check('queue shows unassigned + mine stats', has(list, /'unassigned'/) && has(list, /'mine'/));
check('queue filter only lists assignable admins', has(list, /foreach \(\$assignableAdmins as \$a\)/));

check('add page requires BOTH view and add verbs', /requireView\('tickets'\);\s*requireAdd\('tickets'\);/.test(add));
check('add page verifies CSRF', has(add, /csrf_verify\(\)/));
check('add page uses searchable customer endpoint', has(add, /search_customers\.php\?q=/));
check('add page has no 7,000-row customer select', !has(add, /FROM customers\s*ORDER BY username/));
check('add page customer lookup is branch scoped', has(add, /tn_load_customer\(\$conn, \(int\)\$form\['customer_id'\], \$bwPlain\)/));
check('add page uses prepared INSERT', has(add, /\$stmt = \$conn->prepare\(\s*"INSERT INTO tickets/) && has(add, /\$stmt->bind_param\(/));
check('add page stores the resolved subject name', has(add, /\$subjectName, \$form\['message'\]/));
check('add page links the catalogue subject', has(add, /NULLIF\(\?, 0\)/) && has(add, /\$subjectIdParam = \$subjectId \?\? 0/));
check('add page loads the subject helper', has(add, /includes\/ticket_subjects\.php/) && has(add, /ticket_ensure_subject_schema\(\$conn\)/));
check('add page resolves the picker server-side', has(add, /function tn_resolve_subject/) && has(add, /ticket_subject_find\(\$conn/));
check('add page offers a subject select', has(add, /<select id="tnSubject" name="subject_id"/) && !has(add, /<input type="text" id="tnSubject"/));
check('add page has managed + custom subject options', has(add, /<optgroup label="General subjects">/) && has(add, /<option value="custom"/));
check('add page groups active subjects', has(add, /ticket_subjects_all\(\$conn, true\)/));
check('add page sets NOT NULL branch_id', has(add, /\$branch_id = \(int\)\(\$cust\['branch_id'\] \?\? 0\)/));
check('add page triggers ticket notification', has(add, /notify_event\('ticket'/));
check('add page can assign on creation', has(add, /ticket_assign\(\$conn, \$ticket_id, \$assignee, \$me, false\)/));
check('add page keeps typed values on error', has(add, /\$form = \[/));
check('add page embeds customer JSON safely', has(add, /JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT/));
check('add page renders results with textContent', has(add, /\.textContent =/) && !has(add, /innerHTML\s*\+?=/));
check('add page has 3 priority cards', has(add, /ts-priority-grid/)
  && /'Low'\s*=>\s*\[/.test(add) && /'Medium'\s*=>\s*\[/.test(add) && /'High'\s*=>\s*\[/.test(add)
  && has(add, /foreach \(\$prioMeta as \$p => \[\$icon, \$hint\]\)/));
check('add page has sticky action bar', has(add, /tn-actions-sticky/));
check('add page has customer context card', has(add, /id="tnContext"/));
check('add page has assign-to-me shortcut', has(add, /id="tnAssignMe"/));
check('add page outputs escaped', (add.match(/ticket_h\(/g) || []).length > 5);
check('add page includes footer', has(add, /includes\/footer\.php/));

check('view checks permission BEFORE csrf', view.indexOf("requireView('tickets')") < view.indexOf('csrf_verify()'));
check('view whitelists status values', has(view, /in_array\(\$status, \$statuses, true\)/));
check('view has no raw status SQL interpolation', !has(view, /status='\$status'/) && !has(view, /status=\$status/));
check('view UPDATE uses unaliased branch clause', has(view, /UPDATE tickets SET status = \? WHERE id = \? AND ' \. \$bwPlain/));
check('view SELECT uses aliased branch clause', has(view, /tv_load_ticket\(\$conn, \$id, \$bwT\)/));
check('view redirects (PRG) after each POST', (view.match(/tv_redirect\(\$id,/g) || []).length >= 6);
check('view invalid id redirects instead of die()', has(view, /Invalid ticket ID\./) && !has(view, /die\("Invalid Ticket ID"\)/));
check('view loads ticket with customer/branch/plan context', has(view, /LEFT JOIN branches\s+b/) && has(view, /LEFT JOIN plans\s+p/));
check('view has assign + claim handlers', has(view, /\$_POST\['assign_ticket'\]/) && has(view, /\$_POST\['claim_ticket'\]/));
check('view has standalone status handler', has(view, /\$_POST\['update_status'\]/));
check('view reply insert is prepared', has(view, /INSERT INTO ticket_replies .*VALUES \(\?, 'Admin', \?\)/s));
check('view reply runs in a transaction', has(view, /begin_transaction\(\)/) && has(view, /rollback\(\)/));
check('view shows assignment + info + quick actions cards', has(view, /Assignment/) && has(view, /Ticket info/) && has(view, /Quick actions/));
check('view outputs escaped', (view.match(/ticket_h\(/g) || []).length > 20);
check('view includes footer', has(view, /includes\/footer\.php/));
check('view uses standard include order', view.indexOf("includes/header.php") < view.indexOf("includes/sidebar.php"));

check('dashboard self-heals assignment schema', has(dash, /ticket_ensure_assignment_schema\(\$conn\)/));
check('dashboard applies branch scope', has(dash, /\$bw\s*=\s*branchWhere\('t'\)/) && (dash.match(/\$bw AND/g) || []).length >= 5);
check('dashboard has unassigned stat', has(dash, /t\.assigned_to IS NULL/));
check('dashboard has mine stat', has(dash, /t\.assigned_to=\$me/));
check('dashboard has workload-by-admin query', has(dash, /JOIN admins a ON a\.id = t\.assigned_to/));
check('dashboard renders workload card', has(dash, /Live workload by admin/));
check('dashboard has Owner columns', (dash.match(/<th>Owner<\/th>/g) || []).length === 2);
check('dashboard gates Add Ticket by canAdd', (dash.match(/canAdd\('tickets'\)/g) || []).length >= 2);
check('dashboard includes footer', has(dash, /includes\/footer\.php/));

check('legacy detail page is redirect-only', has(legacy, /header\('Location: ' \./) && !has(legacy, /SELECT \* FROM tickets/));
check('legacy detail has no dead-column references', !has(legacy, /tickets\.username|tickets\.description|reply_text|ticket_replies\.admin/));
check('legacy detail resolves username -> ticket id', has(legacy, /SELECT t\.id FROM tickets t/));
check('legacy detail requires view permission', has(legacy, /requireView\('tickets'\)/));

check('sidebar has My Tickets link', has(side, /tickets\.php\?assignee=me/));
check('sidebar has Unassigned link', has(side, /tickets\.php\?assignee=unassigned/));
check('sidebar Add Ticket gated by canAdd', side.indexOf("canAdd('tickets')") > 0 && side.indexOf("canAdd('tickets')") < side.indexOf('/isp-system/ticket_new.php'));
check('sidebar maps all ticket pages to tickets group', ['ticket_dashboard.php','tickets.php','ticket_new.php','ticket_view.php','ticket_detail.php','ticket_subjects.php'].every(f => side.includes("'" + f + "'")));
check('sidebar has a Ticket Subjects link', has(side, /\/isp-system\/ticket_subjects\.php/) && has(side, /canView\('ticket_subjects'\)/));

check('customer search returns JSON', has(search, /Content-Type: application\/json/));
check('customer search is branch scoped', has(search, /c\.branch_id = /) && has(search, /isSuperAdmin\(\)/));
check('customer search is capped at 15 rows', has(search, /LIMIT 15/));
check('customer search requires >= 2 characters', has(search, /strlen\(\$q\) < 2/));

check('migration is CLI-only', has(migr, /PHP_SAPI !== 'cli'/));
check('migration calls shared schema function', has(migr, /ticket_ensure_assignment_schema\(\$conn\)/));
check('migration validates result', has(migr, /migration OK/));

/* ── B. Live schema + model probes ────────────────────────────────────── */
const baseline = state();
console.log('\nBASELINE ' + JSON.stringify(baseline) + '\n');

const cols = probe(`(function() use ($conn) { $o=[]; $r=$conn->query("SHOW COLUMNS FROM tickets"); while($r && ($x=$r->fetch_assoc())) $o[$x['Field']]=$x; return $o; })()`);
check('live assigned_to column exists', !!cols.assigned_to);
check('live assigned_to is nullable INT', !!cols.assigned_to && /int/.test(cols.assigned_to.Type) && cols.assigned_to.Null === 'YES', cols.assigned_to && cols.assigned_to.Type);
check('live assigned_by column exists and is nullable', !!cols.assigned_by && cols.assigned_by.Null === 'YES');
check('live assigned_at is nullable DATETIME', !!cols.assigned_at && /datetime/.test(cols.assigned_at.Type) && cols.assigned_at.Null === 'YES');
check('live assignment index exists', (() => {
  const idx = probe(`(function() use ($conn) { $o=[]; $r=$conn->query("SHOW INDEX FROM tickets"); while($r && ($x=$r->fetch_assoc())) $o[]=$x['Key_name']; return $o; })()`);
  return idx.includes('idx_tickets_assigned_to');
})());
check('no FK constrains assignment columns', (() => {
  const fk = probe(`(function() use ($conn) { $o=[]; $r=$conn->query("SELECT COLUMN_NAME,REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tickets' AND REFERENCED_TABLE_NAME IS NOT NULL"); while($r && ($x=$r->fetch_assoc())) $o[]=$x; return $o; })()`);
  return fk.length === 0;
})(), 'FK count 0');
check('pre-existing tickets are still unassigned', (() => {
  const c = probe(`(int)$conn->query("SELECT COUNT(*) FROM tickets WHERE assigned_to IS NOT NULL")->fetch_row()[0]`);
  return c === 0;
})());

/* Direct model exercise on a throwaway ticket. */
const model = lastJson(remotePhp(`
require_once "${RDIR}/includes/ticket_assignment.php";
$_SESSION['role']='superadmin'; $_SESSION['branch_id']=null;
$c=$conn->query("SELECT id,branch_id FROM customers WHERE branch_id IS NOT NULL AND branch_id>0 LIMIT 1")->fetch_assoc();
$conn->query("INSERT INTO tickets (customer_id,subject,message,priority,status,branch_id)
  VALUES (".(int)$c['id'].",'${PREFIX} MODEL PROBE','probe','Low','Open',".(int)$c['branch_id'].")");
$tid=(int)$conn->insert_id;
$a=(int)$conn->query("SELECT id FROM admins ORDER BY id LIMIT 1")->fetch_row()[0];
$out=['tid'=>$tid,'admin'=>$a];
$r1=ticket_assign($conn,$tid,$a,$a,false);
$row=$conn->query("SELECT assigned_to,assigned_by,assigned_at,status FROM tickets WHERE id=$tid")->fetch_assoc();
$out['assign_ok']=$r1['ok']===true;
$out['assign_to']=(int)$row['assigned_to'];
$out['assign_by']=(int)$row['assigned_by'];
$out['assign_at']=!empty($row['assigned_at']);
$out['status_unchanged']=$row['status']==='Open';
$r2=ticket_assign($conn,$tid,null,$a,false);
$out['unassign_ok']=$r2['ok']===true && $conn->query("SELECT assigned_to FROM tickets WHERE id=$tid")->fetch_row()[0]===null;
$r3=ticket_claim($conn,$tid,$a);
$claimed=$conn->query("SELECT assigned_to,status FROM tickets WHERE id=$tid")->fetch_assoc();
$out['claim_ok']=$r3['ok']===true && (int)$claimed['assigned_to']===$a;
$out['claim_advances']=$claimed['status']==='In Progress';
$r4=ticket_assign($conn,$tid,99999999,$a,false);
$out['invalid_admin_rejected']=$r4['ok']===false;
$_SESSION['role']='manager'; $_SESSION['branch_id']=999999;
$r5=ticket_assign($conn,$tid,null,$a,false);
$out['cross_branch_rejected']=$r5['ok']===false;
$_SESSION['role']='superadmin'; $_SESSION['branch_id']=null;
$out['assignable_count']=count(ticket_assignable_admins($conn,null));
$conn->query("DELETE FROM ticket_replies WHERE ticket_id=$tid");
$conn->query("DELETE FROM tickets WHERE id=$tid");
echo json_encode($out),PHP_EOL;
`));
check('model: ticket_assign writes owner', model.assign_ok && model.assign_to === model.admin);
check('model: assigned_by recorded', model.assign_by === model.admin);
check('model: assigned_at recorded', model.assign_at === true);
check('model: explicit assign leaves status alone', model.status_unchanged === true);
check('model: unassign clears owner', model.unassign_ok === true);
check('model: claim assigns to actor', model.claim_ok === true);
check('model: claim advances Open -> In Progress', model.claim_advances === true);
check('model: nonexistent admin rejected', model.invalid_admin_rejected === true);
check('model: cross-branch assignment rejected', model.cross_branch_rejected === true);
check('model: assignable admins populated', model.assignable_count >= 2, 'count=' + model.assignable_count);
check('model: fixture ticket removed', (() => {
  const c = probe(`(int)$conn->query("SELECT COUNT(*) FROM tickets WHERE subject='${PREFIX} MODEL PROBE'")->fetch_row()[0]`);
  return c === 0;
})());

/* ── fixtures ─────────────────────────────────────────────────────────── */
cleanup();
const fixtureOut = remotePhp(`
$conn->query("DELETE FROM admins WHERE username IN ('${ADMU}','${VIEWU}')");
$h1=$conn->real_escape_string(password_hash('${ADMP}',PASSWORD_DEFAULT));
$h2=$conn->real_escape_string(password_hash('${VIEWP}',PASSWORD_DEFAULT));
$perms=$conn->real_escape_string(json_encode(['modules'=>['tickets'=>['view'=>1,'add'=>0,'edit'=>0,'delete'=>0,'export'=>0]]]));
$ok1=$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${ADMU}','$h1','superadmin','{}',NULL,0,0)");
$saId=$ok1?(int)$conn->insert_id:0;
$ok2=$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${VIEWU}','$h2','support','$perms',1,0,0)");
echo json_encode(['sa'=>$saId,'view'=>$ok2?'ok':'fail']),PHP_EOL;
`);
const fixture = lastJson(fixtureOut);
check('fixture superadmin created', fixture.sa > 0, 'id=' + fixture.sa);
check('fixture view-only branch admin created', fixture.view === 'ok');

const customer = lastJson(remotePhp(`
$r=$conn->query("SELECT c.id,c.username,c.full_name,c.branch_id FROM customers c
  WHERE c.username IS NOT NULL AND c.username<>'' AND c.branch_id>0
    AND CHAR_LENGTH(c.username)>=6
  ORDER BY c.id LIMIT 1");
echo json_encode($r?$r->fetch_assoc():null),PHP_EOL;
`));
check('fixture customer available for ticket creation', !!customer && !!customer.username, customer && customer.username);

/* The design-system shell scrolls .main, not <body>; reset every scroller so
   fullPage screenshots always start at the top of the page. */
async function snap(page, name) {
  await page.evaluate(() => {
    document.querySelectorAll('*').forEach(el => { if (el.scrollTop > 0) el.scrollTop = 0; });
    window.scrollTo(0, 0);
  });
  await page.waitForTimeout(120);
  await page.screenshot({ path: path.join(SHOTS, name), fullPage: true });
}

function login(page, user, pass) {
  return (async () => {
    await page.goto(BASE + '/index.php', { waitUntil: 'load' });
    await page.fill('input[name="username"]', user);
    await page.fill('input[name="password"]', pass);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('button[type="submit"], input[type="submit"]')
    ]);
  })();
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const page = await ctx.newPage();
  const pageErrors = [];
  page.on('pageerror', e => pageErrors.push(e.message));
  page.on('dialog', d => d.accept());
  let ticketId = 0;

  try {
    await login(page, ADMU, ADMP);
    check('superadmin login succeeds', !page.url().includes('index.php'), page.url());

    /* ── Queue page ── */
    let resp = await page.goto(BASE + '/tickets.php', { waitUntil: 'load' });
    check('queue returns HTTP 200', resp.status() === 200);
    check('queue heading present', (await page.locator('h2.ts-title').innerText()).includes('Support Tickets'));
    check('queue has 6 stat cards', (await page.locator('.ts-stat').count()) === 6);
    check('queue has ASSIGNED TO column', (await page.locator('#tsTicketTable thead th').allTextContents()).some(t => /ASSIGNED TO/i.test(t)));
    check('queue shows inline assignee selects', (await page.locator('.ts-assign-select').count()) >= 2);
    check('queue shows Take Ticket buttons', (await page.locator('button[name="claim_ticket"]').count()) >= 2);
    check('queue shows delete buttons', (await page.locator('button[name="delete_ticket"]').count()) >= 2);
    check('sidebar has My Tickets link', (await page.locator('a[href*="assignee=me"]').count()) >= 1);
    check('sidebar has Unassigned link', (await page.locator('a[href*="assignee=unassigned"]').count()) >= 1);
    check('sidebar has Add Ticket link', (await page.locator('a[href$="/ticket_new.php"]').count()) >= 1);

    await page.goto(BASE + '/tickets.php?assignee=unassigned', { waitUntil: 'load' });
    check('unassigned filter selects itself', (await page.locator('select[name="assignee"]').inputValue()) === 'unassigned');
    check('unassigned filter keeps both live tickets', (await page.locator('#tsTicketTable tbody tr').count()) === 2);

    /* ── Add Ticket UI ── */
    resp = await page.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    check('add page returns HTTP 200', resp.status() === 200);
    check('add page heading present', (await page.locator('h2.ts-title').innerText()).includes('New Support Ticket'));
    check('add page renders 2-column grid', (await page.locator('.ts-form-grid').count()) === 1);
    check('add page has 3 priority cards', (await page.locator('.ts-priority').count()) === 3);
    check('add page assignment select offers "me"', (await page.locator('#tnAssignee option[value="me"]').count()) === 1);
    check('add page initial status defaults to Open', (await page.locator('#tnStatus').inputValue()) === 'Open');
    check('add page has no full customer select', (await page.locator('select[name="customer_id"]').count()) === 0);

    await page.fill('#tnSearch', customer.username);
    await page.waitForSelector('.ts-result', { timeout: 12000 });
    const resultCount = await page.locator('.ts-result').count();
    check('customer search returns results', resultCount >= 1, 'count=' + resultCount);
    const target = page.locator('.ts-result', { hasText: customer.username }).first();
    check('search result includes the target customer', (await target.count()) >= 1, 'term=' + customer.username);
    await target.click();
    const pickedId = await page.locator('#tnCustomerId').inputValue();
    check('picking a result sets hidden customer_id', parseInt(pickedId, 10) > 0, 'id=' + pickedId);
    check('selected customer card is visible', await page.locator('#tnSelected.open').isVisible());
    check('customer context card is visible', await page.locator('#tnContext.open').isVisible());
    check('context card shows plan/branch fields', (await page.locator('#tnContextRows dt').allTextContents()).some(t => /Plan/i.test(t)));

    check('subject field is a picker, not free text', (await page.locator('select#tnSubject').count()) === 1);
    check('picker offers seeded managed subjects', (await page.locator('#tnSubject option[data-priority]').count()) >= 5);
    check('picker offers a custom escape hatch', (await page.locator('#tnSubject option[value="custom"]').count()) === 1);
    await page.selectOption('#tnSubject', 'custom');
    check('custom subject input is revealed', await page.locator('#tnCustomWrap.open').isVisible());
    await page.fill('#tnCustomSubject', SUBJECT);
    await page.fill('#tnMessage', 'E2E verification message — router LOS light is red.');
    await page.locator('.ts-priority').nth(2).click();
    await page.locator('#tnAssignee').selectOption('me');
    await snap(page, 'tickets_new_filled.png');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.click('#tnSubmit')
    ]);
    check('create redirects to ticket detail', /ticket_view\.php\?id=\d+&ok=created/.test(page.url()), page.url());
    ticketId = parseInt((page.url().match(/id=(\d+)/) || [0, 0])[1], 10);
    check('new ticket id captured', ticketId > 0, 'id=' + ticketId);

    const created = ticketRow(SUBJECT);
    check('created ticket has correct subject', !!created && created.subject === SUBJECT);
    check('custom subject keeps subject_id NULL', !!created && created.subject_id === null);
    check('created ticket priority is High', !!created && created.priority === 'High');
    check('created ticket status is Open', !!created && created.status === 'Open');
    check('created ticket inherits customer branch', !!created && (intify(created.branch_id) === intify(customer.branch_id)), created && created.branch_id);
    check('created ticket assigned to current admin', !!created && intify(created.assigned_to) === fixture.sa, created && created.assigned_to);
    check('created ticket records assigned_by', !!created && intify(created.assigned_by) === fixture.sa);
    check('created ticket records assigned_at', !!created && !!created.assigned_at);
    check('created ticket has customer_id', !!created && intify(created.customer_id) === intify(pickedId));

    check('detail shows creation flash', (await page.locator('.ts-flash--ok').innerText()).includes('created successfully'));
    check('detail shows the ticket subject', (await page.locator('.tv-title').innerText()) === SUBJECT);
    check('detail marks ticket as yours', (await page.locator('.ts-assign-card').innerText()).includes('You own this ticket'));
    check('detail hides Take Ticket when already mine', (await page.locator('button[name="claim_ticket"]').count()) === 0);
    check('detail has reply form', (await page.locator('#tvReplyForm').count()) === 1);
    check('detail has standalone status form', (await page.locator('input[name="update_status"]').count()) === 1);
    const quick = page.locator('.tv-quick');
    await quick.scrollIntoViewIfNeeded();
    check('detail quick-actions card is visible', await quick.isVisible());
    check('detail quick-actions has customer profile link', (await quick.locator('a[href*="user_view.php"]').count()) >= 1);
    check('detail escaped the original message', (await page.locator('.tv-first-msg .ts-msg-body').innerText()).includes('E2E verification message'));
    await snap(page, 'tickets_detail_assigned.png');

    /* ── Reply + status ── */
    await page.fill('#tvMessage', 'E2E admin reply: we are checking the ONU signal.');
    await page.locator('#tvReplyForm select[name="status"]').selectOption('In Progress');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('#tvReplyForm button[name="reply"]').click()
    ]);
    check('reply shows success flash', (await page.locator('.ts-flash--ok').innerText()).includes('reply was added'));
    check('reply updated status to In Progress', (await page.locator('.tv-badges').innerText()).includes('In Progress'));
    const afterReply = ticketRow(SUBJECT);
    check('reply persisted status in DB', !!afterReply && afterReply.status === 'In Progress');
    const replyCount = probe(`(int)$conn->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=${ticketId} AND sender='Admin'")->fetch_row()[0]`);
    check('reply persisted as Admin sender', replyCount === 1, 'count=' + replyCount);

    await page.locator('.tv-status-form select[name="status"]').selectOption('Closed');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('.tv-status-form button[type="submit"]').click()
    ]);
    check('standalone status change flashes success', (await page.locator('.ts-flash--ok').innerText()).includes('status updated'));
    check('status is Closed in DB', (ticketRow(SUBJECT) || {}).status === 'Closed');

    /* ── Reassign / unassign / claim ── */
    await page.locator('#tvAssignee').selectOption('');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('form:has(#tvAssignee) button[type="submit"]').click()
    ]);
    check('unassign succeeds', (ticketRow(SUBJECT) || {}).assigned_to === null);
    check('detail shows Unassigned after reassign', (await page.locator('.ts-assign-name').innerText()).includes('Unassigned'));
    check('Take Ticket button reappears', (await page.locator('button[name="claim_ticket"]').count()) === 1);

    /* Put it back to Open so claim must advance it. */
    await page.locator('.tv-status-form select[name="status"]').selectOption('Open');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('.tv-status-form button[type="submit"]').click()
    ]);
    check('status reset to Open before claim test', (ticketRow(SUBJECT) || {}).status === 'Open');

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('button[name="claim_ticket"]').click()
    ]);
    const claimed = ticketRow(SUBJECT);
    check('claim assigns ticket to current admin', !!claimed && intify(claimed.assigned_to) === fixture.sa);
    check('claim advances status to In Progress', !!claimed && claimed.status === 'In Progress');
    check('claim shows success flash', (await page.locator('.ts-flash--ok').innerText()).includes('claimed'));

    /* ── Legacy redirect ── */
    await page.goto(BASE + '/ticket_detail.php?id=' + ticketId, { waitUntil: 'load' });
    check('legacy detail redirects to ticket_view', page.url().includes('ticket_view.php?id=' + ticketId), page.url());

    /* ── Queue filters + inline assign ── */
    await page.goto(BASE + '/tickets.php?assignee=me', { waitUntil: 'load' });
    check('My Tickets filter finds claimed ticket', (await page.locator('#tsTicketTable').innerText()).includes(SUBJECT));
    await page.goto(BASE + '/tickets.php?assignee=unassigned', { waitUntil: 'load' });
    check('Unassigned filter excludes claimed ticket', !(await page.locator('#tsTicketTable').innerText()).includes(SUBJECT));
    await page.goto(BASE + '/tickets.php?q=' + encodeURIComponent(SUBJECT), { waitUntil: 'load' });
    check('search filter finds ticket by subject', (await page.locator('#tsTicketTable').innerText()).includes(SUBJECT));
    check('search filter shows exactly one row', (await page.locator('#tsTicketTable tbody tr').count()) === 1);

    const inlineSelect = page.locator('.ts-assign-select').first();
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      inlineSelect.selectOption('')
    ]);
    check('inline queue assignment (unassign) works', (ticketRow(SUBJECT) || {}).assigned_to === null);
    check('inline assignment shows flash', (await page.locator('.ts-flash--ok').innerText()).includes('assignment updated'));

    /* ── Dashboard ── */
    resp = await page.goto(BASE + '/ticket_dashboard.php', { waitUntil: 'load' });
    check('dashboard returns HTTP 200', resp.status() === 200);
    check('dashboard shows workload card', (await page.locator('.tk-card-head').allTextContents()).some(t => /Live workload by admin/i.test(t)));
    check('dashboard shows Unassigned stat', (await page.locator('.tk-lbl').allTextContents()).some(t => /Unassigned/i.test(t)));
    check('dashboard shows Assigned-to-me stat', (await page.locator('.tk-lbl').allTextContents()).some(t => /Assigned to me/i.test(t)));
    check('dashboard tables have Owner column', (await page.locator('th:has-text("Owner")').count()) === 2);
    check('dashboard marks unowned rows Unassigned', (await page.locator('a:has-text("Unassigned")').count()) >= 1);
    await snap(page, 'tickets_dashboard_final.png');

    /* ── CSRF rejection ── */
    const csrfResp = await page.request.post(BASE + '/tickets.php', {
      form: { delete_ticket: '1', ticket_id: String(ticketId) },
      maxRedirects: 0
    });
    check('POST without CSRF token returns 403', csrfResp.status() === 403, 'status=' + csrfResp.status());
    check('CSRF failure explains itself', (await csrfResp.text()).includes('CSRF token validation failed'));
    check('rejected POST did not delete the ticket', !!ticketRow(SUBJECT));

    /* ── Delete via UI ── */
    await page.goto(BASE + '/tickets.php?q=' + encodeURIComponent(SUBJECT), { waitUntil: 'load' });
    await snap(page, 'tickets_queue_final.png');
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'load' }),
      page.locator('button[name="delete_ticket"]').first().click()
    ]);
    check('delete shows success flash', (await page.locator('.ts-flash--ok').innerText()).includes('deleted'));
    check('deleted ticket no longer in DB', ticketRow(SUBJECT) === null);
    const orphanReplies = probe(`(int)$conn->query("SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=${ticketId}")->fetch_row()[0]`);
    check('delete removed ticket replies too', orphanReplies === 0);

    /* ── Dark mode ── */
    await page.evaluate(() => localStorage.setItem('theme', 'dark'));
    await page.goto(BASE + '/tickets.php', { waitUntil: 'load' });
    check('dark mode applied to <body>', await page.evaluate(() => document.body.classList.contains('dark')));
    await snap(page, 'tickets_dark.png');
    await page.evaluate(() => localStorage.removeItem('theme'));

    check('no uncaught browser errors', pageErrors.length === 0, pageErrors.join(' | ') || 'clean');

    /* ── D. View-only + branch-scoped admin ── */
    const vctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const vp = await vctx.newPage();
    await login(vp, VIEWU, VIEWP);
    check('view-only admin can log in', !vp.url().includes('index.php'));
    resp = await vp.goto(BASE + '/tickets.php', { waitUntil: 'load' });
    check('view-only admin can view the queue', resp.status() === 200 && !(await vp.content()).includes('Access Denied'));
    check('view-only admin sees no Add Ticket button', (await vp.locator('a[href="ticket_new.php"]').count()) === 0);
    check('view-only admin sees no add link in sidebar', (await vp.locator('a[href$="/ticket_new.php"]').count()) === 0);
    check('view-only admin sees no assign selects', (await vp.locator('.ts-assign-select').count()) === 0);
    check('view-only admin sees no Take buttons', (await vp.locator('button[name="claim_ticket"]').count()) === 0);
    check('view-only admin sees no delete buttons', (await vp.locator('button[name="delete_ticket"]').count()) === 0);
    const vBody = await vp.locator('#tsTicketTable').innerText();
    check('branch admin sees own-branch ticket #18', vBody.includes('#18'));
    check('branch admin cannot see other-branch ticket #25', !vBody.includes('#25'));
    resp = await vp.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    check('view-only admin is denied Add Ticket page', resp.status() === 403 && (await vp.content()).includes('Access Denied'));
    resp = await vp.goto(BASE + '/ticket_view.php?id=18', { waitUntil: 'load' });
    check('view-only admin can view a ticket', resp.status() === 200 && !(await vp.content()).includes('Access Denied'));
    check('view-only admin has no reply form', (await vp.locator('#tvReplyForm').count()) === 0);
    check('view-only admin has no assignment form', (await vp.locator('#tvAssignee').count()) === 0);
    check('view-only admin sees view-only notice', (await vp.content()).includes('view-only access'));
    await vctx.close();

  } finally {
    await browser.close();
  }

  /* ── E. Cleanup + production baseline ── */
  console.log('\nCLEANUP ' + cleanup());
  const final = state();
  const keys = ['admins', 'tickets', 'ticket_replies', 'ticket_subjects', 'customers', 'nas', 'olts', 'splitters', 'branches', 'plans'];
  for (const k of keys) {
    check('baseline restored: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
  }
  check('no fixture tickets remain', final.zz_tickets === 0);
  check('no fixture admins remain', final.zz_admins === 0);
  const admins = lastJson(remotePhp(`
$o=[]; $r=$conn->query("SELECT id,username,role FROM admins ORDER BY id");
while($r && $x=$r->fetch_assoc()) $o[]=$x['id'].'|'.$x['username'].'|'.$x['role'];
echo json_encode($o),PHP_EOL;
`));
  check('only the two real admins remain', admins.length === 2, admins.join(', '));

  const lint = sshCmd("echo 'Enter!@#$' | sudo -S -- bash -c 'cd /var/www/html/isp-system && for f in tickets.php ticket_new.php ticket_view.php ticket_dashboard.php ticket_detail.php ticket_subjects.php includes/ticket_assignment.php includes/ticket_subjects.php includes/ticket_ui.php includes/sidebar.php includes/permissions_catalogue.php search_customers.php deploy/migrate_ticket_assignment.php deploy/migrate_ticket_subjects.php; do php -l $f >/dev/null 2>&1 || echo BAD:$f; done; echo LINT_DONE' 2>/dev/null");
  check('all deployed PHP files lint clean', !lint.includes('BAD:') && lint.includes('LINT_DONE'));

  const failed = results.filter(r => !r.ok);
  console.log('\n========================================');
  console.log('  ' + (results.length - failed.length) + '/' + results.length + ' PASS');
  if (failed.length) {
    console.log('  FAILURES:');
    failed.forEach(f => console.log('   - ' + f.name));
  }
  console.log('========================================');
  process.exit(failed.length ? 1 : 0);
})().catch(e => {
  console.error('FATAL', e);
  try { console.error('CLEANUP ' + cleanup()); } catch (_) {}
  process.exit(2);
});

function intify(v) { return parseInt(String(v == null ? 0 : v), 10); }
