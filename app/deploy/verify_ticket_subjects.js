/* verify_ticket_subjects.js — end-to-end verification of the managed subject
 * catalogue, its sidebar option, and the New Ticket subject picker.
 *
 *   node deploy/verify_ticket_subjects.js
 *
 * Covers static source guarantees, live MySQL schema, direct model probes,
 * browser CRUD via the shared popup, duplicate/edit/toggle/delete guards,
 * CSRF, permission + branch enforcement, the New Ticket picker and queue
 * filter, screenshots, and strict fixture cleanup.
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

const ADMU = 'zzsub_sa';
const ADMP = 'SubjectsE2E#2026';
const VIEWU = 'zzsub_view';
const VIEWP = 'SubjectsE2E#2026';
const BRU   = 'zzsub_branch';
const BRP   = 'SubjectsE2E#2026';
const PREFIX = 'ZZ SUBJECT ';
const TIX_PREFIX = 'ZZ SUB TICKET';
const NAME_A = PREFIX + 'Alpha';
const NAME_B = PREFIX + 'Beta';
const NAME_PICKER = PREFIX + 'Picker';

const results = [];
let n = 0;
function check(name, ok, detail) {
  const label = String(++n).padStart(3, '0') + ' ' + name;
  results.push({ name: label, ok: !!ok });
  console.log((ok ? 'PASS  ' : 'FAIL  ') + label + (detail !== undefined ? '  [' + detail + ']' : ''));
}
const src = f => fs.readFileSync(path.join(ROOT, f), 'utf8');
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
foreach (['admins','tickets','ticket_replies','ticket_subjects','customers','plans','nas','olts','splitters','branches'] as $t)
  $o[$t]=(int)$conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
$o['zz_subjects']=(int)$conn->query("SELECT COUNT(*) c FROM ticket_subjects WHERE name LIKE '${PREFIX}%'")->fetch_assoc()['c'];
$o['zz_tickets']=(int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE subject LIKE '${TIX_PREFIX}%' OR subject LIKE '${PREFIX}%' OR subject_id IN (SELECT id FROM ticket_subjects WHERE name LIKE '${PREFIX}%')")->fetch_assoc()['c'];
$o['zz_admins']=(int)$conn->query("SELECT COUNT(*) c FROM admins WHERE username IN ('${ADMU}','${VIEWU}','${BRU}')")->fetch_assoc()['c'];
echo json_encode($o),PHP_EOL;
`));
}
function cleanup() {
  return remotePhp(`
$ids=[];
$r=$conn->query("SELECT id FROM tickets WHERE subject LIKE '${TIX_PREFIX}%' OR subject LIKE '${PREFIX}%' OR subject_id IN (SELECT id FROM ticket_subjects WHERE name LIKE '${PREFIX}%')");
while($r && $x=$r->fetch_assoc()) $ids[]=(int)$x['id'];
if($ids){ $in=implode(',',$ids);
  $conn->query("DELETE FROM ticket_replies WHERE ticket_id IN ($in)");
  $conn->query("DELETE FROM tickets WHERE id IN ($in)");
}
$conn->query("DELETE FROM ticket_subjects WHERE name LIKE '${PREFIX}%'");
$conn->query("DELETE FROM admins WHERE username IN ('${ADMU}','${VIEWU}','${BRU}')");
echo "cleaned ".count($ids)." tickets",PHP_EOL;
`).trim();
}
function subjectRow(name) {
  const q = name.replace(/'/g, "\\'");
  return lastJson(remotePhp(`
$r=$conn->query("SELECT * FROM ticket_subjects WHERE name='${q}' ORDER BY id DESC LIMIT 1");
echo json_encode($r && $r->num_rows ? $r->fetch_assoc() : null),PHP_EOL;
`));
}

/* ── A. Static source guarantees ──────────────────────────────────────── */
const model = strip(src('includes/ticket_subjects.php'));
const migr  = strip(src('deploy/migrate_ticket_subjects.php'));
const page  = strip(src('ticket_subjects.php'));
const add   = strip(src('ticket_new.php'));
const list  = strip(src('tickets.php'));
const cat   = strip(src('includes/permissions_catalogue.php'));
const side  = strip(src('includes/sidebar.php'));

