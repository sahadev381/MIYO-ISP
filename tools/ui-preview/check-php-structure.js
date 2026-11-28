// Structural check for the files edited by hand (no PHP binary here):
//   - PHP open/close tags balance
//   - if():endif / foreach():endforeach pairs balance
//   - braces balance inside PHP blocks
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');

/* Every .php in the app (vendor/deploy excluded) plus hand-written JS.
   deploy/ holds test harnesses with deliberately loose formatting — they are
   not shipped runtime code. */
function walk(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name === 'vendor' || e.name === 'deploy' || e.name === 'node_modules') continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (/\.php$/.test(e.name)) out.push(p);
  }
  return out;
}
const FILES = walk(ROOT).map(f => path.relative(ROOT, f).replace(/\\/g, '/'))
  .concat(['assets/js/chat.js']);

let bad = 0;

/* ── alternative-syntax scanner ────────────────────────────────────────────
   Counts `if(...):` / `while(...):` / `foreach(...):` headers and their
   `endif;` / `endwhile;` / `endforeach;` / `endfor;` terminators.
   Colons are classified with context, not position:
     - inside strings or comments → text
     - closing a ternary `? … :` (LIFO stack, `??` and `?->` excluded) → ternary
     - inside a call with no ternary open (named arguments) → ignored
     - at statement level with a `if/while/foreach` keyword in front of the
       condition that just closed → a block header
   `else:` / `elseif(...):` / `case:` / `default:` / `Foo::` add no header,
   because they share their if's terminator or need none. */
