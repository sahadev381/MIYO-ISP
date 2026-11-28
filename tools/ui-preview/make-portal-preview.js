/**
 * Regenerate the customer-portal preview from the real files, so it always
 * reflects what the product actually renders: the shell comes from
 * includes/user-header.php, the page body from customer/dashboard.php, and
 * the stylesheets are the ones the portal loads.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const OUT = path.resolve(__dirname, 'portal.html');
const DARK = process.argv.includes('--dark');

const header = fs.readFileSync(path.join(ROOT, 'includes', 'user-header.php'), 'utf8');
const dash = fs.readFileSync(path.join(ROOT, 'customer', 'dashboard.php'), 'utf8');

/* the shell: from <aside class="cp-sidebar"> to the end of the topbar */
const shellStart = header.indexOf('<aside class="cp-sidebar"');
const shellEnd = header.indexOf('<main class="cp-main"');
if (shellStart < 0 || shellEnd < 0) throw new Error('shell markers not found in user-header.php');
let shell = header.slice(shellStart, shellEnd);

/* the page body: everything inside <main class="cp-main"> */
const mainStart = dash.indexOf('<div class="cp-page-header">');
const body = dash.slice(mainStart);

/* PHP is not executed here, so the loops and echoes are stubbed out. The
   markup that is real HTML — the cards, the rows, the buttons — survives.
   Both `<?php … ?>` and the short `<?= … ?>` have to go, or the raw
   expressions end up printed on the page. */
function stubPhp(s) {
  return s.replace(/<\?php[\s\S]*?\?>/g, '')
          .replace(/<\?=[\s\S]*?\?>/g, '');
}
shell = stubPhp(shell);
const bodyHtml = stubPhp(body);

/* the page's own <style> blocks */
const styles = [...header.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]).join('\n')
            + [...dash.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]).join('\n');

const html = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ISP Portal</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="../../app/assets/css/ds/tokens.css">
<link rel="stylesheet" href="../../app/assets/css/ds/base.css">
<link rel="stylesheet" href="../../app/assets/css/ds/classic.css?v=2">
<link rel="stylesheet" href="../../app/assets/css/user-theme.css">
<style>${styles}</style>
</head>
<body${DARK ? ' class="dark"' : ''}>
${shell}
<main class="cp-main" id="cpMain">
${bodyHtml}
</main>
</body>
</html>
`;

fs.writeFileSync(OUT, html);
console.log(`wrote ${OUT} (${DARK ? 'dark' : 'light'}), ${html.length} bytes`);
