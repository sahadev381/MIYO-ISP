/**
 * Page preview generator.
 *
 * Takes a PHP page and renders it as static HTML with the real design-system
 * stylesheets, so a page can be inspected in the browser without PHP, MySQL
 * or a web server. Used to check the sweep across every page.
 *
 *   node tools/ui-preview/make-preview.js <page.php> <out.html> [--dark] [--src=dir]
 *
 * --src=dir reads the page from that directory instead (used to compare a
 * page before and after a change, using the sweep backup).
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const PREV = path.resolve(__dirname);

const pageArg = process.argv[2];
const outArg = process.argv[3];
if (!pageArg || !outArg) {
  console.error('usage: node make-preview.js <page.php> <out.html> [--dark] [--src=dir]');
  process.exit(1);
}
const dark = process.argv.includes('--dark');
const srcArg = (process.argv.find(a => a.startsWith('--src=')) || '').slice(6);
const srcRoot = srcArg ? path.resolve(srcArg) : ROOT;

const rel = pageArg.replace(/\\/g, '/');
let src;
if (srcRoot === ROOT) {
  src = fs.readFileSync(path.join(ROOT, rel), 'utf8');
} else {
  /* backup files were written as <rel with / and \ replaced by _> */
  const key = rel.replace(/[\\/]/g, '_');
  src = fs.readFileSync(path.join(srcRoot, key), 'utf8');
}

/* ── the page's own stylesheets ── */
const styles = [...src.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]).join('\n');

/* ── the page's markup: everything after the last PHP close tag before the
      footer include, minus the PHP blocks ── */
let body = src;
const footerAt = body.search(/include\s*\(?\s*['"].*footer\.php/);
if (footerAt > 0) body = body.slice(0, footerAt);
/* strip PHP blocks, keeping the HTML between them */
body = body.replace(/<\?[\s\S]*?\?>/g, '');
/* the page usually opens <div class="main" role="main"> ... we keep from there */
const mainAt = body.search(/<div class="main["'\s>]/);
if (mainAt >= 0) body = body.slice(mainAt);
body = body.replace(/<\?[\s\S]*?\?>/g, '');
/* drop the whole shell the page might include in markup */
body = body.replace(/<div class="layout">[\s\S]*?<!-- MAIN -->/, '');
/* close the main div we opened */
body += '\n</div>\n';

const shellHtml = fs.readFileSync(path.join(PREV, 'index.html'), 'utf8');
const shell = shellHtml.slice(shellHtml.indexOf('<div class="layout">'), shellHtml.indexOf('<!-- MAIN -->'));

const html = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>${rel}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
<link rel="stylesheet" href="../../app/assets/css/theme.css">
<link rel="stylesheet" href="../../app/assets/css/forms.css">
<link rel="stylesheet" href="../../app/assets/css/media.css">
<link rel="stylesheet" href="../../app/assets/css/ds/tokens.css">
<link rel="stylesheet" href="../../app/assets/css/ds/base.css">
<link rel="stylesheet" href="../../app/assets/css/ds/shell.css?v=1">
<link rel="stylesheet" href="../../app/assets/css/ds/layout.css">
<link rel="stylesheet" href="../../app/assets/css/ds/components.css">
<link rel="stylesheet" href="../../app/assets/css/ds/utilities.css">
<link rel="stylesheet" href="../../app/assets/css/ds/skin.css">
<link rel="stylesheet" href="../../app/assets/css/ds/classic.css?v=2">
<style>${styles}</style>
</head>
<body${dark ? ' class="dark"' : ''}>
<div class="ds-backdrop"></div>
${shell}
${body}
</div>
</body>
</html>
`;

fs.writeFileSync(outArg, html);
console.log(`wrote ${outArg}  (${rel}${srcRoot !== ROOT ? ' from ' + srcRoot : ''}${dark ? ', dark' : ''})`);