check('subject model helper exists', model.length > 5000);
check('catalogue table DDL present', has(model, /CREATE TABLE IF NOT EXISTS ticket_subjects/));
check('catalogue has nullable branch_id', has(model, /branch_id\s+INT NULL DEFAULT NULL/));
check('catalogue has is_active + sort_order', has(model, /is_active\s+TINYINT\(1\)/) && has(model, /sort_order\s+INT/));
check('catalogue has suggested priority enum', has(model, /default_priority ENUM\('Low','Medium','High'\)/));
check('no foreign key links subjects to tickets', !has(model, /FOREIGN KEY|REFERENCES/));
check('tickets.subject_id is additive nullable INT', has(model, /ADD COLUMN subject_id INT NULL DEFAULT NULL/));
check('subject index is additive', has(model, /ADD INDEX idx_tickets_subject_id \(subject_id\)/));
check('schema self-heal is idempotent', has(model, /static \$done = false/));
check('starter subjects seeded once', has(model, /function ticket_subject_seed/) && has(model, /SELECT COUNT\(\*\) c FROM ticket_subjects/));
check('seeding is race-safe', has(model, /GET_LOCK\('isp_ticket_subject_seed'/));
check('scope key collapses NULL branch to 0', has(model, /scope_key\s+INT GENERATED ALWAYS AS \(COALESCE\(branch_id, 0\)\) STORED/));
check('subject names unique per scope', has(model, /UNIQUE KEY uniq_tsub_scope_name \(scope_key, name\)/));
check('nine starter subjects defined', (model.match(/\['[A-Z][^']*',\s*'[^']*',\s*'(High|Medium|Low)',\s*\d+\]/g) || []).length === 9);
check('branch visibility clause defined', has(model, /function ticket_subject_visible_sql/) && has(model, /IS NULL OR/));
check('superadmin visibility is unfiltered', has(model, /if \(ticket_subject_is_superadmin\(\)\) return '1=1'/));
check('list helper uses usage count', has(model, /SELECT COUNT\(\*\) FROM tickets t WHERE t\.subject_id = s\.id/));
check('usage counts never leak across branches', has(model, /function ticket_subject_usage_scope_sql/));
check('lookup validates active state', has(model, /function ticket_subject_find/) && has(model, /s\.is_active = 1/));
check('global rows are superadmin-only to manage', has(model, /function ticket_subject_can_manage/) && has(model, /ticket_subject_is_superadmin\(\)\) return true/));

check('migration is CLI-only', has(migr, /PHP_SAPI !== 'cli'/));
check('migration calls shared schema function', has(migr, /ticket_ensure_subject_schema\(\$conn\)/));
check('migration validates table/column/index/seed', has(migr, /ticket_subjects table/) && has(migr, /tickets\.subject_id/) && has(migr, /migration OK/));
check('migration validates unique scope guard', has(migr, /scope_key column/) && has(migr, /unique scope\/name index/));

