/**
 * Feature wiring check.
 *
 * A setting that is written but never read is a feature that does not
 * exist. This traces each configurable switch to the place that honours
 * it — the UI, the endpoint, or nothing at all.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');

function read(rel) { return fs.readFileSync(path.join(ROOT, rel), 'utf8'); }
function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (/\.(php|js)$/.test(e.name)) out.push(p);
  }
  return out;
}

const files = walk(ROOT).map(f => path.relative(ROOT, f).replace(/\\/g, '/'));

/* [setting key, written by, where it must be read, the call that reads it] */
const SWITCHES = [
  ['ai_enabled',       'ai_settings.php',      ['includes/user-header.php', 'customer/chat_api.php'], 'ai_enabled'],
  ['ai_greeting',      'ai_settings.php',      ['includes/user-header.php', 'assets/js/chat.js'], 'ai_greeting'],
  ['notify_enabled',   'notification_settings.php', ['includes/notify.php'], 'notify_enabled'],
  ['notify_ev_renew_on', 'notification_settings.php', ['includes/notify.php'], 'notify_ev_renew_on'],
  ['design_system',    'design-system.php',    ['includes/design_system.php', 'includes/header.php', 'includes/user-header.php', 'cashdesk/header.php'], 'ds_render_custom_css'],
  ['ds_extra',         'design-system.php',    ['includes/design_extra.php', 'includes/header.php', 'includes/user-header.php', 'cashdesk/header.php'], 'dsx_render_css'],
];

console.log('setting              written by                 honoured by');
console.log('-'.repeat(78));
let dead = 0;
for (const [key, writer, readers, call] of SWITCHES) {
  const hits = [];
  for (const r of readers) {
    const src = read(r);
    if (src.includes(key) || src.includes(call)) hits.push(r);
  }
  const ok = hits.length > 0;
  if (!ok) dead++;
  console.log(`${key.padEnd(20)} ${writer.padEnd(25)} ${ok ? hits.join(', ') : '*** NOTHING READS IT ***'}`);
}

console.log(`\n${dead} setting(s) with no reader`);
