<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/creative-digital-view.php';
require_once __DIR__.'/includes/creative-gift-view.php';
az_digital_page_headers();
$error='';$stopped=false;
try {
    if(!az_is_installed())az_gift_missing();
    $token=az_creative_project_id($_GET['token']??null);
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        az_require_csrf();az_gift_optout($token,true);
        az_redirect('digital-gift-optout.php?token='.$token);
    }
    $stopped=az_gift_optout($token,false);
}catch(Throwable $e){$error=az_digital_page_error($e);}
az_gift_public_start('Digital gift email preferences');
?>
<?php if($error): ?><p class="azh-gift-alert" role="alert"><?= az_h($error) ?></p><?php elseif($stopped): ?><p class="azh-gift-success" role="status">Future AZHottie digital gift emails to this address are blocked.</p><p>This does not change account or order emails, or the availability of any private greeting links.</p><?php else: ?>
<p>You can stop future digital gift emails to the address that received this link. No account is required; this does not change purchase receipts or card access.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>"><button type="submit">Stop future digital gift emails</button></form><?php endif; ?>
<?php az_gift_public_end(); ?>
