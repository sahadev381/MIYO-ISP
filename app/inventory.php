<?php
/**
 * inventory.php — backwards-compatibility redirect.
 *
 * The old monolithic stock page was split into a group:
 *   inventory/dashboard.php  — analytics
 *   inventory/items.php      — stock register (table + issue/return/faulty)
 *   inventory/products.php   — the hardware catalogue
 * This file now just sends anyone with the old URL to the dashboard.
 */
header('Location: /isp-system/inventory/dashboard.php');
exit;
