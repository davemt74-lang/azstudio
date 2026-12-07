<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/creative-digital-view.php';
$user=az_creative_require_author();
az_digital_page_headers();
$error='';$rows=['items'=>[],'more'=>false];$cards=[];$tiers=[];$rewards=[];$eligible=[];$totals=[];$page=1;
try {
    $db=az_digital_db();
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        az_require_csrf();
        $user=az_creative_require_author();
        match ($_POST['action']??'') {
            'submit'=>az_digital_submit($user,['priceCents'=>az_shop_price_input($_POST['price']??'')]+$_POST),
            'listing'=>az_digital_listing_action($user,['action'=>$_POST['listingAction']??'']+$_POST),
            'reward'=>az_digital_reward_save($user,$_POST),
            'pauseReward'=>az_digital_reward_pause($user,$_POST),
            default=>throw new AzHttpError(400,'Choose an action.','invalid_action'),
        };
        try { az_commerce_dispatch(30); } catch(Throwable $deliveryError) { az_log_exception($deliveryError); }
        az_redirect('digital-card-store.php?saved=1');
    }
} catch(Throwable $e) { $error=az_digital_page_error($e); }
try {
    $db=az_digital_db();$owner=(int)$user['id'];
    $q=$db->prepare('SELECT p.card_id,p.name,p.version_id '.az_creative_public_card_sql().' AND d.owner_id=? ORDER BY p.published_at DESC,p.card_id');
    $q->execute([$owner]);$cards=$q->fetchAll();
    $page=az_integer($_GET['page']??1,1,100000,'Page');
    $rows=az_digital_edition_rows($db,$owner,$page);
    $totals=az_digital_creator_totals($db,$owner);
    if (az_has_role($user,'model')) {
        $tiers=az_creator_club_tiers($owner);
        $q=$db->prepare('SELECT r.*,e.title,t.title AS tier_title FROM creative_digital_rewards r JOIN creative_digital_editions e ON e.id=r.edition_id JOIN creator_club_tiers t ON t.id=r.tier_id WHERE r.creator_id=? ORDER BY r.created_at DESC LIMIT 100');
        $q->execute([$owner]);$rewards=$q->fetchAll();
        $q=$db->prepare('SELECT e.id,e.title,p.product_id FROM creative_digital_editions e JOIN creative_digital_products p ON p.edition_id=e.id WHERE e.creator_id=? ORDER BY e.title,e.id');
        $q->execute([$owner]);
        foreach($q->fetchAll() as $row) if(az_digital_product_edition($db,$row['product_id'])&&az_digital_retail_enabled($row['product_id']))$eligible[]=$row;
    }
} catch(Throwable $e) { $error=$error?:az_digital_page_error($e); }
az_shop_page_start('Digital card store',$user,'digital-card-store',true);
?><link rel="stylesheet" href="assets/creative-digital.css?v=1.80.0">
<h1>Digital card store.</h1><p>Sell personalized greetings from your publicly published cards. These are separate from printed cards, with no printing, stock or shipping.</p>
<div class="azh-store-actions"><a class="azh-store-button" href="creative-studio.php?tool=cards">My Cards</a><a class="azh-store-button" href="creative-library.php?view=digital">Free digital greetings</a><a class="azh-store-button" href="my-digital-cards.php">My purchased cards</a><?php if(az_has_role($user,'model')||az_has_role($user,'admin')): ?><a class="azh-store-button" href="card-campaigns.php">Card campaigns</a><a class="azh-store-button" href="card-sales.php">Card sales &amp; earnings</a><?php endif; ?></div>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php elseif(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Digital store updated.</p><?php endif; ?>
<section class="azh-store-panel"><h2>Verified digital sales</h2><p>Merchandise amounts after discounts, before payout fees or taxes. Refunds and disputed amounts are tracked separately. Earnings are not automatically paid out.</p>
<div class="azh-digital-stats"><?php foreach(['live','test'] as $mode): $s=array_column($totals,null,'mode')[$mode]??[]; ?><div><strong><?= $mode==='live'?'Live payments':'Test payments' ?></strong><p><?= (int)($s['orders']??0) ?> verified orders · $<?= number_format((int)($s['paid_cents']??0)/100,2) ?></p><small>Refunds $<?= number_format((int)($s['refunded_cents']??0)/100,2) ?> · Disputed $<?= number_format((int)($s['disputed_cents']??0)/100,2) ?></small></div><?php endforeach; ?></div></section>
<section class="azh-store-panel"><h2>List a digital card</h2>
<?php if(!$cards): ?><p>Publish one of your cards publicly in My Cards before submitting it. Club-only or private designs cannot be listed.</p>
<?php else: ?><form method="post" class="azh-store-form" id="digital-listing-form">
<?php az_shop_form_hidden('submit'); ?>
<label class="azh-store-wide">Published card<select name="card" id="digital-source" required><option value="">Choose your card</option><?php foreach($cards as $c): ?><option value="<?= az_h($c['card_id']) ?>" data-version="<?= az_h($c['version_id']) ?>"><?= az_h($c['name']) ?></option><?php endforeach; ?></select></label>
<input type="hidden" name="version" id="digital-source-version" value="">
<label>Listing title<input name="title" maxlength="160" required value="<?= az_h(is_string($_POST['title']??null)?$_POST['title']:'') ?>"></label>
<label>Price (USD)<input name="price" inputmode="decimal" type="number" step=".01" min=".50" max="10000" required></label>
<label class="azh-store-wide">Description<textarea name="description" maxlength="2000" rows="3"></textarea></label>
<label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="rights" value="1" required>I own or have permission to sell and share this exact card and its media. Buyers may personalize and privately share the approved design.</label>
<p class="azh-store-wide azh-store-note">Staff approve each exact published edition. Changing the public card stops new sales until the updated edition is reviewed. Existing purchases retain the purchased design.</p>
<div class="azh-store-wide"><button class="azh-store-button azh-store-button-primary" type="submit">Submit digital listing for review</button></div>
</form><?php endif; ?></section>
<section class="azh-store-panel"><h2>Your digital listings</h2>
<?php foreach($rows['items'] as $e): ?>
<article class="azh-digital-record"><h3><?= az_h($e['title']) ?></h3><p><?= az_h(az_digital_edition_status($db,$e)) ?> · $<?= number_format((int)$e['price_cents']/100,2) ?> · <?= az_h(substr($e['created_at'],0,10)) ?></p>
<?php if($e['review_note']!==''): ?><p><?= nl2br(az_h($e['review_note'])) ?></p><?php endif; ?>
<div class="azh-store-actions">
<?php if(in_array($e['state'],['pending','approved'],true)): ?><a class="azh-store-button" href="creator-card.php?digitalEdition=<?= az_h($e['id']) ?>">Preview edition</a><?php endif; ?>
<?php if(!empty($e['product_id'])&&az_digital_product_edition($db,$e['product_id'])): ?><a class="azh-store-button" href="shop-product.php?id=<?= az_h($e['product_id']) ?>&amp;digitalEdition=<?= az_h($e['id']) ?>">Shop listing</a><?php endif; ?>
<?php if($e['state']==='pending'||($e['state']==='approved'&&!empty($e['product_id']))): ?><form method="post"><?php az_digital_edition_hidden($e,'listing'); ?><button class="azh-store-button" name="listingAction" value="<?= $e['state']==='pending'?'withdraw':($e['product_state']==='active'?'pause':'resume') ?>"><?= $e['state']==='pending'?'Withdraw submission':($e['product_state']==='active'?'Pause sales':'Resume sales') ?></button></form><?php endif; ?>
</div></article>
<?php endforeach; if(!$rows['items']): ?><p>No digital listings yet.</p><?php endif; ?>
<?php if($page>1): ?><a class="azh-store-button" href="?page=<?= $page-1 ?>">Previous</a><?php endif; ?> <?php if($rows['more']): ?><a class="azh-store-button" href="?page=<?= $page+1 ?>">Next</a><?php endif; ?></section>
<?php if(az_has_role($user,'model')): ?><section class="azh-store-panel" id="club-rewards"><h2>Club membership rewards</h2><p>Offer one free personalized digital card per current member, per reward. Recipients can view the approved public design while the member's tier and reward remain eligible. This never gives a recipient access to private Club posts.</p>
<?php if($tiers&&$eligible): ?><form class="azh-store-form" method="post"><?php az_shop_form_hidden('reward'); ?>
<label>Digital listing<select name="edition" aria-label="Digital listing" required><?php foreach($eligible as $e): ?><option value="<?= az_h($e['id']) ?>"><?= az_h($e['title']) ?></option><?php endforeach; ?></select></label>
<label>Approved Club tier<select name="tier" aria-label="Approved Club tier" required><?php foreach($tiers as $t): ?><option value="<?= az_h($t['id']) ?>"><?= az_h($t['title']) ?></option><?php endforeach; ?></select></label>
<div class="azh-store-wide"><button class="azh-store-button azh-store-button-primary">Offer Club reward</button></div>
</form><?php else: ?><p>An approved Shop listing and an approved membership tier are required. <a href="creator-club.php">Manage Club tiers</a></p><?php endif; ?>
<?php foreach($rewards as $r): ?><div class="azh-digital-record"><strong><?= az_h($r['title']) ?> · <?= az_h($r['tier_title']) ?></strong><p><?= !$r['active']?'Paused':(az_digital_reward_product($db,$r)?'Available to eligible members':'Listing no longer available') ?></p>
<?php if($r['active']): ?><form method="post"><?php az_shop_form_hidden('pauseReward'); ?><input type="hidden" name="id" value="<?= az_h($r['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$r['revision'] ?>"><button class="azh-store-button">Pause reward</button></form><?php endif; ?></div><?php endforeach; ?>
</section><?php endif; ?>
<script type="module" src="assets/creative-digital.js?v=1.80.0"></script>
<?php az_shop_page_end(true); ?>
