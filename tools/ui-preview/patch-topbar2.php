<?php
$p = __DIR__ . '/../../app/includes/topbar.php';
$s = file_get_contents($p);
$old = "        <?php endif; ?>\n\n        <!-- Bell -->";
$new = "        <?php endif; ?>\n\n"
     . "        <!-- Quick actions (Splynx-style) -->\n"
     . "        <?php if (canEdit('customers')): ?>\n"
     . "        <a href=\"/isp-system/renew.php\" class=\"btn btn-secondary topbar-cta\" style=\"padding:6px 12px;font-size:12.5px;\" title=\"Renew a customer\">\n"
     . "            <i class=\"fa fa-bolt\" aria-hidden=\"true\"></i>\n"
     . "            <span class=\"topbar-cta-label\">Renew</span>\n"
     . "        </a>\n"
     . "        <?php endif; ?>\n"
     . "        <?php if (canView('tickets')): ?>\n"
     . "        <a href=\"/isp-system/ticket_new.php\" class=\"btn btn-secondary topbar-cta\" style=\"padding:6px 12px;font-size:12.5px;\" title=\"Open a new ticket\">\n"
     . "            <i class=\"fa fa-headset\" aria-hidden=\"true\"></i>\n"
     . "            <span class=\"topbar-cta-label\">New ticket</span>\n"
     . "        </a>\n"
     . "        <?php endif; ?>\n\n"
     . "        <!-- Bell -->";
if (strpos($s, $old) !== false) {
    $s = str_replace($old, $new, $s);
    file_put_contents($p, $s);
    echo "done\n";
} else {
    echo "NOT FOUND\n";
}