check('catalogue page requires view verb', has(page, /requireView\('ticket_subjects'\)/));
check('catalogue page verifies CSRF', has(page, /csrf_verify\(\)/));
check('save gated by add/edit verbs', has(page, /requireAdd\('ticket_subjects'\)/) && has(page, /requireEdit\('ticket_subjects'\)/));
check('toggle gated by edit verb', has(page, /if \(isset\(\$_POST\['toggle_subject'\]\)\) \{\s*requireEdit\('ticket_subjects'\)/s));
check('delete gated by delete verb', has(page, /if \(isset\(\$_POST\['delete_subject'\]\)\) \{\s*requireDelete\('ticket_subjects'\)/s));
check('duplicate names rejected per scope', has(page, /function tsub_duplicate/) && has(page, /NULLIF\(\?, 0\)/));
check('delete refuses a subject in use', has(page, /SELECT COUNT\(\*\) c FROM tickets WHERE subject_id = \?/) && has(page, /err=in_use/));
check('writes enforce manageability', (page.match(/ticket_subject_can_manage\(/g) || []).length >= 3);
check('writes enforce branch scope', (page.match(/ticket_subject_visible_sql\(''\)/g) || []).length >= 3);
check('all writes are prepared statements', (page.match(/\$conn->prepare\(/g) || []).length >= 5);
check('every POST form carries CSRF', (() => {
  const forms = (page.match(/<form method="post"/g) || []).length;
  const csrf  = (page.match(/csrf_field\(\)/g) || []).length;
  return forms > 0 && csrf >= forms;
})());
check('no GET-based delete', !has(page, /\$_GET\['del'\]|\?delete=/));
check('failed save reopens modal with typed values', has(page, /\$reopen = \$v/) && has(page, /openEntityModal\(<\?= json_encode\(tsub_modal_data\(\$reopen\)/));
check('deep-link edit supported', has(page, /\$_GET\['edit'\]/) && has(page, /\$editRow/));
check('uses shared entity modal', has(page, /entity_modal_css\(\)/) && has(page, /entity_modal_js\(\[/));
check('outputs are escaped',
  (page.match(/htmlspecialchars\(/g) || []).length >= 8
  && has(page, /JSON_HEX_TAG \| JSON_HEX_AMP \| JSON_HEX_APOS \| JSON_HEX_QUOT/)
  && !has(page, /<\?=\s*\$(?:r|b)\['(?:name|description|branch_name|default_priority)'\]\s*\?>/));
check('sort order accepts any integer', has(page, /id="f_sort_order"[^>]*step="1"/));
check('catalogue page includes footer', has(page, /includes\/footer\.php/));

check('permission catalogue has ticket_subjects module', has(cat, /'key' => 'ticket_subjects'/));
check('subject module inherits tickets permissions', has(cat, /'key' => 'ticket_subjects'[^\n]*'parent' => 'tickets'/));
check('subject module has all four verbs', has(cat, /'key' => 'ticket_subjects'[^\n]*\['view','add','edit','delete'\]/));

check('sidebar has Ticket Subjects link', has(side, /\/isp-system\/ticket_subjects\.php/));
check('sidebar link gated by canView', has(side, /canView\('ticket_subjects'\)/));
check('sidebar maps subjects page to tickets group', has(side, /'ticket_subjects\.php'\s*=> 'tickets'/));

check('new ticket loads subject helper', has(add, /includes\/ticket_subjects\.php/) && has(add, /ticket_ensure_subject_schema\(\$conn\)/));
check('new ticket resolves picker server-side', has(add, /function tn_resolve_subject/) && has(add, /ticket_subject_find\(\$conn/));
check('new ticket subject is a select', has(add, /<select id="tnSubject" name="subject_id"/) && !has(add, /<input type="text" id="tnSubject"/));
check('new ticket lists active subjects only', has(add, /ticket_subjects_all\(\$conn, true\)/));
check('new ticket groups global/branch subjects', has(add, /optgroup label="General subjects"/) && has(add, /optgroup label="Your branch"/));
check('new ticket keeps custom escape hatch', has(add, /<option value="custom"/) && has(add, /name="custom_subject"/));
check('new ticket stores subject_id link', has(add, /NULLIF\(\?, 0\)/));
check('new ticket suggests priority from subject', has(add, /function suggestPriority/));
check('new ticket links to subject manager', has(add, /ticket_subjects\.php/));
check('queue offers subject filter', has(list, /name="subject"/) && has(list, /t\.subject_id = /));

/* ── B. Live schema ───────────────────────────────────────────────────── */
/* Start from a fixture-free baseline even if an earlier run crashed. */
cleanup();
const baseline = state();
console.log('\nBASELINE ' + JSON.stringify(baseline) + '\n');

const subjCols = probe(`(function() use ($conn) {
  $o=[]; $r=$conn->query("SHOW COLUMNS FROM ticket_subjects");
  while($r && ($x=$r->fetch_assoc())) $o[$x['Field']]=$x; return $o; })()`);
check('live ticket_subjects table exists', Object.keys(subjCols).length >= 8);
check('live branch_id is nullable', !!subjCols.branch_id && subjCols.branch_id.Null === 'YES');
check('live is_active defaults to 1', !!subjCols.is_active && String(subjCols.is_active.Default) === '1');
check('live default_priority is an enum', !!subjCols.default_priority && /enum/.test(subjCols.default_priority.Type));
check('live scope_key generated column exists', !!subjCols.scope_key);
const subIdxNames = probe(`(function() use ($conn) {
  $o=[]; $r=$conn->query("SHOW INDEX FROM ticket_subjects");
  while($r && ($x=$r->fetch_assoc())) $o[]=$x['Key_name']; return $o; })()`);
check('live unique scope/name index present', subIdxNames.includes('uniq_tsub_scope_name'));

const tixCols = probe(`(function() use ($conn) {
  $o=[]; $r=$conn->query("SHOW COLUMNS FROM tickets");
  while($r && ($x=$r->fetch_assoc())) $o[$x['Field']]=$x; return $o; })()`);
check('live tickets.subject_id exists', !!tixCols.subject_id);
check('live tickets.subject_id is nullable INT', !!tixCols.subject_id && /int/.test(tixCols.subject_id.Type) && tixCols.subject_id.Null === 'YES');
const idxNames = probe(`(function() use ($conn) {
  $o=[]; $r=$conn->query("SHOW INDEX FROM tickets");
  while($r && ($x=$r->fetch_assoc())) $o[]=$x['Key_name']; return $o; })()`);
check('live subject index present', idxNames.includes('idx_tickets_subject_id'));
const fks = probe(`(function() use ($conn) {
  $o=[]; $r=$conn->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tickets' AND REFERENCED_TABLE_NAME IS NOT NULL");
  while($r && ($x=$r->fetch_assoc())) $o[]=$x['COLUMN_NAME']; return $o; })()`);
check('no FK constrains tickets', fks.length === 0, fks.join(',') || 'none');

const seedCount = probe(`(int)$conn->query("SELECT COUNT(*) c FROM ticket_subjects WHERE branch_id IS NULL AND is_active=1")->fetch_assoc()['c']`);
check('starter subjects installed', seedCount >= 9, 'count=' + seedCount);
const seedTotal = probe(`(int)$conn->query("SELECT COUNT(*) c FROM ticket_subjects")->fetch_assoc()['c']`);
const seedDistinct = probe(`(int)$conn->query("SELECT COUNT(DISTINCT COALESCE(branch_id,0), name) c FROM ticket_subjects")->fetch_assoc()['c']`);
check('starter catalogue has no duplicate scope/name rows', seedTotal === seedDistinct, seedTotal + ' vs ' + seedDistinct);
const seedNames = probe(`(function() use ($conn) {
  $o=[]; $r=$conn->query("SELECT name FROM ticket_subjects WHERE branch_id IS NULL ORDER BY sort_order");
  while($r && ($x=$r->fetch_assoc())) $o[]=$x['name']; return $o; })()`);
check('starter list includes common ISP issues', seedNames.some(x => /No Internet/i.test(x)) && seedNames.some(x => /Billing/i.test(x)));
const oldLinked = probe(`(int)$conn->query("SELECT COUNT(*) c FROM tickets WHERE subject_id IS NOT NULL")->fetch_assoc()['c']`);
check('pre-existing tickets keep NULL subject_id', oldLinked === 0, 'linked=' + oldLinked);

/* ── C. Model probes ──────────────────────────────────────────────────── */
const globalId = probe(`(int)$conn->query("SELECT id FROM ticket_subjects WHERE branch_id IS NULL ORDER BY sort_order LIMIT 1")->fetch_row()[0]`);
const modelOut = lastJson(remotePhp(`
require_once "${RDIR}/includes/ticket_subjects.php";
$o=[];
$_SESSION['role']='superadmin'; $_SESSION['branch_id']=null;
$o['sa_sql']=ticket_subject_visible_sql('s');
$o['sa_active']=count(ticket_subjects_all($conn,true));
$o['sa_all']=count(ticket_subjects_all($conn,false));
$g=ticket_subject_find($conn,${globalId},false);
$o['global_found']=!!$g;
$o['global_manageable_sa']=$g?ticket_subject_can_manage($g):false;
$o['unknown_find']=ticket_subject_find($conn,99999999,true);
$_SESSION['role']='manager'; $_SESSION['branch_id']=1;
$o['branch_sql']=ticket_subject_visible_sql('s');
$o['branch_active']=count(ticket_subjects_all($conn,true));
$g2=ticket_subject_find($conn,${globalId},false);
$o['global_visible_to_branch']=!!$g2;
$o['global_manageable_branch']=$g2?ticket_subject_can_manage($g2):false;
echo json_encode($o),PHP_EOL;
`));
check('model: superadmin SQL is unfiltered', modelOut.sa_sql === '1=1');
check('model: superadmin sees the whole catalogue', modelOut.sa_all >= 9 && modelOut.sa_active >= 9);
check('model: superadmin can manage a global subject', modelOut.global_manageable_sa === true);
check('model: unknown subject id rejected', modelOut.unknown_find === null);
check('model: branch SQL limits scope', /IS NULL OR/.test(modelOut.branch_sql), modelOut.branch_sql);
check('model: branch sees global subjects', modelOut.global_visible_to_branch === true);
check('model: branch cannot manage global subjects', modelOut.global_manageable_branch === false);

/* ── D. Fixtures ──────────────────────────────────────────────────────── */
cleanup();
const fixture = lastJson(remotePhp(`
$conn->query("DELETE FROM admins WHERE username IN ('${ADMU}','${VIEWU}','${BRU}')");
$h=$conn->real_escape_string(password_hash('${ADMP}',PASSWORD_DEFAULT));
$pView=$conn->real_escape_string(json_encode(['modules'=>[
  'tickets'=>['view'=>1,'add'=>0,'edit'=>0,'delete'=>0,'export'=>0],
  'ticket_subjects'=>['view'=>1,'add'=>0,'edit'=>0,'delete'=>0]]]));
$pBranch=$conn->real_escape_string(json_encode(['modules'=>[
  'tickets'=>['view'=>1,'add'=>1,'edit'=>1,'delete'=>0,'export'=>0],
  'ticket_subjects'=>['view'=>1,'add'=>1,'edit'=>1,'delete'=>1]]]));
$ok1=$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${ADMU}','$h','superadmin','{}',NULL,0,0)");
$saId=$ok1?(int)$conn->insert_id:0;
$ok2=$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${VIEWU}','$h','support','$pView',1,0,0)");
$ok3=$conn->query("INSERT INTO admins (username,password,role,permissions,branch_id,balance,call_center_enabled)
  VALUES ('${BRU}','$h','manager','$pBranch',1,0,0)");
echo json_encode(['sa'=>$saId,'view'=>$ok2?'ok':'fail','branch'=>$ok3?'ok':'fail']),PHP_EOL;
`));
check('fixture superadmin created', fixture.sa > 0, 'id=' + fixture.sa);
check('fixture view-only admin created', fixture.view === 'ok');
check('fixture branch admin created', fixture.branch === 'ok');

const customer = lastJson(remotePhp(`
$r=$conn->query("SELECT c.id,c.username,c.full_name,c.branch_id FROM customers c
  WHERE c.username IS NOT NULL AND c.username<>'' AND c.branch_id>0 AND CHAR_LENGTH(c.username)>=6
  ORDER BY c.id LIMIT 1");
echo json_encode($r?$r->fetch_assoc():null),PHP_EOL;
`));
check('fixture customer available', !!customer && !!customer.username, customer && customer.username);

async function snap(p, name) {
  await p.evaluate(() => {
    document.querySelectorAll('*').forEach(el => { if (el.scrollTop > 0) el.scrollTop = 0; });
    window.scrollTo(0, 0);
  });
  await p.waitForTimeout(120);
  await p.screenshot({ path: path.join(SHOTS, name), fullPage: true });
}
async function login(p, user, pass) {
  await p.goto(BASE + '/index.php', { waitUntil: 'load' });
  await p.fill('input[name="username"]', user);
  await p.fill('input[name="password"]', pass);
  await Promise.all([
    p.waitForNavigation({ waitUntil: 'load' }),
    p.click('button[type="submit"], input[type="submit"]')
  ]);
}

/* ── E. Browser flows ─────────────────────────────────────────────────── */
(async () => {
  let browser = null;
  try {
    browser = await chromium.launch();
    const ctx = await browser.newContext({ viewport: { width: 1500, height: 1100 } });
    const p = await ctx.newPage();
    const pageErrors = [];
    p.on('pageerror', e => pageErrors.push(e.message));
    p.on('dialog', d => d.accept());
    await login(p, ADMU, ADMP);
    check('superadmin login succeeds', !p.url().includes('index.php'), p.url());

    /* Sidebar option — start on a ticket page so the accordion is expanded. */
    await p.goto(BASE + '/tickets.php', { waitUntil: 'load' });
    const group = p.locator('li.sb-item[data-sb-group="tickets"]');
    const subjectLink = group.locator('a.sb-sub-link[href="/isp-system/ticket_subjects.php"]');
    check('sidebar shows Ticket Subjects option',
      (await subjectLink.count()) === 1 && await subjectLink.isVisible());
    await subjectLink.click();
    await p.waitForLoadState('load');
    check('sidebar option opens the catalogue page', /ticket_subjects\.php/.test(p.url()), p.url());
    check('Tickets group stays expanded', await group.evaluate(e => e.classList.contains('open')));
    check('subjects sub-link is active', await subjectLink.evaluate(e => e.classList.contains('active')));

    let resp = await p.goto(BASE + '/ticket_subjects.php', { waitUntil: 'load' });
    check('catalogue page returns 200', resp.status() === 200, resp.status());
    check('catalogue heading present', (await p.locator('.em-page-head h2').innerText()).includes('Ticket Subjects'));
    check('four stat cards render', (await p.locator('.em-stat').count()) === 4);
    check('catalogue table renders seeded rows', (await p.locator('#tsubTable tbody tr[data-search]').count()) >= 9);
    check('seeded rows show global scope', (await p.locator('#tsubTable').innerText()).includes('All branches'));
    check('Add Subject button visible', (await p.locator('.em-head-acts button').count()) === 1);
    await snap(p, 'ticket_subjects_list.png');

    /* Dark mode on the fixture-free catalogue, before any E2E rows are added. */
    await p.evaluate(() => document.body.classList.add('dark'));
    await p.goto(BASE + '/ticket_subjects.php', { waitUntil: 'load' });
    await p.evaluate(() => document.body.classList.add('dark'));
    await snap(p, 'ticket_subjects_dark.png');
    check('dark mode keeps the catalogue readable', (await p.locator('#tsubTable').isVisible()));
    await p.evaluate(() => document.body.classList.remove('dark'));

    /* Add via shared popup */
    await p.click('.em-head-acts button.ts-btn--primary');
    check('add modal opens', await p.locator('#tsubModal.open').isVisible());
    check('add modal starts with empty id', (await p.locator('#f_id').inputValue()) === '0');
    await p.fill('#f_name', NAME_A);
    await p.fill('#f_description', 'E2E fixture subject');
    await p.selectOption('#f_default_priority', 'High');
    await p.fill('#f_sort_order', '777');
    await p.selectOption('#f_is_active', '1');
    await p.selectOption('#f_branch_id', '');
    await snap(p, 'ticket_subjects_add_modal.png');
    await Promise.all([p.waitForNavigation({ waitUntil: 'load' }), p.click('#tsubSave')]);
    check('add redirects with success', /ok=added/.test(p.url()), p.url());
    check('add shows success flash', (await p.locator('.em-flash.ok').innerText()).includes('added'));
    let row = subjectRow(NAME_A);
    check('add persists subject name', !!row && row.name === NAME_A);
    check('add persists description', !!row && row.description === 'E2E fixture subject');
    check('add persists suggested priority', !!row && row.default_priority === 'High');
    check('add persists sort order', !!row && parseInt(row.sort_order, 10) === 777);
    check('add persists active flag', !!row && parseInt(row.is_active, 10) === 1);
    check('add persists global scope', !!row && row.branch_id === null);
    const idA = row ? parseInt(row.id, 10) : 0;
    check('new subject id captured', idA > 0, 'id=' + idA);

    /* Duplicate rejected inline, values preserved */
    await p.click('.em-head-acts button.ts-btn--primary');
    await p.fill('#f_name', NAME_A);
    await p.fill('#f_description', 'duplicate attempt');
    await p.click('#tsubSave');
    await p.waitForLoadState('load');
    check('duplicate shows inline error', (await p.locator('.em-flash.err').innerText()).includes('already exists'));
    check('duplicate reopens modal', await p.locator('#tsubModal.open').isVisible());
    check('duplicate keeps typed name', (await p.locator('#f_name').inputValue()) === NAME_A);
    check('duplicate keeps typed description', (await p.locator('#f_description').inputValue()) === 'duplicate attempt');
    const dupCount = probe(`(int)$conn->query("SELECT COUNT(*) c FROM ticket_subjects WHERE name='${NAME_A}'")->fetch_assoc()['c']`);
    check('duplicate did not create a second row', dupCount === 1, 'count=' + dupCount);
    await p.click('.em-modal-x');

    /* Deep-link edit */
    resp = await p.goto(BASE + '/ticket_subjects.php?edit=' + idA, { waitUntil: 'load' });
    check('deep-link edit opens modal', await p.locator('#tsubModal.open').isVisible());
    check('deep-link prefills name', (await p.locator('#f_name').inputValue()) === NAME_A);
    check('deep-link prefills priority', (await p.locator('#f_default_priority').inputValue()) === 'High');
    check('deep-link prefills id', (await p.locator('#f_id').inputValue()) === String(idA));
    await snap(p, 'ticket_subjects_edit_modal.png');
    await p.fill('#f_name', NAME_B);
    await p.selectOption('#f_default_priority', 'Low');
    await p.fill('#f_sort_order', '5');
    await p.selectOption('#f_is_active', '0');
    await Promise.all([p.waitForNavigation({ waitUntil: 'load' }), p.click('#tsubSave')]);
    check('edit redirects with success', /ok=updated/.test(p.url()), p.url());
    row = subjectRow(NAME_B);
    check('edit persists new name', !!row && row.name === NAME_B);
    check('edit persists new priority', !!row && row.default_priority === 'Low');
    check('edit persists disabled flag', !!row && parseInt(row.is_active, 10) === 0);
    check('edit keeps the same row id', !!row && parseInt(row.id, 10) === idA);
    check('old subject name is gone', subjectRow(NAME_A) === null);

    /* Toggle */
    const rowB = p.locator('#tsubTable tbody tr', { hasText: NAME_B });
    check('disabled subject visible in catalogue', (await rowB.count()) === 1);
    check('disabled row shows Disabled pill', (await rowB.innerText()).includes('Disabled'));
    await Promise.all([p.waitForNavigation({ waitUntil: 'load' }), rowB.locator('button[name="toggle_subject"]').click()]);
    check('toggle redirects with success', /ok=toggled/.test(p.url()), p.url());
    check('toggle re-enables the subject', parseInt((subjectRow(NAME_B) || {}).is_active, 10) === 1);

    /* Delete refused while in use */
    const refTicket = lastJson(remotePhp(`
$c=$conn->query("SELECT id,branch_id FROM customers WHERE branch_id>0 LIMIT 1")->fetch_assoc();
$conn->query("INSERT INTO tickets (customer_id,subject,message,priority,status,branch_id,subject_id)
  VALUES (".(int)$c['id'].",'${TIX_PREFIX} reference','reference','Low','Open',".(int)$c['branch_id'].",${idA})");
echo json_encode(['id'=>(int)$conn->insert_id]),PHP_EOL;
`));
    check('fixture ticket references the subject', refTicket.id > 0, 'id=' + refTicket.id);
    await p.goto(BASE + '/ticket_subjects.php', { waitUntil: 'load' });
    const usageText = (await p.locator('#tsubTable tbody tr', { hasText: NAME_B }).locator('.tsub-usage').innerText()).trim();
    check('catalogue shows usage count', usageText === '1', usageText);
    await Promise.all([
      p.waitForNavigation({ waitUntil: 'load' }),
      p.locator('#tsubTable tbody tr', { hasText: NAME_B }).locator('button[name="delete_subject"]').click()
    ]);
    check('in-use delete is refused', /err=in_use/.test(p.url()), p.url());
    check('in-use delete explains the guard', (await p.locator('.em-flash.err').innerText()).includes('still use this subject'));
    check('in-use subject survives', subjectRow(NAME_B) !== null);

    /* Delete succeeds once unused */
    remotePhp(`
$conn->query("DELETE FROM ticket_replies WHERE ticket_id=${refTicket.id}");
$conn->query("DELETE FROM tickets WHERE id=${refTicket.id}");
echo "removed",PHP_EOL;
`);
    await p.goto(BASE + '/ticket_subjects.php', { waitUntil: 'load' });
    await Promise.all([
      p.waitForNavigation({ waitUntil: 'load' }),
      p.locator('#tsubTable tbody tr', { hasText: NAME_B }).locator('button[name="delete_subject"]').click()
    ]);
    check('unused delete succeeds', /ok=deleted/.test(p.url()), p.url());
    check('deleted subject is gone', subjectRow(NAME_B) === null);

    /* Subject used by the New Ticket picker */
    const pickerId = lastJson(remotePhp(`
$conn->query("INSERT INTO ticket_subjects (name,description,default_priority,is_active,sort_order,branch_id)
  VALUES ('${NAME_PICKER}','picker fixture','High',1,5,NULL)");
echo json_encode(['id'=>(int)$conn->insert_id]),PHP_EOL;
`)).id;
    check('picker fixture subject created', pickerId > 0, 'id=' + pickerId);

    resp = await p.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    check('new ticket page returns 200', resp.status() === 200);
    check('subject picker is a select', (await p.locator('select#tnSubject').count()) === 1);
    check('subject picker has managed options', (await p.locator('#tnSubject option[data-priority]').count()) >= 10);
    check('subject picker has global optgroup', (await p.locator('#tnSubject optgroup[label="General subjects"]').count()) === 1);
    check('subject picker offers custom option', (await p.locator('#tnSubject option[value="custom"]').count()) === 1);
    check('custom field hidden by default', !(await p.locator('#tnCustomWrap.open').isVisible()));
    await p.selectOption('#tnSubject', String(pickerId));
    check('selecting a subject suggests its priority', (await p.locator('#tnPrioritySuggest').innerText()).includes('High'));
    check('suggested priority checks High radio', await p.locator('input[name="priority"][value="High"]').isChecked());
    await p.selectOption('#tnSubject', 'custom');
    check('custom option reveals text field', await p.locator('#tnCustomWrap.open').isVisible());
    await p.selectOption('#tnSubject', String(pickerId));

    await p.fill('#tnSearch', customer.username);
    await p.waitForSelector('.ts-result', { timeout: 12000 });
    await p.locator('.ts-result', { hasText: customer.username }).first().click();
    await p.fill('#tnMessage', 'E2E subject picker verification.');
    await snap(p, 'ticket_subjects_picker.png');
    await Promise.all([p.waitForNavigation({ waitUntil: 'load' }), p.click('#tnSubmit')]);
    check('ticket created with a managed subject', /ticket_view\.php\?id=\d+&ok=created/.test(p.url()), p.url());
    const created = lastJson(remotePhp(`
$r=$conn->query("SELECT * FROM tickets WHERE subject='${NAME_PICKER}' ORDER BY id DESC LIMIT 1");
echo json_encode($r && $r->num_rows ? $r->fetch_assoc() : null),PHP_EOL;
`));
    check('created ticket stores the subject text', !!created && created.subject === NAME_PICKER);
    check('created ticket links to the catalogue', !!created && parseInt(created.subject_id, 10) === pickerId, created && created.subject_id);
    check('created ticket uses the suggested priority', !!created && created.priority === 'High');
    check('detail shows the chosen subject', (await p.locator('.tv-title').innerText()) === NAME_PICKER);

    await p.goto(BASE + '/tickets.php?subject=' + pickerId, { waitUntil: 'load' });
    check('queue subject filter finds the ticket', (await p.locator('#tsTicketTable').innerText()).includes(NAME_PICKER));
    const filteredRows = await p.locator('#tsTicketTable tbody tr').count();
    check('queue subject filter shows one row', filteredRows === 1, 'rows=' + filteredRows);
    check('subject filter select is selected', (await p.locator('select[name="subject"]').inputValue()) === String(pickerId));
    await snap(p, 'ticket_subjects_queue_filter.png');

    /* CSRF */
    const csrfResp = await ctx.request.post(BASE + '/ticket_subjects.php', {
      form: { save_subject: '1', id: '0', name: PREFIX + 'CSRF', default_priority: 'Low', is_active: '1', sort_order: '1', branch_id: '' }
    });
    check('POST without CSRF token is rejected', csrfResp.status() === 403, csrfResp.status());
    check('CSRF rejection writes nothing', subjectRow(PREFIX + 'CSRF') === null);

    check('no uncaught browser errors', pageErrors.length === 0, pageErrors.join(' | ') || 'clean');

    /* View-only admin */
    const vctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const vp = await vctx.newPage();
    await login(vp, VIEWU, VIEWP);
    resp = await vp.goto(BASE + '/ticket_subjects.php', { waitUntil: 'load' });
    check('view-only admin can open the catalogue', resp.status() === 200, resp.status());
    check('view-only admin sees no Add Subject button', (await vp.locator('.em-head-acts button').count()) === 0);
    check('view-only admin sees no edit buttons', (await vp.locator('.em-ib.edit').count()) === 0);
    check('view-only admin sees no delete buttons', (await vp.locator('.em-ib.del').count()) === 0);
    const viewToken = await vp.locator('#tsubForm input[name="csrf_token"]').inputValue();
    check('view-only form exposes a CSRF token', !!viewToken);
    const viewPost = await vctx.request.post(BASE + '/ticket_subjects.php', {
      form: { csrf_token: viewToken, save_subject: '1', id: '0', name: PREFIX + 'FORBIDDEN', default_priority: 'Low', is_active: '1', sort_order: '1', branch_id: '' }
    });
    const viewBody = await viewPost.text();
    check('view-only save is denied by permission, not CSRF',
      viewPost.status() === 403 && /Access Denied|permission to add/i.test(viewBody), viewPost.status());
    check('view-only save writes nothing', subjectRow(PREFIX + 'FORBIDDEN') === null);
    await vctx.close();

    /* Branch admin: global read-only, own branch manageable, other branch hidden */
    const branchSubjectId = lastJson(remotePhp(`
$conn->query("INSERT INTO ticket_subjects (name,description,default_priority,is_active,sort_order,branch_id)
  VALUES ('${PREFIX}Branch1','branch scoped','Medium',1,3,1)");
$b1=(int)$conn->insert_id;
$conn->query("INSERT INTO ticket_subjects (name,description,default_priority,is_active,sort_order,branch_id)
  VALUES ('${PREFIX}Branch6','other branch','Medium',1,4,6)");
$b6=(int)$conn->insert_id;
echo json_encode(['b1'=>$b1,'b6'=>$b6]),PHP_EOL;
`));
    const bctx = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const bp = await bctx.newPage();
    await login(bp, BRU, BRP);
    resp = await bp.goto(BASE + '/ticket_subjects.php', { waitUntil: 'load' });
    check('branch admin can open the catalogue', resp.status() === 200, resp.status());
    const branchBody = await bp.locator('#tsubTable').innerText();
    check('branch admin sees global subjects', branchBody.includes('All branches'));
    check('branch admin sees own-branch subject', branchBody.includes(PREFIX + 'Branch1'));
    check('branch admin cannot see other-branch subject', !branchBody.includes(PREFIX + 'Branch6'));
    const ownRow = bp.locator('#tsubTable tbody tr', { hasText: PREFIX + 'Branch1' });
    check('branch admin can edit own-branch subject', (await ownRow.locator('.em-ib.edit').count()) === 1);
    const globalRow = bp.locator('#tsubTable tbody tr', { hasText: 'No Internet' });
    check('branch admin cannot edit global subject', (await globalRow.locator('.em-ib.edit').count()) === 0);
    check('global row is marked read only', (await globalRow.innerText()).includes('Read only'));
    const branchToken = await bp.locator('#tsubForm input[name="csrf_token"]').inputValue();
    check('branch form exposes a CSRF token', !!branchToken);
    const cross = await bctx.request.post(BASE + '/ticket_subjects.php', {
      form: { csrf_token: branchToken, toggle_subject: '1', id: String(branchSubjectId.b6) }
    });
    const crossBody = await cross.text();
    check('cross-branch toggle is rejected', /err=not_manageable/.test(cross.url()) || /outside your editable scope/i.test(crossBody), cross.status());
    check('cross-branch toggle cannot change another branch', (() => {
      const r = subjectRow(PREFIX + 'Branch6');
      return !!r && parseInt(r.is_active, 10) === 1;
    })(), cross.status());

    const branchAddResp = await bp.goto(BASE + '/ticket_new.php', { waitUntil: 'load' });
    check('branch admin can open New Ticket', branchAddResp.status() === 200, branchAddResp.status());
    const branchOptions = (await bp.locator('#tnSubject option').allTextContents()).join(' | ');
    check('branch picker includes own-branch subject', branchOptions.includes(PREFIX + 'Branch1'));
    check('branch picker excludes other-branch subject', !branchOptions.includes(PREFIX + 'Branch6'));
    await bctx.close();

  } finally {
    if (browser) await browser.close();
    console.log('\nCLEANUP ' + cleanup());
    const final = state();
    const keys = ['admins', 'tickets', 'ticket_replies', 'ticket_subjects', 'customers', 'plans', 'nas', 'olts', 'splitters', 'branches'];
    for (const k of keys) check('baseline restored: ' + k, final[k] === baseline[k], baseline[k] + ' -> ' + final[k]);
    check('no fixture subjects remain', final.zz_subjects === 0);
    check('no fixture tickets remain', final.zz_tickets === 0);
    check('no fixture admins remain', final.zz_admins === 0);

    const lint = sshCmd("echo 'Enter!@#$' | sudo -S -- bash -c 'cd /var/www/html/isp-system && for f in ticket_subjects.php ticket_new.php tickets.php includes/ticket_subjects.php includes/permissions_catalogue.php includes/sidebar.php deploy/migrate_ticket_subjects.php; do php -l $f >/dev/null 2>&1 || echo BAD:$f; done; echo LINT_DONE' 2>/dev/null");
    check('deployed PHP files lint clean', !lint.includes('BAD:') && lint.includes('LINT_DONE'));
  }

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
