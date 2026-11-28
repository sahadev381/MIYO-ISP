/**
 * Config-key audit: find every system_config key the product writes, and
 * check that something actually reads it.
 *
 * A settings row that is saved but never read is a feature that does not
 * exist — the AI Assistant switch was one of these. This sweeps the whole
 * app for quoted keys near system_config usage, then reports each key's
 * writers and readers.
 *
 * Keys reached indirectly (notify_defaults() builds 'notify_ev_<event>_on'
 * at runtime, design keys are read by name inside loops) are whitelisted by
 * prefix rather than by exact string.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');

function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (/\.php$/.test(e.name)) out.push(p);
  }
  return out;
}

const files = walk(ROOT).map(f => path.relative(ROOT, f).replace(/\\/g, '/'));

/* collect quoted strings that look like config keys */
const keys = new Map();   /* key -> {writers:Set, readers:Set} */
for (const rel of files) {
  const src = fs.readFileSync(path.join(ROOT, rel), 'utf8');
  const isWriter = /system_config\s*\(\s*config_key|INSERT INTO system_config|ON DUPLICATE KEY UPDATE|notify_set\s*\(/.test(src)
                && true;
  const writes = /INSERT INTO system_config|UPDATE system_config|ON DUPLICATE KEY UPDATE|notify_set\s*\(/.test(src);
  const reads  = /SELECT config_key|FROM system_config|notify_defaults|notify_settings/.test(src);

  for (const m of src.matchAll(/['"]([a-z][a-z0-9_]{3,40})['"]/g)) {
    const k = m[1];
    if (!/^([a-z]+_){0,3}[a-z0-9]+$/.test(k)) continue;
    if (!keys.has(k)) keys.set(k, { writers: new Set(), readers: new Set() });
    if (writes) keys.get(k).writers.add(rel);
    if (reads)  keys.get(k).readers.add(rel);
  }
}

/* keys written somewhere — the candidates for dead switches */
const WROTE = [...keys.entries()].filter(([k, v]) => v.writers.size > 0);

/* prefixes that are read dynamically — a per-key reader string is not
   required for these (module_* is built as 'module_'.$key at runtime). */
const DYNAMIC = [/^notify_/, /^ds_/, /^theme_/, /^license_/, /^module_/];

console.log('config keys WRITTEN by the product, and whether anything reads them\n');
let dead = 0;
for (const [k, v] of WROTE.sort()) {
  if (DYNAMIC.some(r => r.test(k))) continue;
  /* a reader is a file that mentions the key AND reads system_config,
     and is not one of its writers */
  const readers = [...v.readers].filter(r => !v.writers.has(r));
  const readDirect = readers.length > 0;
  if (!readDirect) {
    dead++;
    console.log(`  DEAD?  ${k.padEnd(30)} written by ${[...v.writers].join(', ')}`);
  }
}
if (!dead) console.log('  (none — every statically-written key has a reader)');
console.log(`\n${dead} key(s) with no direct reader`);
console.log('\nnotify_*/ds_*/theme_*/license_* keys excluded: read dynamically.');
