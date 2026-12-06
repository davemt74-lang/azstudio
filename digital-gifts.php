<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
require_once __DIR__.'/includes/creative-digital-view.php';
require_once __DIR__.'/includes/creative-gift-view.php';
az_digital_page_headers();$user=az_current_user();
$rawCard=$_GET['card']??null;$cardId=is_string($rawCard)&&az_valid_id($rawCard)?$rawCard:null;
$view=($_GET['view']??'')==='occasions'?'occasions':(($_GET['view']??'')==='thanks'?'thanks':'deliveries');
$path='digital-gifts.php?'.http_build_query(array_filter(['view'=>$view,'card'=>$cardId]));
if(!$user)az_redirect('login.php?return='.rawurlencode($path));
$error='';$card=null;$available=false;$history=['items'=>[],'more'=>false];$thanks=['items'=>[],'more'=>false];$occasions=[];$page=1;$canQueue=false;$mailReady=false;$workerFinished=null;
try {
    $db=az_gift_db();$owner=(int)$user['id'];
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        az_require_csrf();$user=az_shop_buyer();$action=az_text($_POST['action']??'',24,'Gift action');
        if(str_starts_with($action,'occasion')){
            az_gift_occasion_manage($user,$_POST);
            az_redirect('digital-gifts.php?view=occasions&saved=1');
        }
        $job=az_gift_manage($user,$_POST);
        $postedCard=az_creative_project_id($_POST['cardId']??null);
        az_redirect('digital-gifts.php?card='.$postedCard.'&saved=1#gift-'.$job);
    }
}catch(Throwable $e){$error=az_digital_page_error($e);}
try {
    $db=az_gift_db();$owner=(int)$user['id'];$page=az_integer($_GET['page']??1,1,100000,'Page');
    if($rawCard!==null&&$cardId===null)az_gift_missing();
    if($cardId!==null){
        $card=az_gift_card_row($db,$owner,$cardId);$available=az_gift_card_available($db,$card);
        if($available){
            $q=$db->prepare("SELECT 1 FROM creative_gift_jobs WHERE delivery_id=? AND share_fingerprint=? AND status NOT IN ('cancelled','suppressed') LIMIT 1");
            $q->execute([$cardId,az_gift_share_fingerprint($card)]);$canQueue=!$q->fetchColumn();
        }
    }
    $cfg=az_shop_mail_settings();$mailReady=$cfg['ready']&&$cfg['giftsEnabled'];
    $workerFinished=$db->query('SELECT last_finished FROM creative_gift_health WHERE id=1')->fetchColumn();
    if($view==='occasions')$occasions=az_gift_occasion_rows($db,$owner);
    elseif($view==='thanks')$thanks=az_gift_thanks_rows($db,$owner,$cardId,$page);
    else {$history=az_gift_history($db,$owner,$cardId,$page);$thanks=az_gift_thanks_rows($db,$owner,$cardId,1);}
}catch(Throwable $e){$error=$error?:az_digital_page_error($e);}
az_shop_page_start('Digital gifting',$user,'my-digital-cards',true);
?><link rel="stylesheet" href="assets/creative-gifts.css?v=1.81.0"><h1>Digital gifting.</h1><p>Send a personal card, choose a special date, and keep track of delivery. Your messages remain inside the private card.</p>
<nav class="azh-store-actions" aria-label="Digital gifts"><a class="azh-store-button" href="my-digital-cards.php">My digital cards</a>
<a class="azh-store-button" href="digital-gifts.php"<?= $view==='deliveries'?' aria-current="page"':'' ?>>Delivery history</a>
<a class="azh-store-button" href="digital-gifts.php?view=occasions"<?= $view==='occasions'?' aria-current="page"':'' ?>>Occasion reminders</a>
<a class="azh-store-button" href="digital-gifts.php?view=thanks"<?= $view==='thanks'?' aria-current="page"':'' ?>>Thank-yous</a></nav>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php elseif(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Gift settings saved. Delivery status is shown below.</p><?php endif; ?>
<?php if(!$error&&(!$workerFinished||strtotime($workerFinished)<time()-1200)): ?><p class="azh-store-note">The private background worker has not finished recently. Scheduled gifts and reminders wait until the host's mail cron runs. Your private links still work.</p><?php endif; ?>
<?php if($view==='occasions'): ?>
<section class="azh-store-panel"><h2>Remember a special occasion</h2><p>Get an account notification at 9 a.m. in the selected time zone, on your chosen reminder day. A reminder never purchases or sends a card for you. February 29 repeats on February 28 in non-leap years.</p>
<form method="post" class="azh-store-form"><?php az_shop_form_hidden('occasionCreate');az_gift_occasion_fields(); ?><div class="azh-store-wide"><button class="azh-store-button azh-store-button-primary">Save reminder</button></div></form></section>
<section class="azh-store-panel"><h2>Saved occasions</h2>
<?php foreach($occasions as $o): ?><article class="azh-gift-record"><h3><?= az_h($o['label']) ?></h3><p><?= az_h(ucfirst($o['kind'])) ?> · <?= (int)$o['annual']?'Yearly':'One time' ?> · <?= az_h($o['occurrence_date']) ?></p>
<p><?= $o['active']?'Next reminder: '.az_h(az_gift_local((int)$o['next_epoch'],$o['zone'])):'Paused or complete' ?><?= $o['last_notified_date']?' · Last reminded for '.az_h($o['last_notified_date']):'' ?></p>
<details><summary><?= $o['active']?'Edit reminder':'Edit or resume reminder' ?></summary><form method="post" class="azh-store-form"><?php az_shop_form_hidden('occasionEdit'); ?><input type="hidden" name="occasionId" value="<?= az_h($o['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$o['revision'] ?>"><?php az_gift_occasion_fields($o); ?><div class="azh-store-wide"><button class="azh-store-button">Save active reminder</button></div></form></details>
<div class="azh-store-actions"><?php if($o['active']): ?><form method="post"><?php az_shop_form_hidden('occasionPause'); ?><input type="hidden" name="occasionId" value="<?= az_h($o['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$o['revision'] ?>"><button class="azh-store-button">Pause reminder</button></form><?php endif; ?>
<details><summary>Remove occasion</summary><form method="post"><?php az_shop_form_hidden('occasionDelete'); ?><input type="hidden" name="occasionId" value="<?= az_h($o['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$o['revision'] ?>"><button class="azh-store-button">Confirm removal</button></form></details></div></article><?php endforeach; ?>
<?php if(!$occasions): ?><p>Save your first birthday, anniversary or occasion above.</p><?php endif; ?></section>
<?php elseif($view==='deliveries'): ?>
<?php if($card): ?><section class="azh-store-panel"><h2>Send <?= az_h($card['title']) ?></h2>
<?php if($available): $url=az_url('digital-card.php?delivery='.$card['share_token']); ?>
<p>Delivery emails use the current saved personalization. Replacing or disabling the private link cancels unsent deliveries. Edit the greeting in My digital cards before sending.</p>
<div class="azh-store-form"><label class="azh-store-wide">Private recipient link<input readonly data-digital-share value="<?= az_h($url) ?>"></label><div class="azh-store-wide azh-store-actions"><a class="azh-store-button" href="<?= az_h($url) ?>" target="_blank" rel="noopener noreferrer">Preview greeting</a><button class="azh-store-button" type="button" data-digital-copy>Copy link</button><span role="status" data-digital-copy-status></span></div></div>
<?php if(!$mailReady): ?><p class="azh-store-note">Gift email is paused or not configured. You can save a delivery, or copy the link instead. A job more than 24 hours past its scheduled time expires rather than surprise-sending later.</p><?php endif; ?>
<?php if($canQueue): ?><form method="post" class="azh-store-form azh-gift-form" data-gift-form><?php az_shop_form_hidden('queue'); ?><input type="hidden" name="cardId" value="<?= az_h($card['id']) ?>"><input type="hidden" name="cardRevision" value="<?= (int)$card['revision'] ?>"><?php az_gift_send_fields($card,$user); ?><div class="azh-store-wide"><button type="submit" class="azh-store-button azh-store-button-primary">Queue card delivery</button></div></form><?php else: ?><p>Manage this link's existing delivery below. Another copy requires explicit confirmation.</p><?php endif; ?>
<?php else: ?><p class="azh-store-note">The card is no longer available or sharing is disabled. New delivery and resend are unavailable. <a href="my-digital-cards.php">Manage your cards</a>.</p><?php endif; ?></section>
<?php else: ?><section class="azh-store-panel"><h2>Choose a card to send</h2><p>From My digital cards, open Send or schedule for any purchased greeting or eligible Club reward. Your delivery history appears below.</p><a class="azh-store-button azh-store-button-primary" href="my-digital-cards.php">Choose from My digital cards</a></section><?php endif; ?>
<section class="azh-store-panel"><h2>Delivery history</h2><p>Sent means your message was accepted by the mail server, not that it reached or was opened in the recipient's inbox. A sending or uncertain email cannot be recalled. Disabling its private link prevents future viewing.</p>
<?php foreach($history['items'] as $job): ?><article class="azh-gift-record" id="gift-<?= az_h($job['id']) ?>"><h3><?= az_h($job['title']) ?></h3><strong class="azh-gift-status"><?= az_h(az_gift_status_label($job)) ?></strong>
<p>To <?= az_h($job['email']) ?><?= $job['mode']==='test'?' · Test delivery':'' ?><?= $job['parent_id']?' · Another copy':'' ?></p><p>Delivery time: <?= az_h(az_gift_local((int)$job['due_epoch'],$job['zone'])) ?> · Attempt<?= (int)$job['attempts']===1?'':'s' ?> <?= (int)$job['attempts'] ?></p>
<?php if($job['accepted_at']): ?><p>Accepted at <?= az_h(az_gift_local(strtotime($job['accepted_at']),$job['zone'])) ?></p><?php endif; ?>
<?php if($job['result_code']==='delivery_rate_limit'): ?><p class="azh-store-note">The delivery rate limit has been reached. Wait for the queue, or use the private link instead.</p><?php endif; ?>
<?php if(!$job['current']): ?><p class="azh-store-note">This private link is no longer available for sending.</p><?php endif; ?>
<?php if($job['status']==='uncertain'): ?><p class="azh-store-note">The mail server may already have accepted the email. Automatic retry is disabled.</p><?php endif; ?>
<?php $q=$db->prepare('SELECT attempt_number,status,result_code,started_at,finished_at FROM creative_gift_attempts WHERE job_id=? ORDER BY attempt_number DESC LIMIT 10');$q->execute([$job['id']]);$attempts=$q->fetchAll();if($attempts): ?><details><summary>Attempt history</summary><ul><?php foreach($attempts as $attempt): ?><li>Attempt <?= (int)$attempt['attempt_number'] ?> · <?= az_h(ucfirst($attempt['status'])) ?> · <?= az_h(az_gift_local(strtotime($attempt['started_at']),$job['zone'])) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
<?php $safe=in_array($job['status'],[...AZ_GIFT_PENDING,'failed','expired'],true); ?>
<?php if($job['current']&&$safe): $editCard=['mode'=>$job['mode']]; ?><details><summary>Edit recipient or delivery time</summary><form class="azh-store-form azh-gift-form" data-gift-form method="post"><?php az_gift_action_hidden($job,'edit');az_gift_send_fields($editCard,$user,$job); ?><div class="azh-store-wide"><button class="azh-store-button">Save delivery</button></div></form></details><?php endif; ?>
<div class="azh-store-actions">
<?php if(!$cardId): ?><a class="azh-store-button" href="digital-gifts.php?card=<?= az_h($job['delivery_id']) ?>">Manage greeting</a><?php endif; ?>
<?php if($safe): ?><form method="post"><?php az_gift_action_hidden($job,'cancel'); ?><button class="azh-store-button">Cancel delivery</button></form><?php endif; ?>
<?php if($job['current']&&in_array($job['status'],['failed','expired','blocked','retry_wait'],true)): ?><form method="post"><?php az_gift_action_hidden($job,'retry'); ?><button class="azh-store-button">Retry now</button></form><?php endif; ?>
</div>
<?php if($job['current']&&in_array($job['status'],['accepted','uncertain'],true)): ?><details><summary>Send another copy</summary><form method="post" class="azh-store-form"><?php az_gift_action_hidden($job,'resend'); ?><label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="confirm" value="1" required>Another copy may reach this recipient.</label><div class="azh-store-wide"><button class="azh-store-button">Confirm resend</button></div></form></details><?php endif; ?></article><?php endforeach; ?>
<?php if(!$history['items']): ?><p>No email deliveries yet. Private links still work without email.</p><?php endif; ?>
<?php if($page>1): ?><a class="azh-store-button" href="<?= az_h($path.'&page='.($page-1)) ?>">Previous</a><?php endif; ?> <?php if($history['more']): ?><a class="azh-store-button" href="<?= az_h($path.'&page='.($page+1)) ?>">Next</a><?php endif; ?></section>
<?php endif; ?>
<?php if($view!=='occasions'): ?><section class="azh-store-panel"><h2>Thank-you responses</h2><p>These are voluntary notes from someone with a private card link. Opening a card is not tracked or treated as a response.</p>
<?php foreach($thanks['items'] as $response): ?><article class="azh-gift-record"><h3><?= az_h($response['title']) ?></h3><strong><?= az_h(AZ_GIFT_REACTIONS[$response['reply']['reaction']??'']??'Thank-you') ?></strong><p class="azh-gift-message"><?= az_h($response['reply']['message']??'') ?></p><small><?= az_h($response['created_at']) ?></small></article><?php endforeach; ?>
<?php if(!$thanks['items']): ?><p>No thank-yous yet.</p><?php endif; ?>
<?php if($view==='deliveries'&&$thanks['more']): ?><a class="azh-store-button" href="digital-gifts.php?view=thanks<?= $cardId?'&amp;card='.az_h($cardId):'' ?>">All thank-yous</a><?php elseif($view==='thanks'): ?><?php if($page>1): ?><a class="azh-store-button" href="<?= az_h($path.'&page='.($page-1)) ?>">Previous</a><?php endif; ?> <?php if($thanks['more']): ?><a class="azh-store-button" href="<?= az_h($path.'&page='.($page+1)) ?>">Next</a><?php endif; ?><?php endif; ?></section><?php endif; ?>
<script type="module" src="assets/creative-digital.js?v=1.80.0"></script><script type="module" src="assets/creative-gifts.js?v=1.81.0"></script>
<?php az_shop_page_end(true); ?>
