<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
az_card_campaign_headers();$viewer=az_is_installed()?az_current_user():null;$creator=null;$error='';$products=[];$campaigns=[];$page=1;
try{
    if(!az_is_installed())az_card_campaign_missing();
    $owner=az_integer($_GET['user']??0,1,PHP_INT_MAX,'Creator');
    $creator=az_account_user($owner);
    if(!$creator||!az_creative_can_author($creator)||!az_social_visible(az_social_row($owner),$viewer,$creator))az_card_campaign_missing();
    $page=az_integer($_GET['page']??1,1,10000,'Page');
    $products=array_values(az_card_campaign_store_products(az_db(),$owner,$page*24+1,$viewer));
    $campaigns=az_card_campaign_public_rows($owner,$viewer,true);
}catch(Throwable $e){$error=az_card_campaign_error($e);}
az_shop_page_start(!$error&&$creator?az_social_name($creator).' · Card storefront':'Card storefront',$viewer,'shop');
?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0">
<?php if($error): ?><h1>Storefront unavailable.</h1><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php else: ?>
<header class="az-card-campaign-hero"><p class="az-card-campaign-label">CREATOR CARD SHOP</p><h1><?= az_h(az_social_name($creator)) ?>'s cards.</h1><p>Explore approved printed and personalized digital editions, launch collections and Club offers.</p><div class="azh-store-actions"><a class="azh-store-button" href="user.php?id=<?= $owner ?>">Creator profile</a><a class="azh-store-button" href="creator-cards.php?user=<?= $owner ?>">Published cards</a><?php if(az_has_role($creator,'model')): ?><a class="azh-store-button" href="creator-club.php?creator=<?= $owner ?>">Creator Club</a><?php endif; ?></div></header>
<?php if($campaigns): ?><section><h2>Collections &amp; upcoming launches</h2><?php az_render_card_campaign_teasers($campaigns,'profile'); ?></section><?php endif; ?>
<section><h2>Shop printed &amp; digital cards</h2><div class="az-card-campaign-products"><?php foreach(array_slice($products,($page-1)*24,24) as $p)az_render_card_campaign_product($p,'profile',!empty($p['cardCampaign']['available'])?$p['cardCampaign']['id']:null); ?></div>
<?php if(!$products): ?><p>No active card listings.</p><?php endif; ?><?php if($page>1): ?><a href="?user=<?= $owner ?>&amp;page=<?= $page-1 ?>">Previous</a><?php endif; ?> <?php if(count($products)>$page*24): ?><a href="?user=<?= $owner ?>&amp;page=<?= $page+1 ?>">Next</a><?php endif; ?></section>
<?php endif; az_shop_page_end(); ?>
