/**
 * Extend the Design System editor's table-layout options to every surface
 * that shows a table.
 *
 * The options were written against `.main table` only, so the customer
 * portal and the cashdesk kept whatever table layout the administrator had
 * chosen for the admin shell. The cashdesk and the portal now load the
 * editor's CSS too; this makes its table rules match them.
 *
 * Line-based, because the rules array is aligned by hand.
 */
const fs = require('fs');
const path = require('path');

const FILE = path.resolve(__dirname, '..', '..', 'app', 'includes', 'design_extra.php');

const lines = fs.readFileSync(FILE, 'utf8').split('\n');

/* 1. drop the per-$T table rules from the array */
const first = lines.findIndex(l => /'t_font_size'/.test(l));
const last = lines.findIndex(l => /'t_pad_x'/.test(l));
if (first < 0 || last < first) { console.error('table rules not found'); process.exit(1); }
const removed = lines.splice(first, last - first + 1);
console.log(`removed ${removed.length} table rule line(s)`);

/* 2. replace the single $T with the list of table containers */
const tAt = lines.findIndex(l => /^\s*\$T\s+= '/.test(l));
if (tAt < 0) { console.error('$T not found'); process.exit(1); }
lines.splice(tAt, 1,
  '    /* Every surface that shows a table has to follow the table-layout',
  '       options - the admin shell, the customer portal and the cashdesk.',
  '       They used to be written against `.main table` only, so the portal',
  '       and the cashdesk kept the layout the administrator had chosen for',
  '       somebody else. */',
  '    $TABLES = [',
  "        '.main table:not(.ds-prev-table):not(.ct-table)',",
  "        '.cp-main table:not(.ds-prev-table)',",
  "        '.cd-wrap table:not(.ds-prev-table)',",
  '    ];');

/* 3. build the table rules per container, right after the array */
const arrEnd = lines.findIndex((l, i) => i > tAt && /^\s*\];\s*$/.test(l));
if (arrEnd < 0) { console.error('array end not found'); process.exit(1); }
lines.splice(arrEnd + 1, 0,
  '    /* the table rules apply to every table container */',
  '    foreach ($TABLES as $T) {',
  '        $rules[\'t_font_size:\' . $T]   = [[$T, "$T td"], \'font-size:{v}px !important\'];',
  '        $rules[\'t_head_size:\' . $T]   = [["$T thead th"], \'font-size:{v}px !important\'];',
  '        $rules[\'t_head_weight:\' . $T] = [["$T thead th"], \'font-weight:{v} !important\'];',
  '        $rules[\'t_head_case:\' . $T]   = [["$T thead th"], \'text-transform:{v} !important\'];',
  '        $rules[\'t_pad_y:\' . $T]       = [["$T th", "$T td"], \'padding-top:{v}px !important;padding-bottom:{v}px !important\'];',
  '        $rules[\'t_pad_x:\' . $T]       = [["$T th", "$T td"], \'padding-left:{v}px !important;padding-right:{v}px !important\'];',
  '    }');

fs.writeFileSync(FILE, lines.join('\n'));
console.log('design_extra.php: table-layout options now reach all three surfaces');
