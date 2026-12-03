<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/universal-header.php';
require_once __DIR__.'/includes/shop-homepage-view.php';
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
$installed = az_is_installed(); $user = $installed ? az_current_user() : null;
$isAdmin = $user && ($user['status'] ?? '') === 'active' && az_has_role($user, 'admin');
$category = null; $rendered = ''; $error = '';
try {
    if (!$installed) throw new AzHttpError(404, 'This collection is unavailable.', 'not_found');
    $slug = is_string($_GET['category'] ?? null) ? $_GET['category'] : '';
    $category = az_shop_category_details($slug); $layout = az_shop_homepage_public();
    $rendered = az_shop_homepage_render($layout, false, (bool)$isAdmin, $category);
} catch (AzHttpError $exception) { http_response_code($exception->status); $error = $exception->getMessage(); }
catch (Throwable $exception) { az_log_exception($exception); http_response_code(503); $error = 'This collection could not be loaded. Please try again.'; }
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#fffafc"><meta name="description" content="<?= az_h(($category['description'] ?? '') ?: (($category['name'] ?? 'Collection').' at AZHottie.')) ?>"><title><?= az_h($category['name'] ?? 'Collection unavailable') ?> · AZHottie</title>
<link rel="icon" href="assets/favicon.svg"><link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/universal-header.css?v=1.18.1"><link rel="stylesheet" href="assets/commerce.css?v=1.36.0"><link rel="stylesheet" href="assets/commerce-local.css?v=1.32.0"><link rel="stylesheet" href="assets/commerce-shipping-checkout.css?v=1.35.0"><link rel="stylesheet" href="assets/shop-v156.css?v=1.56.0"><link rel="stylesheet" href="assets/shop-v157.css?v=1.58.0"><link rel="stylesheet" href="assets/shop-store.css?v=1.75.0"><link rel="stylesheet" href="assets/shop-category.css?v=1.75.0"><link rel="stylesheet" href="assets/shop-badges.css?v=1.75.0"><link rel="stylesheet" href="assets/shop-wishlists.css?v=1.75.0"></head>
<body data-page="shop-category" data-local-csrf="<?= az_h(az_csrf_token()) ?>" data-shop-preview="0"><?php az_render_universal_header('shop', $user, $installed); ?>
<?php if ($error): ?><main class="azh-store-workspace"><h1>Collection unavailable</h1><p><?= az_h($error) ?></p><a href="<?= az_h(az_url('shop.php')) ?>">View all products</a></main><?php else: echo $rendered; endif; ?>
<script type="module" src="assets/shop-store.js?v=1.75.0"></script><script type="module" src="assets/shop-v156.js?v=1.75.0"></script><script type="module" src="assets/commerce-checkout.js?v=1.75.0"></script><script type="module" src="assets/commerce-shipping-checkout.js?v=1.35.0"></script><script type="module" src="assets/commerce-local.js?v=1.75.0"></script><script type="module" src="assets/shop-wishlists.js?v=1.75.0"></script><?php az_render_universal_footer(); ?></body></html>
