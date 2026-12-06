<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/creative-digital-view.php';
az_digital_page_headers();$user=az_current_user();
if(!$user)az_redirect('login.php?return=my-digital-cards.php');
$error='';$rows=['items'=>[],'more'=>false];$page=1;
try {
    $db=az_digital_db();
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        az_require_csrf();az_digital_customer_update(az_shop_buyer(),$_POST);
        az_redirect('my-digital-cards.php?saved=1');
    }
}catch(Throwable $e){$error=az_digital_page_error($e);}
try {
    $db=az_digital_db();$page=az_integer($_GET['page']??1,1,100000,'Page');
    $rows=az_digital_customer_rows($db,(int)$user['id'],$page);
}catch(Throwable $e){$error=$error?:az_digital_page_error($e);}
az_shop_page_start('My digital cards',$user,'my-digital-cards',true);
?><link rel="stylesheet" href="assets/creative-digital.css?v=1.80.0"><h1>My digital cards.</h1><p>Your personalized greetings from verified purchases and Club rewards. Only people with your private link can open a shared greeting. You can disable or replace the link at any time.</p>
<div class="azh-store-actions"><a class="azh-store-button" href="shop.php">Browse Shop</a><a class="azh-store-button" href="shop-orders.php">My orders</a><a class="azh-store-button" href="creator-club-workspace.php">My Clubs</a><a class="azh-store-button" href="digital-gifts.php">Delivery history</a><a class="azh-store-button" href="digital-gifts.php?view=occasions">Occasion reminders</a></div>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php elseif(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Greeting saved.</p><?php endif; ?>
<?php foreach($rows['items'] as $d): ?><article class="azh-store-panel">
<h2><?= az_h($d['title']) ?></h2><p><?= $d['source']==='reward'?'Club reward':'Purchased greeting' ?><?= $d['mode']==='test'?' · Test only':'' ?> · <?= $d['available']?'Available':'Access unavailable' ?></p>
<?php if($d['available']): ?>
<?php if($d['share_token']): $url=az_url('digital-card.php?delivery='.$d['share_token']); ?>
<div class="azh-store-form"><label class="azh-store-wide">Private recipient link<input readonly data-digital-share value="<?= az_h($url) ?>"></label><div class="azh-store-actions azh-store-wide"><a class="azh-store-button azh-store-button-primary" href="<?= az_h($url) ?>" target="_blank" rel="noopener noreferrer">Open greeting</a><button type="button" class="azh-store-button" data-digital-copy>Copy link</button><a class="azh-store-button" href="digital-gifts.php?card=<?= az_h($d['id']) ?>">Send or schedule card</a><span role="status" data-digital-copy-status></span></div></div>
<?php else: ?><p class="azh-store-note">Sharing is disabled for this greeting. Create a new private link when ready.</p><?php endif; ?>
<details><summary>Edit personalization</summary><form method="post" class="azh-store-form"><?php az_digital_edition_hidden($d,'save');az_digital_personalization_fields($d); ?><div class="azh-store-wide"><button class="azh-store-button">Save greeting</button></div></form></details>
<form class="azh-store-actions" method="post"><?php az_shop_form_hidden('rotate'); ?><input type="hidden" name="id" value="<?= az_h($d['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$d['revision'] ?>"><button class="azh-store-button"><?= $d['share_token']?'Replace private link':'Create private link' ?></button></form>
<?php else: ?><p class="azh-store-note">This design's payment, membership or publishing access is no longer valid. Contact support if you believe this is incorrect.</p><?php endif; ?>
<?php if($d['share_token']): ?><form method="post"><?php az_digital_edition_hidden($d,'revoke'); ?><button class="azh-store-button">Disable sharing</button></form><?php endif; ?>
</article><?php endforeach; if(!$rows['items']): ?><section class="azh-store-panel"><h2>No greetings yet</h2><p>Purchase a personalized digital card or claim one from a Club. Your card appears here after verified payment or a valid membership claim.</p></section><?php endif; ?>
<?php if($page>1): ?><a class="azh-store-button" href="?page=<?= $page-1 ?>">Previous</a><?php endif; ?> <?php if($rows['more']): ?><a class="azh-store-button" href="?page=<?= $page+1 ?>">Next</a><?php endif; ?>
<script type="module" src="assets/creative-digital.js?v=1.80.0"></script>
<?php az_shop_page_end(true); ?>
