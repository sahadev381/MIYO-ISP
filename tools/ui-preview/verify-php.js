// PHP integrity check: every file must still have balanced <?php / ?> and
// the same number of PHP blocks it started with. The sweep only rewrote CSS
// text inside <style> blocks, so nothing should have moved — this proves it.
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const BACKUP = path.resolve(process.env.TEMP || '.', 'isp-token-sweep-backup');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name.endsWith('.php')) out.push(p);
  }
  return out;
}

const count = (s, re) => (s.match(re) || []).length;
let checked = 0, bad = [];

for (const f of walk(ROOT)) {
  const rel = path.relative(ROOT, f).replace(/\\/g, '/');
  const key = rel.replace(/[\\/]/g, '__').replace(/[^a-zA-Z0-9._-]/g, '_');
  const bak = path.join(BACKUP, key);
  if (!fs.existsSync(bak)) continue;
  checked++;

  const now = fs.readFileSync(f, 'utf8');
  const old = fs.readFileSync(bak, 'utf8');

  const openN = count(now, /<\?php|<\?=/g), closeN = count(now, /\?>/g);
  const openO = count(old, /<\?php|<\?=/g), closeO = count(old, /\?>/g);
  if (openN !== openO || closeN !== closeO) {
    bad.push(`${rel}: php tags ${openO}/${closeO} -> ${openN}/${closeN}`);
  }
  if (count(now, /<style/g) !== count(old, /<style/g)) {
    bad.push(`${rel}: <style> count changed`);
  }
  /* nothing outside a <style> block may have changed */
  const strip = s => s.replace(/(<style[^>]*>)([\s\S]*?)(<\/style>)/gi, '$1$3');
  if (strip(now) !== strip(old)) {
    bad.push(`${rel}: content OUTSIDE a <style> block changed`);
  }
}

console.log(`swept files checked against their backup: ${checked}`);
if (!bad.length) {
  console.log('  every file: same PHP tags, same <style> count, nothing outside <style> changed');
} else {
  console.log(`\nPROBLEMS (${bad.length}):`);
  bad.forEach(b => console.log('  ' + b));
}
