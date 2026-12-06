<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/creative-digital-view.php';
$user=az_require_admin();az_digital_page_headers();
$error='';$rows=['items'=>[],'more'=>false];$page=1;$all=($_GET['view']??'')==='all';
try {
    $db=az_digital_db();
    if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        az_require_csrf();$user=az_require_admin();
        if(($_POST['action']??'')==='review')az_digital_review($user,$_POST);
        elseif(($_POST['action']??'')==='listing'){
            if(($_POST['listingAction']??'')==='revoke'&&!az_bool($_POST['confirm']??false,'Confirm removal'))
                throw new AzHttpError(400,'Confirm removal of all delivery access.','confirmation_required');
            az_digital_listing_action($user,['action'=>$_POST['listingAction']??'']+$_POST);
        } else throw new AzHttpError(400,'Choose a review action.','invalid_action');
        try { az_commerce_dispatch(30); } catch(Throwable $deliveryError) { az_log_exception($deliveryError); }
        az_redirect('shop-digital-reviews.php?saved=1&view='.($all?'all':'pending'));
    }
} catch(Throwable $e){$error=az_digital_page_error($e);}
try {
    $db=az_digital_db();$page=az_integer($_GET['page']??1,1,100000,'Page');
    $rows=az_digital_edition_rows($db,null,$page,!$all);
}catch(Throwable $e){$error=$error?:az_digital_page_error($e);}
az_shop_page_start('Digital card reviews',$user,'shop-digital-reviews',true);
?><link rel="stylesheet" href="assets/creative-digital.css?v=1.80.0">
<h1>Digital card reviews.</h1><p>Approve a creator's exact public design for digital gifting. Digital sales do not create print or shipping jobs.</p>
<?php az_shop_admin_navigation('shop-digital-reviews.php'); ?>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php elseif(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Review saved.</p><?php endif; ?>
<div class="azh-store-actions"><a class="azh-store-button<?= !$all?' azh-store-button-primary':'' ?>" href="?view=pending">Awaiting review</a><a class="azh-store-button<?= $all?' azh-store-button-primary':'' ?>" href="?view=all">All editions</a></div>
<?php foreach($rows['items'] as $e): ?><article class="azh-store-panel azh-digital-review">
<h2><?= az_h($e['title']) ?></h2><p><?= az_h($e['creator_name']) ?> · <?= az_h(az_digital_edition_status($db,$e)) ?> · $<?= number_format((int)$e['price_cents']/100,2) ?></p><p><?= nl2br(az_h($e['description'])) ?></p>
<?php if(in_array($e['state'],['pending','approved','revoked'],true)): ?><div class="azh-store-actions"><a class="azh-store-button" href="creator-card.php?digitalEdition=<?= az_h($e['id']) ?>">Review exact artwork</a><a class="azh-store-button" href="creator-card.php?id=<?= az_h($e['card_id']) ?>">View currently published card</a></div><?php endif; ?>
<?php if($e['state']==='pending'): ?><form method="post" class="azh-store-form"><?php az_digital_edition_hidden($e,'review'); ?>
<label class="azh-store-wide">Review feedback (required if declined)<textarea name="note" maxlength="1000" rows="3"></textarea></label>
<div class="azh-store-actions azh-store-wide"><button class="azh-store-button azh-store-button-primary" name="decision" value="approve">Approve &amp; list in Shop</button><button class="azh-store-button" name="decision" value="decline">Request changes</button></div></form>
<?php elseif($e['state']==='approved'): ?>
<?php if(!empty($e['product_id'])): ?><form method="post"><?php az_digital_edition_hidden($e,'listing'); ?><button class="azh-store-button" name="listingAction" value="<?= $e['product_state']==='active'?'pause':'resume' ?>"><?= $e['product_state']==='active'?'Pause new sales':'Resume sales' ?></button></form><?php endif; ?>
<details><summary>Moderation removal</summary><p>Only for removal of an unsafe or unauthorized edition. Unlike pausing sales, this revokes existing delivery links. Any refunds must be reconciled separately.</p><form method="post" class="azh-store-form"><?php az_digital_edition_hidden($e,'listing'); ?><label class="azh-store-checkbox azh-store-wide"><input type="checkbox" name="confirm" value="1" required>Confirm delivery revocation for this edition.</label><div><button class="azh-store-button" name="listingAction" value="revoke">Revoke edition</button></div></form></details>
<?php endif; if($e['review_note']!==''): ?><p>Review feedback: <?= nl2br(az_h($e['review_note'])) ?></p><?php endif; ?></article><?php endforeach; ?>
<?php if(!$rows['items']): ?><section class="azh-store-panel"><p>No <?= $all?'submitted editions':'pending reviews' ?>.</p></section><?php endif; ?>
<?php if($page>1): ?><a class="azh-store-button" href="?view=<?= $all?'all':'pending' ?>&amp;page=<?= $page-1 ?>">Previous</a><?php endif; ?> <?php if($rows['more']): ?><a class="azh-store-button" href="?view=<?= $all?'all':'pending' ?>&amp;page=<?= $page+1 ?>">Next</a><?php endif; ?>
<?php az_shop_page_end(true); ?>
