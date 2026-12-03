<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-wishlist-view.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$viewer = az_current_user();
$listing = null;
try {
    if (!az_is_installed()) throw new AzHttpError(404, 'Model wishlist unavailable.', 'wishlist_unavailable');
    $userId = az_integer($_GET['user'] ?? 0, 1, PHP_INT_MAX, 'Model');
    $page = az_integer($_GET['page'] ?? 1, 1, 10000, 'Page');
    $listing = az_wishlist_model_page($userId, $viewer, $page);
} catch (AzHttpError $error) {
    http_response_code($error->status);
}
$title = $listing ? $listing['ownerName'] . '’s wishlist' : 'Wishlist unavailable';
az_shop_page_start($title, $viewer, 'model-wishlist');
?>
<link rel="stylesheet" href="assets/shop-wishlists.css?v=1.70.0">
<section class="azh-wishlist-scope">
    <h1><?= az_h($title) ?></h1>
    <?php if (!$listing): ?>
        <p><a href="shop.php">Explore the shop</a></p>
    <?php else: ?>
        <p>
            <a href="user.php?id=<?= $userId ?>#model-wishlist">View profile</a>
            <?php if ($viewer && (int)$viewer['id'] === $userId): ?>
                · <a href="wishlist.php?list=model">Manage my model wishlist</a>
            <?php endif; ?>
        </p>
        <?php if ($listing['items']): az_render_wishlist_cards($listing, false, 'model'); else: ?>
            <p class="azh-wishlist-empty">This wishlist is empty.</p>
        <?php endif; ?>
        <?php if ($listing['hasMore']): ?>
            <div class="azh-store-more">
                <a class="azh-store-button" data-store-more href="model-wishlist.php?user=<?= $userId ?>&amp;page=<?= $listing['page'] + 1 ?>">Load more</a>
            </div>
        <?php endif; ?>
        <p data-store-load-status role="status"></p>
    <?php endif; ?>
</section>
<script type="module" src="assets/shop-store.js?v=1.69.0"></script>
<?php az_shop_page_end(); ?>
