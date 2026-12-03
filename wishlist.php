<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/shop-wishlist-view.php';
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
if (!az_is_installed()) az_redirect('install.php');
$user=az_current_user();
$requested=is_string($_GET['list']??null)?$_GET['list']:'personal';
if (!$user) az_redirect('login.php?return='.rawurlencode('wishlist.php?list='.($requested==='model'?'model':'personal')));
$error='';$kind='personal';$listing=['items'=>[],'total'=>0,'hasMore'=>false,'page'=>1];
try {
    $kind=az_wishlist_kind(az_feed_engagement_actor($user),$requested);
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        az_require_csrf();
        $action=az_text($_POST['action']??'',12,'Wishlist action');
        $result=az_wishlist_mutate($user,$action,array_replace($_POST,['list'=>$kind]));
        az_redirect('wishlist.php?list='.$result['list'].'&saved=1');
    }
    $page=az_integer($_GET['page']??1,1,10000,'Page');
    $listing=az_wishlist_owned_page($user,$kind,$page);
} catch (AzHttpError $exception) { http_response_code($exception->status);$error=$exception->getMessage(); }
az_shop_page_start($kind==='model'?'My model wishlist':'My wishlist',$user,'wishlist');
?><link rel="stylesheet" href="assets/shop-gifts.css?v=1.75.0"><link rel="stylesheet" href="assets/shop-wishlists.css?v=1.75.0"><link rel="stylesheet" href="assets/shop-badges.css?v=1.75.0">
<section class="azh-wishlist-scope"><p class="azh-wishlist-eyebrow">SAVED FAVORITES</p><h1><?=$kind==='model'?'My model wishlist.':'My wishlist.'?></h1>
<nav class="azh-wishlist-tabs" aria-label="My wishlists"><a href="wishlist.php"<?=$kind==='personal'?' aria-current="page"':''?>>Personal wishlist</a><?php if (az_has_role($user,'model')): ?><a href="wishlist.php?list=model"<?=$kind==='model'?' aria-current="page"':''?>>Model wishlist</a><?php endif; ?></nav>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?=az_h($error)?></p><?php endif; ?>
<?php if (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Wishlist updated.</p><?php endif; ?>
<?php if ($kind==='model'&&az_has_role($user,'model')): $profile=az_social_row((int)$user['id']); ?><p class="azh-wishlist-intro">This list appears on your model profile. Notes and preferred options are shared with your profile’s audience.</p><p><a href="gift-settings.php">Private gift delivery</a> · <a href="gift-orders.php">Gifts</a> · <a href="model-wishlist.php?user=<?=(int)$user['id']?>">View model wishlist</a> · <a href="user.php#model-wishlist">View on my profile</a></p>
<?php if ($profile['visibility']!=='public'): ?><p class="azh-store-note">Your profile is <?=az_h($profile['visibility']==='members'?'members only':'private')?>. Set profile visibility to Public in <a href="account-settings.php#social-profile-settings">Account settings</a> to share this wishlist with everyone.</p><?php endif; ?>
<?php else: ?><p class="azh-wishlist-intro">Only you can see your personal wishlist. Save products now and return when you are ready to shop.</p><?php endif; ?>
<?php if (!$error): ?><p class="azh-wishlist-count"><?=(int)$listing['total']?> <?=$listing['total']===1?'saved item':'saved items'?></p>
<?php if (!$listing['items']): ?><div class="azh-wishlist-empty"><span aria-hidden="true">♡</span><h2>Make room for your favorites.</h2><p>Save products from the shop to start your <?=$kind==='model'?'model ':''?>wishlist.</p><a class="azh-store-button azh-store-button-primary" href="shop.php">Explore the shop</a></div><?php else: az_render_wishlist_cards($listing,true,$kind,$user); endif; ?>
<?php if ($listing['hasMore']): ?><div class="azh-store-more"><a class="azh-store-button" data-store-more href="wishlist.php?list=<?=az_h($kind)?>&page=<?=$listing['page']+1?>">Load more</a></div><?php endif; ?><p data-store-load-status role="status"></p><?php endif; ?></section>
<script type="module" src="assets/shop-store.js?v=1.75.0"></script><?php az_shop_page_end(); ?>
