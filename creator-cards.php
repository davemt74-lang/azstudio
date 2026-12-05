<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
require_once __DIR__ . '/includes/creative-card-links.php';
header('Cache-Control: private, no-store');
$viewer = az_current_user();
$creator = null;
$listing = null;
try {
    if (!az_is_installed()) throw new AzHttpError(404, 'Cards unavailable.', 'creative_missing');
    $id = az_integer($_GET['user'] ?? 0, 1, PHP_INT_MAX, 'Model');
    $page = az_integer($_GET['page'] ?? 1, 1, 10000, 'Page');
    $creator = az_social_target(null, $id);
    if (!$creator || !az_has_role($creator, 'model') || !az_social_visible(az_social_row($id), $viewer, $creator)) {
        throw new AzHttpError(404, 'Cards unavailable.', 'creative_missing');
    }
    $listing = az_creative_public_cards($id, $page);
} catch (AzHttpError $error) {
    http_response_code($error->status);
}
$title = $listing ? az_social_name($creator) . '’s cards' : 'Cards unavailable';
az_shop_page_start($title, $viewer, 'user');
?><link rel="stylesheet" href="assets/stillroom/cards.css?v=1.71.0">
<h1><?= az_h($title) ?></h1>
<?php if ($listing): ?>
    <p><a href="user.php?id=<?= $id ?>#profile-cards">View model profile</a></p>
    <?php if (az_creative_gallery_ready(az_db()) && az_creative_gallery_profile(az_db(),$id)['enabled']): ?>
        <p><a href="<?= az_h(az_url('card-gallery.php?user='.$id)) ?>">View themed card gallery</a></p>
    <?php endif; ?>
    <?php if ($listing['cards']): az_render_creative_card_grid($listing['cards']); else: ?><p>There are no cards on this page.</p><?php endif; ?>
    <nav class="azh-creative-card-pages" aria-label="Card pages">
        <?php if ($page > 1): ?><a class="azh-store-button" href="creator-cards.php?user=<?= $id ?>&amp;page=<?= $page - 1 ?>">Previous cards</a><?php endif; ?>
        <?php if ($listing['hasMore']): ?><a class="azh-store-button" href="creator-cards.php?user=<?= $id ?>&amp;page=<?= $page + 1 ?>">More cards</a><?php endif; ?>
    </nav>
<?php endif; ?>
<?php az_shop_page_end(); ?>
