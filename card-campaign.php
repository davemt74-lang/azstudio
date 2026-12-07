<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
az_card_campaign_headers();$viewer=az_is_installed()?az_current_user():null;$error='';$c=null;$products=[];$source='campaign';
try{
    if(!az_is_installed())az_card_campaign_missing();
    $id=az_creative_project_id($_GET['id']??null);$c=az_card_campaign_public_row($id,$viewer);
    $source=az_enum($_GET['from']??'campaign',['campaign','profile','club','feed','shop'],'Campaign link');
    if($c['available'])foreach(az_card_campaign_items(az_db(),$id) as $i){
        if($c['kind']==='giveaway'){$p=az_card_campaign_product(az_db(),$i['product_id']);if($p&&$p['edition_id']===$i['edition_id']&&$p['card_owner']===(int)$c['owner_id'])$products[]=[$p,$i];}
        elseif(az_card_campaign_matching(az_db(),$i,$c)){
            try{$p=az_shop_product_available($i['product_id']);$products[]=[$p,$i];}catch(AzHttpError $e){if($e->status!==404)throw $e;}
        }
    }
}catch(Throwable $e){$error=az_card_campaign_error($e);}
az_shop_page_start($c?$c['title']:'Card campaign',$viewer,'shop');
?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0">
<p><a href="shop.php">Shop</a><?php if($c): ?> · <a href="card-storefront.php?user=<?= (int)$c['owner_id'] ?>">Creator storefront</a><?php endif; ?></p>
<?php if($error): ?><h1>Campaign unavailable.</h1><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php else: ?>
<header class="az-card-campaign-hero"><p class="az-card-campaign-label"><?= az_h(AZ_CARD_CAMPAIGN_KINDS[$c['kind']]) ?> · <?= az_h(az_card_campaign_status($c)) ?></p><h1><?= az_h($c['title']) ?></h1><p>By <a href="user.php?id=<?= (int)$c['owner_id'] ?>"><?= az_h(az_social_name(az_account_user((int)$c['owner_id']))) ?></a></p>
<p><?= az_h(az_card_campaign_time((int)$c['starts_epoch'],$c['zone'])) ?> – <?= az_h(az_card_campaign_time((int)$c['ends_epoch'],$c['zone'])) ?></p>
<?php if($c['available']): ?><p><?= nl2br(az_h($c['description'])) ?></p><?php if($c['tier_id']): $tier=az_card_campaign_tier(az_db(),(int)$c['owner_id'],$c['tier_id']);if($tier): ?><p><strong><?= az_h($tier['title']) ?> members:</strong> <?= az_card_campaign_member(az_db(),$c,$viewer,az_stripe_config()['mode'])?'Your eligible Club pricing and benefits are available.':'Explore the Club for member offers and included collectibles.' ?> <a href="creator-club.php?creator=<?= (int)$c['owner_id'] ?>">Creator Club</a></p><?php endif;endif; ?><?php elseif((int)$c['starts_epoch']>time()): ?><p>This collection launches at the scheduled time. Check back then.</p><?php else: ?><p>This purchase window is available to eligible Club members.</p><a class="azh-store-button azh-store-button-primary" href="creator-club.php?creator=<?= (int)$c['owner_id'] ?>">Explore Creator Club</a><?php endif; ?></header>
<?php if($c['available']): ?>
<?php if($c['kind']==='giveaway'): ?><section class="azh-store-panel"><h2>Promotional print batch</h2><p>Complimentary copies are arranged by the creator. This is not an online claim or paid order, and no address or payment is collected here.</p><?php foreach($products as [$p,$i]): ?><p><strong><?= az_h($p['title']) ?></strong> · <?= (int)$i['batch_quantity'] ?> planned giveaway prints</p><?php endforeach; ?><a class="azh-store-button" href="user.php?id=<?= (int)$c['owner_id'] ?>">View creator profile</a></section>
<?php else: ?><div class="az-card-campaign-products"><?php foreach($products as [$p,$i]):
    if(!empty($i['reward_id'])){$reward=az_digital_reward_row(az_db(),$i['reward_id']);if(!$viewer||!az_digital_reward_access(az_db(),(int)$viewer['id'],$reward)||!az_card_campaign_claim_open(az_db(),$reward,$viewer))$i['reward_id']=null;}
    az_render_card_campaign_product($p,$source,$c['id'],$i);endforeach; ?></div><?php if(!$products): ?><p>No current card editions are available. Check the creator’s storefront for other cards.</p><?php endif; ?><?php endif; ?>
<?php endif; ?><?php endif; az_shop_page_end(); ?>
