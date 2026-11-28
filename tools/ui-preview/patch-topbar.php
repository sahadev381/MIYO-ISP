<?php
$p = __DIR__ . '/../../app/includes/topbar.php';
$enc = new \Exception(''); // placeholder
$s = file_get_contents($p);
$old = "        <!-- Profile. No aria-label:";
$new = "        <!-- Language switcher -->\n"
     . "        <div class=\"lang-switch\" style=\"display:inline-flex;align-items:center;gap:4px;margin-right:8px;\">\n"
     . "            <a href=\"?lang=en\" style=\"font-size:11px;font-weight:700;padding:4px 8px;border-radius:6px;text-decoration:none;color:var(--text-secondary);<?= lang_locale()==='en'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>\">EN</a>\n"
     . "            <a href=\"?lang=ne\" style=\"font-size:11px;font-weight:700;padding:4px 8px;border-radius:6px;text-decoration:none;color:var(--text-secondary);<?= lang_locale()==='ne'?'background:var(--ds-brand-soft);color:var(--ds-brand);':'' ?>\">NE</a>\n"
     . "        </div>\n\n"
     . "        <!-- Profile. No aria-label:";
if (strpos($s, $old) !== false) {
    $s = str_replace($old, $new, $s);
    file_put_contents($p, $s);
    echo "done\n";
} else {
    echo "NOT FOUND\n";
}