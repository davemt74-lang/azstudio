<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/shop-wishlist-view.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$viewer=az_is_installed()?az_current_user():null;$target=null;$error='';$listing=[];
try {
    if (!az_is_installed()) throw new AzHttpError(404,'Model wishlist unavailable.','wishlist_unavailable');
    $userId=az_integer($_GET['user']??0,1,PHP_INT_MAX,'Model');
    $page=az_integer($_GET['page']??1,1,10000,'Page');
    $target=az_wishlist_model_owner($userId,$viewer);
    $listing=az_wishlist_model_page($userId,$viewer,$page);
} catch (AzHttpError $exception) { http_response_code($exception->status);$error=$exception->getMessage(); }
$name=$target?az_social_name($target):'Model';
az_shop_page_start($error?'Wishlist unavailable':$name.'’s wishlist',$viewer,'wishlist');
?><link rel="stylesheet" href="assets/shop-wishlists.css?v=1.74.0"><link rel="stylesheet" href="assets/shop-badges.css?v=1.74.0"><section class="azh-wishlist-scope">
<?php if ($error): ?><h1>Wishlist unavailable.</h1><p><?=az_h($error)?></p><a href="shop.php">Explore the shop</a>
<?php else: ?><p class="azh-wishlist-eyebrow">MODEL WISHLIST</p><h1><?=az_h($name)?>’s wishlist.</h1><p class="azh-wishlist-intro">A collection of favorites and preferred sizes or colors.</p><p><a href="user.php?id=<?=(int)$target['id']?>#model-wishlist">View <?=az_h($name)?>’s profile</a><?php if ($viewer&&(int)$viewer['id']===(int)$target['id']): ?> · <a href="wishlist.php?list=model">Manage my model wishlist</a><?php endif; ?></p>
<p class="azh-wishlist-count"><?=(int)$listing['total']?> <?=$listing['total']===1?'wish':'wishes'?></p>
<?php if ($listing['items']): az_render_wishlist_cards($listing,false,'model',$viewer); else: ?><p class="azh-wishlist-empty">No wishes have been added yet.</p><?php endif; ?>
<?php if ($listing['hasMore']): ?><div class="azh-store-more"><a class="azh-store-button" data-store-more href="model-wishlist.php?user=<?=(int)$target['id']?>&page=<?=$listing['page']+1?>">Load more</a></div><?php endif; ?><p data-store-load-status role="status"></p>
<?php endif; ?></section><script type="module" src="assets/shop-store.js?v=1.74.0"></script><?php az_shop_page_end(); ?>
