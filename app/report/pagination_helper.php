<?php
/* Renders pagination. Requires: $page, $pages, $total, $per_page, $offset */
if (!isset($page) || !isset($pages)) return;

$per_page_real = $per_page ?? 25;
$from = $total > 0 ? $offset + 1 : 0;
$to   = min($offset + $per_page_real, $total);

/* Build base URL preserving all GET params except page */
$get = $_GET;
unset($get['page']);
$base = '?' . http_build_query($get) . '&page=';
?>
<div class="rp-pagination">
    <div class="rp-page-info">
        Showing <strong><?= number_format($from) ?>–<?= number_format($to) ?></strong>
        of <strong><?= number_format($total) ?></strong> records
        · Page <strong><?= $page ?></strong> / <strong><?= $pages ?></strong>
    </div>
    <?php if ($pages > 1): ?>
    <div class="rp-page-btns">
        <?php
        /* Prev */
        echo $page > 1
            ? '<a href="'.$base.($page-1).'" class="rp-page-btn"><i class="fa fa-chevron-left" style="font-size:10px;"></i></a>'
            : '<span class="rp-page-btn disabled"><i class="fa fa-chevron-left" style="font-size:10px;"></i></span>';

        $ps = max(1, $page-2); $pe = min($pages, $page+2);
        if ($ps > 1) { echo '<a href="'.$base.'1" class="rp-page-btn">1</a>'; if ($ps>2) echo '<span class="rp-page-dot">…</span>'; }
        for ($i=$ps;$i<=$pe;$i++) echo '<a href="'.$base.$i.'" class="rp-page-btn'.($i===$page?' active':'').'">'.$i.'</a>';
        if ($pe < $pages) { if ($pe<$pages-1) echo '<span class="rp-page-dot">…</span>'; echo '<a href="'.$base.$pages.'" class="rp-page-btn">'.$pages.'</a>'; }

        echo $page < $pages
            ? '<a href="'.$base.($page+1).'" class="rp-page-btn"><i class="fa fa-chevron-right" style="font-size:10px;"></i></a>'
            : '<span class="rp-page-btn disabled"><i class="fa fa-chevron-right" style="font-size:10px;"></i></span>';
        ?>
    </div>
    <?php endif; ?>
</div>
