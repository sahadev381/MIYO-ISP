/**
 * Move the per-container table-rule builder to after the $rules array is
 * defined. It had been inserted straight after the $TABLES array, which is
 * before $rules exists — PHP would have warned and dropped the rules.
 */
const fs = require('fs');
const path = require('path');

const FILE = path.resolve(__dirname, '..', '..', 'app', 'includes', 'design_extra.php');
const lines = fs.readFileSync(FILE, 'utf8').split('\n');

/* 1. cut the misplaced block */
const start = lines.findIndex(l => /the table rules apply to every table container/.test(l));
if (start < 0) { console.error('block not found'); process.exit(1); }
let end = start;
while (end < lines.length && !/^\s*\}\s*$/.test(lines[end])) end++;
end++;                                   /* the closing brace of the foreach */
const block = lines.splice(start, end - start + 1);
console.log(`moved a block of ${block.length} line(s)`);

/* 2. put it back, after the $rules array and before $line = ... */
const at = lines.findIndex(l => /^\s*\$line\s*=\s*'var\(--ds-table-border/.test(l));
if (at < 0) { console.error('$line anchor not found'); process.exit(1); }
lines.splice(at, 0, ...block, '');

fs.writeFileSync(FILE, lines.join('\n'));
console.log('design_extra.php: the table rules are now built after $rules exists');
