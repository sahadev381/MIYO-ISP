<?php
$p = __DIR__ . '/../../app/includes/user-header.php';
$s = file_get_contents($p);
$old = "        <!-- Theme toggle -->\n        <button class=\"cp-icon-btn\" id=\"themeToggle\" title=\"Toggle theme\">";
$new = "        <!-- Language switcher -->\n"
     . "        <div style=\"display:inline-flex;align-items:center;gap:4px;margin-right:6px;\">\n"
     . "            <a href=\"?lang=en\" style=\"font-size:11px;font-weight:700;padding:3px 7px;border-radius:6px;text-decoration:none;color:var(--ds-ink-3);<?= lang_locale()==='en'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>\">EN</a>\n"
     . "            <a href=\"?lang=ne\" style=\"font-size:11px;font-weight:700;padding:3px 7px;border-radius:6px;text-decoration:none;color:var(--ds-ink-3);<?= lang_locale()==='ne'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>\">NE</a>\n"
     . "        </div>\n"
     . "        <!-- Theme toggle -->\n        <button class=\"cp-icon-btn\" id=\"themeToggle\" title=\"Toggle theme\">";
if (strpos($s, $old) !== false) {
    $s = str_replace($old, $new, $s);
    file_put_contents($p, $s);
    echo "done\n";
} else {
    echo "NOT FOUND\n";
}