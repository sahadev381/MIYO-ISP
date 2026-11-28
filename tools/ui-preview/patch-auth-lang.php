<?php
$p = __DIR__ . '/../../app/includes/auth.php';
$s = file_get_contents($p);
$needle = "if (!isset(\$_SESSION['user_id'])) {";
if (strpos($s, $needle) !== false) {
    $s = str_replace($needle, "require_once __DIR__ . '/lang.php';\n\n" . $needle, $s, $c);
    file_put_contents($p, $s);
    echo "done ($c)\n";
} else {
    // fallback: insert after <?php
    $s = str_replace("<?php\n", "<?php\nrequire_once __DIR__ . '/lang.php';\n", $s, $c);
    file_put_contents($p, $s);
    echo "fallback done ($c)\n";
}