function scanAltSyntax(src) {
  const headers = [], ends = [], braces = [];
  let ob = 0, cb = 0;
  let php = false;             /* PHP mode vs HTML mode */
  let inStr = null, lineC = false, blockC = false;
  let heredoc = null;          /* heredoc/nowdoc terminator id */
  let depth = 0;               /* paren depth */
  const tern = [];             /* open ternary `?`s (LIFO) */
  const kwStack = [];          /* word before each `(` */
  let lastWord = '';           /* word in front of the current char */
  let expectColon = null;      /* {kw} — a depth-0 `(...)` just closed */
  let word = '';
  const lineAt = idx => src.slice(0, idx).split('\n').length;

  /* Blocks (if(): endif;) legitimately span `?> … <?php` — the state below
     persists across the HTML gap, only strings/comments reset there. */
  for (let i = 0; i < src.length; i++) {
    const c = src[i], n = src[i + 1];

    if (!php) {
      if (c === '<' && (src.slice(i, i + 5) === '<?php' || src.slice(i, i + 4) === '<?=')) {
        php = true;
        i += (src[i + 2] === 'p' ? 4 : 2) - 1;
        lineC = blockC = false;
        inStr = null;          /* a segment cannot end mid-string in valid php */
        word = '';
        lastWord = '';
        expectColon = null;
      }
      continue;
    }

    if (heredoc !== null) {
      /* heredoc ends at a line that is (optionally indented) the id;
         `?>` inside a heredoc does NOT leave PHP mode. */
      if (c === '\n') {
        const m = /^[\t ]*([A-Za-z_][A-Za-z0-9_]*)/.exec(src.slice(i + 1));
        if (m && m[1] === heredoc) { heredoc = null; }
      }
      continue;
    }
    if (lineC) { if (c === '\n') lineC = false; continue; }
    if (blockC) { if (c === '*' && n === '/') { blockC = false; i++; } continue; }
    if (inStr) {
      if (c === '\\') { i++; continue; }
      if (c === inStr) inStr = null;
      continue;
    }
    if (c === '?' && n === '>') { php = false; i++; continue; }   /* close tag */
    if (c === '/' && n === '/') { lineC = true; i++; continue; }
    if (c === '/' && n === '*') { blockC = true; i++; continue; }
    if (c === '"' || c === "'") { inStr = c; continue; }
    if (c === '<' && n === '<' && src[i + 2] === '<') {
      const m = /^<<<[\t ]*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\1\r?\n/.exec(src.slice(i));
      if (m) { heredoc = m[2]; i += m[0].length - 1; continue; }
    }

    if (/[A-Za-z0-9_$]/.test(c)) {
      /* a NEW word starting between a depth-0 `)` and its `:` means the
         colon is not an alt-syntax one (e.g. `if ($x) Foo::bar();`). */
      if (!word) expectColon = null;
      word += c; lastWord = word; continue;
    }

    /* a word just ended */
    if (word) {
      if (depth === 0 && !tern.length
          && /^(endif|endwhile|endforeach|endfor|endswitch)$/.test(word)) {
        ends.push({ line: lineAt(i), word });
      }
      word = '';
    }

    if (c === ' ' || c === '\t' || c === '\n' || c === '\r') continue;

    if (c === '(') { depth++; kwStack.push(lastWord); expectColon = null; continue; }
    if (c === ')') {
      depth--;
      const kw = kwStack.pop() ?? '';
      if (depth === 0) expectColon = { kw };   /* the word before its `(` */
      continue;
    }

    if (c === '?') {
      if (n === '?') { i++; continue; }                    /* null-coalesce */
      if (n === '>') { continue; }                         /* nullsafe ?-> */
      if (/[A-Za-z0-9_]/.test(n ?? '')) { continue; }      /* nullable type ?array */
      tern.push(1);
      expectColon = null;
      continue;
    }

    if (c === ':') {
      if (tern.length) { tern.pop(); continue; }           /* ternary colon */
      if (depth > 0) continue;                             /* named argument */
      if (expectColon && /^(if|while|foreach|for|switch)$/.test(expectColon.kw)) {
        headers.push({ line: lineAt(i), kw: expectColon.kw });
      }
      /* elseif/else share their if's terminator; everything else needs none */
      expectColon = null;
      continue;
    }

    if (c === '{') { braces.push({ line: lineAt(i), brace: '{' }); ob++; }
    else if (c === '}') { braces.push({ line: lineAt(i), brace: '}' }); cb++; }
    expectColon = null;
  }
  return { headers, ends, braces, ob, cb };
}
for (const rel of FILES) {
  const src = fs.readFileSync(path.join(ROOT, rel), 'utf8');

  const open  = (src.match(/<\?php|<\?=/g) || []).length;
  const close = (src.match(/\?>/g) || []).length;
  /* A file may legitimately end in PHP mode (no closing ?>), so only an
     unmatched closing tag, or an open tag that is never closed at all, is
     a problem. */
  const lastOpen  = src.lastIndexOf('<?');
  const lastClose = src.lastIndexOf('?>');
  const endsInPhp = lastOpen > lastClose;

  /* Alternative control syntax — a real scan, not a regex: colon semantics
     need context (a `:` is a ternary colon when a `?` is open at the same
     paren depth, a named-argument colon inside a call, or a control colon
     that opens an if/while/foreach block ending in endif/endwhile/…). */
  const scan = scanAltSyntax(src);

  const probs = [];
  if (close > open) probs.push(`php tags ${open}/${close}`);
  if (open > close && !endsInPhp) probs.push(`php tags ${open}/${close}`);
  if (scan.headers.length !== scan.ends.length) {
    probs.push(`if():endif ${scan.headers.length}/${scan.ends.length}`);
  }
  if (scan.ob !== scan.cb) probs.push(`braces ${scan.ob}/${scan.cb}`);

  if (probs.length) {
    bad++;
    console.log(`  ${rel}\n     ${probs.join('; ')}`);
    if (scan.headers.length !== scan.ends.length) {
      const hs = scan.headers.map(h => h.line).join(',');
      const es = scan.ends.map(e => e.line).join(',');
      console.log(`     headers@ ${hs}`);
      console.log(`     ends@    ${es}`);
    }
    if (scan.ob !== scan.cb) {
      console.log(`     braces@ ${scan.braces.map(b => b.line + b.brace).join(',')}`);
    }
  }
  else console.log(`  ${rel.padEnd(26)} ok`);
}
console.log(bad ? `\n${bad} file(s) with a problem` : '\nall files balanced');
