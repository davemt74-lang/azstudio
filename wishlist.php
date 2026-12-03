<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-wishlist-view.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

if (!az_is_installed()) az_redirect('install.php');
$user = az_current_user();
$requested = $_GET['list'] ?? 'personal';
if (!$user) {
    $return = $requested === 'model' ? 'wishlist.php?list=model' : 'wishlist.php';
    az_redirect('login.php?return=' . rawurlencode($return));
}

$error = '';
$kind = 'personal';
$listing = null;
try {
    $kind = az_wishlist_kind($user, $requested);
    $page = az_integer($_GET['page'] ?? 1, 1, 10000, 'Page');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            az_require_csrf();
            $action = az_text($_POST['action'] ?? '', 12, 'Wishlist action');
            az_wishlist_mutate($user, $action, array_replace($_POST, ['list' => $kind]));
            az_redirect('wishlist.php?list=' . $kind . '&saved=1');
        } catch (AzHttpError $exception) {
            http_response_code($exception->status);
            $error = $exception->getMessage();
        }
    }
    $listing = az_wishlist_owned_page($user, $kind, $page);
} catch (AzHttpError $exception) {
    http_response_code($exception->status);
    $error = $exception->getMessage();
}

$title = $kind === 'model' ? 'My model wishlist' : 'My wishlist';
az_shop_page_start($title, $user, 'wishlist');
?>
<link rel="stylesheet" href="assets/shop-wishlists.css?v=1.70.0">
<section class="azh-wishlist-scope">
    <h1><?= az_h($title) ?></h1>
    <?php if (az_has_role($user, 'model')): ?>
        <nav class="azh-wishlist-tabs" aria-label="My wishlists">
            <a href="wishlist.php"<?= $kind === 'personal' ? ' aria-current="page"' : '' ?>>Personal wishlist</a>
            <a href="wishlist.php?list=model"<?= $kind === 'model' ? ' aria-current="page"' : '' ?>>Model wishlist</a>
        </nav>
    <?php endif; ?>
    <?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p>
    <?php elseif (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Wishlist updated.</p><?php endif; ?>
    <?php if ($listing): ?>
        <?php if ($kind === 'model'): $visibility = az_social_row((int)$user['id'])['visibility']; ?>
            <p class="azh-wishlist-intro">Your profile’s audience can see the products, preferred options and notes you add here.</p>
            <p><a href="model-wishlist.php?user=<?= (int)$user['id'] ?>">View model wishlist</a> · <a href="user.php#model-wishlist">View on my profile</a></p>
            <?php if ($visibility !== 'public'): ?>
                <p class="azh-store-note">Your profile is <?= $visibility === 'members' ? 'members only' : 'private' ?>. Change who can see it in <a href="account-settings.php#social-profile-settings">Account settings</a>.</p>
            <?php endif; ?>
        <?php else: ?>
            <p class="azh-wishlist-intro">Only you can see your personal wishlist.</p>
        <?php endif; ?>
        <?php if ($listing['items']): ?>
            <p class="azh-wishlist-count"><?= $listing['total'] ?> <?= $listing['total'] === 1 ? 'saved item' : 'saved items' ?></p>
            <?php az_render_wishlist_cards($listing, true, $kind); ?>
        <?php else: ?>
            <div class="azh-wishlist-empty">
                <p><?= $listing['total'] ? 'You’ve reached the end of your wishlist.' : 'Your wishlist is empty.' ?></p>
                <a class="azh-store-button azh-store-button-primary" href="<?= $listing['total'] ? 'wishlist.php?list=' . $kind : 'shop.php' ?>"><?= $listing['total'] ? 'Back to wishlist' : 'Explore the shop' ?></a>
            </div>
        <?php endif; ?>
        <?php if ($listing['hasMore']): ?>
            <div class="azh-store-more">
                <a class="azh-store-button" data-store-more href="wishlist.php?list=<?= $kind ?>&amp;page=<?= $listing['page'] + 1 ?>">Load more</a>
            </div>
        <?php endif; ?>
        <p data-store-load-status role="status"></p>
    <?php endif; ?>
</section>
<script type="module" src="assets/shop-store.js?v=1.69.0"></script>
<?php az_shop_page_end(); ?>
