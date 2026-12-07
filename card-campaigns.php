<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
$user=az_require_auth();az_card_campaign_headers();
$review=($_GET['review']??'')==='1';
try{$user=az_card_campaign_author($user);if($review)az_shop_admin($user);}
catch(AzHttpError $e){http_response_code($e->status);az_shop_page_start('Card campaigns',$user,'shop');echo '<h1>Access unavailable.</h1><p>'.az_h($e->getMessage()).'</p>';az_shop_page_end();exit;}
$error='';$db=null;$rows=[];$selected=null;$items=[];$products=[];$tiers=[];$more=false;$page=1;$audit=[];
try{
    $db=az_card_campaign_db();
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        az_require_csrf();
        $action=az_enum($_POST['action']??'',['save','review','change'],'Campaign action');
        if($action==='save'){
            if($review)throw new AzHttpError(403,'Open your own campaign workspace to create a draft.','role_required');
            $c=az_card_campaign_save($user,[
                'discountBps'=>az_shop_price_input($_POST['discountPercent']??'0'),
                'memberDiscountBps'=>az_shop_price_input($_POST['memberPercent']??'0'),
            ]+$_POST);$id=$c['id'];
        }elseif($action==='review'){
            az_shop_admin($user);
            $c=az_card_campaign_review($user,['commissionBps'=>az_shop_price_input($_POST['commissionPercent']??'0')]+$_POST);$id=$c['id'];
        }else{az_card_campaign_action($user,$_POST);$id=az_creative_project_id($_POST['id']??null);}
        try{az_commerce_dispatch(30);}catch(Throwable $e){az_log_exception($e);}
        az_redirect('card-campaigns.php?'.http_build_query(['id'=>$id,'saved'=>1]+($review?['review'=>1]:[])));
    }
}catch(Throwable $e){$error=az_card_campaign_error($e);}
try{
    $db=az_card_campaign_db();$page=az_integer($_GET['page']??1,1,10000,'Page');
    $sql='SELECT c.*,u.name AS owner_name FROM creative_card_campaigns c JOIN users u ON u.id=c.owner_id';
    $q=$db->prepare($sql.($review?'':' WHERE c.owner_id=?')." ORDER BY CASE WHEN c.state='pending' THEN 0 ELSE 1 END,c.updated_at DESC,c.id LIMIT 25 OFFSET ".(($page-1)*24));
    $q->execute($review?[]:[$user['id']]);$rows=$q->fetchAll();$more=count($rows)>24;$rows=array_slice($rows,0,24);
    $id=$_GET['id']??'';
    if($id!==''){
        $selected=az_card_campaign_row($db,az_creative_project_id($id));
        if(!$review&&(int)$selected['owner_id']!==(int)$user['id']){$selected=null;az_card_campaign_missing();}
        $items=az_card_campaign_items($db,$selected['id']);
        $q=$db->prepare('SELECT a.*,u.name AS actor_name FROM creative_card_campaign_audit a JOIN users u ON u.id=a.actor_id WHERE campaign_id=? ORDER BY created_at DESC,revision DESC LIMIT 30');
        $q->execute([$selected['id']]);$audit=$q->fetchAll();
    }
    if(!$review){
        $products=az_card_campaign_owner_products($db,(int)$user['id']);
        if(az_has_role($user,'model'))$tiers=az_creator_club_tiers((int)$user['id']);
    }
}catch(Throwable $e){$error=$error?:az_card_campaign_error($e);}
az_shop_page_start($review?'Card campaign reviews':'Card campaigns',$user,$review?'card-campaign-review':'card-campaigns',true);
?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0">
<div class="az-card-campaign-heading"><div><p class="az-card-campaign-label"><?= $review?'COMMERCE ADMIN':'CREATIVE STUDIO' ?></p><h1><?= $review?'Card campaign reviews.':'Card campaigns.' ?></h1><p>Schedule collections, pre-sales, limited print runs, giveaways and Club collectibles using your approved card listings.</p></div><a class="azh-store-button" href="card-sales.php<?= $review?'?admin=1':'' ?>">Card sales &amp; earnings</a></div>
<nav class="azh-store-nav" aria-label="Card workspace"><a href="card-campaigns.php"<?= !$review?' aria-current="page"':'' ?>>My campaigns</a><?php if(az_has_role($user,'admin')): ?><a href="card-campaigns.php?review=1"<?= $review?' aria-current="page"':'' ?>>Review campaigns</a><?php endif; ?><a href="digital-card-store.php">Digital card store</a><a href="shop-print-jobs.php">Print jobs</a><a href="creative-studio.php?tool=cards">My Cards</a><a href="card-storefront.php?user=<?= (int)$user['id'] ?>">My storefront</a></nav>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php elseif(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Campaign saved.</p><?php endif; ?>
<?php if($selected): $c=$selected; ?>
<section class="azh-store-panel" id="campaign-detail"><div class="az-card-campaign-heading"><div><p class="az-card-campaign-label"><?= az_h(az_card_campaign_status($c)) ?> · Revision <?= (int)$c['revision'] ?></p><h2><?= az_h($c['title']) ?></h2><p><?= nl2br(az_h($c['description'])) ?></p></div><div><a class="azh-store-button" href="card-sales.php?<?= http_build_query(['campaign'=>$c['id'],'owner'=>$c['owner_id']]+($review?['admin'=>1]:[])) ?>">Campaign sales</a><?php if($c['state']==='approved'): ?> <a class="azh-store-button" href="<?= az_h(az_card_campaign_url($c)) ?>">Public view</a><?php endif; ?></div></div>
<dl class="az-card-campaign-facts"><div><dt>Type</dt><dd><?= az_h(AZ_CARD_CAMPAIGN_KINDS[$c['kind']]) ?></dd></div><div><dt>Purchase access</dt><dd><?= az_h(AZ_CARD_CAMPAIGN_ACCESS[$c['access_mode']]) ?></dd></div><div><dt>Starts / ends</dt><dd><?= az_h(az_card_campaign_time((int)$c['starts_epoch'],$c['zone'])) ?> – <?= az_h(az_card_campaign_time((int)$c['ends_epoch'],$c['zone'])) ?></dd></div><?php if($c['access_mode']==='early'): ?><div><dt>Public launch</dt><dd><?= az_h(az_card_campaign_time((int)$c['public_epoch'],$c['zone'])) ?></dd></div><?php endif; ?><div><dt>Native discounts</dt><dd><?= number_format($c['public_discount']/100,2) ?>% public · <?= number_format($c['member_discount']/100,2) ?>% Club</dd></div><div><dt>Reviewed creator rate</dt><dd><?= number_format($c['commission_bps']/100,2) ?>% of eligible direct merchandise sales</dd></div><?php if($c['dispatch_date']): ?><div><dt>Estimated dispatch</dt><dd><?= az_h($c['dispatch_date']) ?></dd></div><?php endif; ?></dl>
<?php if($c['review_note']): ?><p class="azh-store-note"><?= nl2br(az_h($c['review_note'])) ?></p><?php endif; ?>
<div class="az-card-campaign-review-items"><?php foreach($items as $i): $p=az_card_campaign_product($db,$i['product_id']); ?>
<article><strong><?= az_h($p['title']??'Unavailable edition') ?></strong><p><?= az_h(ucfirst($i['format'])) ?> · <?= $p&&$p['edition_id']===$i['edition_id']?'Exact approved edition':'Edition changed' ?></p>
<?php if($p): ?><p>Current regular price $<?= number_format($p['price_cents']/100,2) ?><?php if($i['format']==='print'): $stock=az_fulfillment_row($p['id']); ?> · <?= az_h($stock['stock_mode']) ?> stock<?= $stock['stock_mode']==='tracked'?' · '.max(0,(int)$stock['on_hand']-(int)$stock['reserved']).' available':'' ?><?php endif; ?></p><?php endif; ?>
<?php if($i['quantity_cap']!==null): ?><p>Campaign limit <?= (int)$i['quantity_cap'] ?> · <?= (int)az_card_campaign_remaining($db,$i,az_stripe_config()['mode']) ?> remaining in <?= az_h(az_stripe_config()['mode']) ?> mode</p><?php endif; ?>
<?php if((int)$i['batch_quantity']): ?><p><?= (int)$i['batch_quantity'] ?> planned <?= $c['kind']==='presale'?'pre-sale':'promotional' ?> prints<?= $i['print_job_id']?' · Tracked job created':'' ?></p><?php if($i['print_job_id']): ?><a href="shop-print-jobs.php">Manage print job</a><?php endif; ?><?php endif; ?>
<?php if((int)$i['free_reward']): ?><p>Free personalized Club reward<?= $i['reward_id']?' · Created or linked':'' ?></p><?php endif; ?></article>
<?php endforeach; ?></div>
<?php if($review&&$c['state']==='pending'): ?><form class="azh-store-form" method="post"><?php az_shop_form_hidden('review');az_card_campaign_form_identity($c); ?>
<label>Direct creator commission (%)<input name="commissionPercent" type="number" min="0" max="100" step=".01" value="0" required></label><p class="azh-store-note">Default 0%. Any nonzero rate applies only to new verified direct campaign sales. An approved affiliate sale retains its existing single commission beneficiary. Refunds, current fulfillment and settlement holds apply. Approval may create the requested print jobs and Club rewards; no money is transferred.</p>
<label class="azh-store-wide">Review feedback<textarea name="note" rows="3" maxlength="1000"></textarea></label><label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="confirmApproval" value="1">I reviewed the exact editions, schedule, stock, benefits and commission rate.</label><div class="azh-store-actions azh-store-wide"><button name="decision" value="approve" class="azh-store-button azh-store-button-primary">Approve campaign</button><button name="decision" value="decline" class="azh-store-button">Request changes</button></div></form><?php endif; ?>
<div class="azh-store-actions"><?php foreach(['withdraw'=>'Withdraw for editing','pause'=>'Pause campaign','resume'=>'Resume approved campaign','end'=>'End campaign'] as $action=>$label):
$show=match($action){'withdraw'=>$c['state']==='pending'&&!$review,'pause'=>$c['state']==='approved','resume'=>$review&&$c['state']==='paused'&&(int)$c['ends_epoch']>time(),'end'=>$c['state']!=='ended'};
if(!$show)continue; ?><form method="post"><?php az_shop_form_hidden('change');az_card_campaign_form_identity($c); ?><button class="azh-store-button" name="decision" value="<?= $action ?>"><?= $label ?></button></form><?php endforeach; ?></div>
<?php if(az_card_campaign_restricted($c)&&$c['state']==='ended'): ?><p class="azh-store-note">The purchase window is closed. Previously paid cards are unchanged. An administrator must explicitly release these listings before they can be sold again.</p><?php if($review): ?><form method="post" class="azh-store-form"><?php az_shop_form_hidden('change');az_card_campaign_form_identity($c); ?><label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="confirmRelease" value="1" required>Return the closed products to unpublished drafts. Their future sale requires separate publication.</label><button class="azh-store-button" name="decision" value="release">Release closed listings to drafts</button></form><?php endif; ?><?php endif; ?>
<?php if($audit): ?><details><summary>Review history</summary><ol><?php foreach($audit as $a): ?><li><?= az_h($a['action']) ?> · Revision <?= (int)$a['revision'] ?> · <?= az_h($a['actor_name']) ?> · <?= az_h($a['created_at']) ?></li><?php endforeach; ?></ol></details><?php endif; ?></section>
<?php endif; ?>
<?php if(!$review&&$db&&(!$selected||in_array($selected['state'],['draft','declined'],true))): $c=$selected??['id'=>az_id(),'revision'=>0,'title'=>'','description'=>'','kind'=>'collection','access_mode'=>'public','tier_id'=>null,'zone'=>'America/Phoenix','starts_epoch'=>time()+600,'ends_epoch'=>time()+14*86400,'public_epoch'=>time()+86400,'dispatch_date'=>null,'public_discount'=>0,'member_discount'=>0,'show_feed'=>1];$byId=array_column($items,null,'product_id'); ?>
<section class="azh-store-panel" id="campaign-editor"><h2><?= $selected?'Edit campaign draft':'Create a campaign' ?></h2>
<?php if(!$products): ?><p>No approved card listings yet. <a href="creative-studio.php?tool=cards">Create a card</a>, then request print or digital Shop review.</p><?php else: ?>
<form method="post" class="azh-store-form" data-card-campaign-form><?php az_shop_form_hidden('save');az_card_campaign_form_identity($c); ?>
<label class="azh-store-wide">Campaign name<input name="title" maxlength="120" value="<?= az_h($c['title']) ?>" required></label>
<label class="azh-store-wide">Description / launch announcement<textarea name="description" maxlength="1600" rows="4" required><?= az_h($c['description']) ?></textarea></label>
<label>Campaign type<select name="kind"><?php foreach(AZ_CARD_CAMPAIGN_KINDS as $k=>$label): ?><option value="<?= $k ?>"<?= $c['kind']===$k?' selected':'' ?>><?= az_h($label) ?></option><?php endforeach; ?></select></label>
<label>Purchase access<select name="access"><?php foreach(AZ_CARD_CAMPAIGN_ACCESS as $k=>$label): ?><option value="<?= $k ?>"<?= $c['access_mode']===$k?' selected':'' ?>><?= az_h($label) ?></option><?php endforeach; ?></select></label>
<label class="azh-store-wide">Time zone<select name="zone"><?php foreach(DateTimeZone::listIdentifiers(DateTimeZone::ALL) as $z): ?><option<?= $z===$c['zone']?' selected':'' ?>><?= az_h($z) ?></option><?php endforeach; ?></select></label>
<label>Start date &amp; time<input type="datetime-local" name="start" value="<?= az_h(az_card_campaign_time((int)$c['starts_epoch'],$c['zone'],true)) ?>" required></label>
<label>End date &amp; time<input type="datetime-local" name="end" value="<?= az_h(az_card_campaign_time((int)$c['ends_epoch'],$c['zone'],true)) ?>" required></label>
<label>Public launch (early access only)<input type="datetime-local" name="publicStart" value="<?= az_h(az_card_campaign_time((int)$c['public_epoch'],$c['zone'],true)) ?>"></label>
<label>Estimated dispatch (pre-sale only)<input type="date" name="dispatchDate" value="<?= az_h($c['dispatch_date']??'') ?>"></label>
<label>Public discount (%)<input type="number" name="discountPercent" step=".01" min="0" max="90" value="<?= number_format($c['public_discount']/100,2,'.','') ?>" required></label>
<label>Club discount (%)<input type="number" name="memberPercent" step=".01" min="0" max="90" value="<?= number_format($c['member_discount']/100,2,'.','') ?>" required></label>
<label class="azh-store-wide">Approved Club tier<select name="tier"><option value="">None</option><?php foreach($tiers as $t): ?><option value="<?= az_h($t['id']) ?>"<?= $t['id']===$c['tier_id']?' selected':'' ?>><?= az_h($t['title']) ?></option><?php endforeach; ?></select></label>
<fieldset class="azh-store-wide az-card-campaign-picker"><legend>Approved card editions</legend><p>Select up to 12. Limited and pre-sale runs require tracked stock and a per-product cap. A giveaway requests a complimentary print batch; it does not create a free retail order. Monthly collectibles require a digital Club reward.</p>
<?php foreach($products as $id=>$p): $i=$byId[$id]??[]; ?><article><label class="azh-store-checkbox"><input type="checkbox" name="productIds[]" value="<?= az_h($id) ?>"<?= $i?' checked':'' ?>> <strong><?= az_h($p['title']) ?></strong></label><p><?= az_h(ucfirst($p['format'])) ?> · $<?= number_format($p['price_cents']/100,2) ?><?php if(!empty($p['card_campaign_id'])): ?> · Assigned to a campaign<?php endif; ?></p>
<input type="hidden" name="editions[<?= az_h($id) ?>]" value="<?= az_h($p['edition_id']) ?>"><input type="hidden" name="productRevisions[<?= az_h($id) ?>]" value="<?= (int)$p['revision'] ?>">
<?php if($p['format']==='print'): ?><div class="az-card-campaign-number-fields"><label>Campaign limit (0 = none)<input type="number" name="limits[<?= az_h($id) ?>]" min="0" max="100000" value="<?= (int)($i['quantity_cap']??0) ?>"></label><label>Print batch (0 = none)<input type="number" name="batches[<?= az_h($id) ?>]" min="0" max="1000" value="<?= (int)($i['batch_quantity']??0) ?>"></label></div><?php else: ?><label class="azh-store-checkbox"><input type="checkbox" name="rewards[<?= az_h($id) ?>]" value="1"<?= !empty($i['free_reward'])?' checked':'' ?>> Include as a free Club greeting</label><?php endif; ?></article><?php endforeach; ?></fieldset>
<label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="showFeed" value="1"<?= $c['show_feed']?' checked':'' ?>> Publish a feed announcement when the selected audience can access the campaign</label>
<p class="azh-store-wide azh-store-note">Public previews use approved art; Club rules protect purchase eligibility, not the already-public card design. Campaign prices use the best native promotion without coupon stacking on campaign discounts. Staff approve commission, scheduling and print capacity. No automatic emails or transfers.</p>
<div class="azh-store-wide azh-store-actions"><button class="azh-store-button" name="submit" value="0">Save draft</button><button class="azh-store-button azh-store-button-primary" name="submit" value="1">Submit for review</button></div></form><?php endif; ?></section>
<?php endif; ?>
<section class="azh-store-panel"><div class="az-card-campaign-heading"><h2><?= $review?'Campaign review queue &amp; history':'Your campaigns' ?></h2><?php if(!$review&&$selected): ?><a class="azh-store-button" href="card-campaigns.php#campaign-editor">Create another</a><?php endif; ?></div>
<div class="az-card-campaign-grid"><?php foreach($rows as $r): ?><article class="az-card-campaign-tile"><p class="az-card-campaign-label"><?= az_h(az_card_campaign_status($r)) ?><?= $review?' · '.az_h($r['owner_name']):'' ?></p><h3><?= az_h($r['title']) ?></h3><p><?= az_h(AZ_CARD_CAMPAIGN_KINDS[$r['kind']]) ?> · <?= az_h(az_card_campaign_time((int)$r['starts_epoch'],$r['zone'])) ?></p><a class="azh-store-button" href="card-campaigns.php?<?= $review?'review=1&amp;':'' ?>id=<?= az_h($r['id']) ?>#campaign-detail">Open campaign</a></article><?php endforeach; ?></div><?php if(!$rows): ?><p>No campaigns yet.</p><?php endif; ?>
<?php if($page>1): ?><a href="?<?= $review?'review=1&amp;':'' ?>page=<?= $page-1 ?>">Previous</a><?php endif; ?> <?php if($more): ?><a href="?<?= $review?'review=1&amp;':'' ?>page=<?= $page+1 ?>">Next page</a><?php endif; ?></section>
<?php az_shop_page_end(true); ?>
