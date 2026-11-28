/**
 * Rebuild the cashdesk preview from the real files: the shell comes from
 * cashdesk/header.php, the page from cashdesk/index.php, the stylesheets
 * are the ones the cashdesk loads.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', 'app');
const OUT = path.resolve(__dirname, 'cashdesk.html');

const header = fs.readFileSync(path.join(ROOT, 'cashdesk', 'header.php'), 'utf8');
const index = fs.readFileSync(path.join(ROOT, 'cashdesk', 'index.php'), 'utf8');

/* the shell: from <nav class="cd-top"> to the end of the file */
const navStart = header.indexOf('<nav class="cd-top">');
const nav = header.slice(navStart).replace(/<\?php[\s\S]*?\?>/g, '').replace(/<\?=[\s\S]*?\?>/g, 'Rs 0');

/* the page body: everything after the last include in index.php */
const bodyStart = index.search(/<div class="cd-wrap"/);
let body = bodyStart >= 0 ? index.slice(bodyStart) : index;

/* A PHP expression inside a style="" attribute is part of the CSS — a
   ternary that picks a colour. Replacing it with text would break the
   declaration, so inside style attributes it becomes a valid colour token
   and everywhere else it becomes placeholder text. */
body = body.replace(/style="([^"]*)"/g, (m, v) => `style="${v.replace(/<\?=[\s\S]*?\?>/g, 'var(--ds-brand)')}"`);
body = body.replace(/<\?php[\s\S]*?\?>/g, '').replace(/<\?=[\s\S]*?\?>/g, 'Rs 0');

/* the page's own <style> blocks */
const styles = [...header.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]).join('\n')
            + [...index.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(m => m[1]).join('\n');

const html = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>CashDesk</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<link rel="stylesheet" href="../../app/assets/css/ds/tokens.css">
<link rel="stylesheet" href="../../app/assets/css/ds/base.css">
<link rel="stylesheet" href="../../app/assets/css/ds/classic.css?v=2">
<style>${styles}</style>
</head>
<body>
${nav}
${body}
</body>
</html>
`;

fs.writeFileSync(OUT, html);
console.log(`wrote ${OUT} (${html.length} bytes)`);
