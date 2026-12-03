<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
if (($_GET['preview'] ?? null) !== '1' && az_is_installed() && az_current_user()) {
    az_redirect('feed.php');
}
require __DIR__ . '/shop.php';
