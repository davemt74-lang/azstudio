<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/creative-digital-view.php';
az_digital_page_headers();$user=az_current_user();
$id=is_string($_GET['id']??null)?$_GET['id']:'';
if(!$user)az_redirect('login.php?return='.rawurlencode(az_shop_auth_return('club-digital-card.php?id='.$id)));
$error='';$reward=null;$product=null;$mode=null;
try {
    $db=az_digital_db();
    $reward=az_digital_reward_row($db,$id);
    $mode=az_digital_reward_access($db,(int)$user['id'],$reward);
    $product=az_digital_reward_product($db,$reward);
    if(!$mode||!$product)az_digital_missing();
    if(!az_card_campaign_claim_open($db,$reward,$user)&&($_SERVER['REQUEST_METHOD']??'GET')!=='POST')throw new AzHttpError(409,'This collectible claim window has closed. Previously claimed greetings remain in My digital cards.','campaign_claim_closed');
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        az_require_csrf();
        az_digital_claim_reward(az_shop_buyer(),['id'=>$id]+$_POST);
        az_redirect('my-digital-cards.php?saved=1');
    }
}catch(Throwable $e){$error=az_digital_page_error($e);}
az_shop_page_start('Club digital reward',$user,'creator-clubs',true);
?><link rel="stylesheet" href="assets/creative-digital.css?v=1.80.0"><h1>Club digital reward.</h1>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><p><a href="creator-club-workspace.php">My Clubs</a> · <a href="my-digital-cards.php">My digital cards</a></p><?php else: ?>
<section class="azh-store-panel"><h2><?= az_h($product['title']) ?></h2><p>Included with your current Club tier<?= $mode==='test'?' · Test access':'' ?>. No payment or physical delivery.</p>
<a class="azh-store-button" href="<?= az_h($product['creativeCard']['url']) ?>">Preview digital card</a>
<form method="post" class="azh-store-form"><?php az_shop_form_hidden('claim');az_digital_personalization_fields($_POST); ?>
<p class="azh-store-note azh-store-wide">One greeting with this reward. Its shared link works while your membership and the reward are eligible. If you have already claimed it, open the existing greeting in My digital cards.</p>
<div class="azh-store-wide"><button class="azh-store-button azh-store-button-primary">Claim digital greeting</button></div></form></section><?php endif; ?>
<?php az_shop_page_end(true); ?>
