<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/creative-digital-view.php';
require_once __DIR__.'/includes/creative-gift-view.php';
az_digital_page_headers();
$error='';$sent=false;$card=null;$token='';
try {
    if(!az_is_installed()||!az_gift_ready(az_db()))az_gift_missing();
    $token=az_creative_project_id($_GET['delivery']??null);
    $card=az_digital_delivery_public($token)['greeting'];
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        az_require_csrf();az_account_throttle('digital-gift-thanks',20,900);
        az_gift_thanks_send($token,$_POST);
        try {az_commerce_dispatch(20);} catch(Throwable $e){error_log('AZHottie thank-you dispatch deferred.');}
        az_redirect('digital-card-thanks.php?delivery='.$token);
    }
    $sent=az_gift_thanks_exists(az_db(),$card);
}catch(Throwable $e){$error=az_digital_page_error($e);}
az_gift_public_start('Thank the sender');
?>
<?php if($error): ?><p role="alert" class="azh-gift-alert"><?= az_h($error) ?></p><?php elseif($sent): ?><p role="status" class="azh-gift-success">Your thank-you has been saved for the card's sender.</p><?php else: ?>
<p>A thank-you is optional. No account, email address or other contact information is required. The sender will see the reaction and note you choose.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
<label>Your reply<select name="reaction" aria-label="Your reply"><?php foreach(AZ_GIFT_REACTIONS as $key=>$label): ?><option value="<?= $key ?>"><?= az_h($label) ?></option><?php endforeach; ?></select></label>
<label>Personal note (optional)<textarea name="message" aria-label="Personal note (optional)" rows="4" maxlength="300"></textarea></label>
<button type="submit">Send thank-you</button></form><?php endif; ?>
<?php if($token!==''): ?><p><a href="<?= az_h(az_url('digital-card.php?delivery='.$token)) ?>">Return to the card</a></p><?php endif; ?>
<?php az_gift_public_end(); ?>
