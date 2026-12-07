<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
$user=az_require_auth();az_card_campaign_headers();
try{$user=az_card_campaign_author($user);}catch(AzHttpError $e){http_response_code($e->status);az_shop_page_start('Card sales',$user,'shop');echo '<h1>Access unavailable.</h1><p>'.az_h($e->getMessage()).'</p>';az_shop_page_end();exit;}$error='';$report=null;$campaigns=[];$owners=[];$selected=null;$balance=null;$owner=(int)$user['id'];$period='90';$page=1;$admin=($_GET['admin']??'')==='1';
try{
    if($admin)az_shop_admin($user);
    $db=az_card_campaign_db();
    $owner=az_integer($_GET['owner']??$owner,1,PHP_INT_MAX,'Creator account');
    if($owner!==(int)$user['id']&&!$admin)az_card_campaign_missing();
    $target=az_card_campaign_author(az_account_user($owner)??[]);
    if($admin)$owners=$db->query("SELECT DISTINCT u.id,u.name FROM users u JOIN user_roles r ON r.user_id=u.id AND r.role IN ('model','admin') WHERE u.status='active' ORDER BY u.name,u.id")->fetchAll();
    $period=az_enum($_GET['period']??'90',['30','90','365','all'],'Date range');
    $selected=az_text($_GET['campaign']??'',32,'Campaign')?:null;
    $page=az_integer($_GET['page']??1,1,100000,'Page');
    $q=$db->prepare('SELECT id,title FROM creative_card_campaigns WHERE owner_id=? ORDER BY created_at DESC,id');$q->execute([$owner]);$campaigns=$q->fetchAll();
    $report=az_card_campaign_sales_report($user,$owner,$period,$selected,$page);
    if(az_has_role($target,'model'))$balance=az_payout_model_balance($owner);
}catch(Throwable $e){$error=az_card_campaign_error($e);}
az_shop_page_start('Card sales & earnings',$user,'card-sales',true);
$money=static fn($v)=>'$'.number_format((int)$v/100,2);
?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0">
<div class="az-card-campaign-heading"><div><p class="az-card-campaign-label">CREATOR COMMERCE</p><h1>Card sales &amp; earnings.</h1><p>Verified merchandise sales, not customer tax, shipping, card opens or estimated marketing reach.</p></div><a class="azh-store-button" href="card-campaigns.php<?= $admin?'?review=1':'' ?>">Card campaigns</a></div>
<?php if($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php else: ?>
<section class="azh-store-panel"><form class="azh-store-form" method="get">
<?php if($admin): ?><input type="hidden" name="admin" value="1"><label>Creator<select name="owner"><?php foreach($owners as $u): ?><option value="<?= (int)$u['id'] ?>"<?= (int)$u['id']===$owner?' selected':'' ?>><?= az_h($u['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
<label>Date range<select name="period"><?php foreach(['30'=>'Last 30 days','90'=>'Last 90 days','365'=>'Last year','all'=>'All verified history'] as $v=>$label): ?><option value="<?= $v ?>"<?= $period===(string)$v?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Campaign<select name="campaign"><option value="">All card sales</option><?php foreach($campaigns as $c): ?><option value="<?= az_h($c['id']) ?>"<?= $selected===$c['id']?' selected':'' ?>><?= az_h($c['title']) ?></option><?php endforeach; ?></select></label><button class="azh-store-button">Apply</button></form></section>
<?php foreach(['live','test','offline'] as $mode):
$sums=array_fill_keys(['orders','units','sales_cents','refunds_cents','held_sales_cents','net_cents','commission_cents','settled_cents','reserved_cents'],0);$groups=[];
foreach($report['groups'] as $g)if($g['mode']===$mode){$groups[]=$g;foreach($sums as $k=>$v)$sums[$k]+=(int)$g[$k];}
if($mode==='offline'&&!$groups)continue;
$claims=(int)(array_column($report['claims'],null,'mode')[$mode]['claims']??0);
?><section class="azh-store-panel" data-card-report-mode="<?= $mode ?>"><h2><?= $mode==='live'?'Live sales':($mode==='test'?'Test transactions (not earnings)':'Staff-confirmed offline / external sales') ?></h2><div class="az-card-campaign-metrics">
<?php foreach(['Verified orders'=>$sums['orders'],'Cards sold'=>$sums['units'],'Merchandise sales'=>$money($sums['sales_cents']),'Refunds'=>$money($sums['refunds_cents']),'Disputed / reconciliation hold'=>$money($sums['held_sales_cents']),'Verified net merchandise'=>$money($sums['net_cents']),'Creator commissions'=>$money($sums['commission_cents']),'Free Club claims'=>$claims] as $label=>$value): ?><div><span><?= az_h($label) ?></span><strong><?= az_h((string)$value) ?></strong></div><?php endforeach; ?>
<?php if($mode==='live'): ?><div><span>Allocated to pending payout batches</span><strong><?= $money($sums['reserved_cents']) ?></strong></div><div><span>Recorded settlements / transfers</span><strong><?= $money($sums['settled_cents']) ?></strong></div><?php endif; ?></div>
<h3>Sales by edition and link source</h3><div class="az-card-report-table"><table><thead><tr><th>Edition</th><th>Campaign</th><th>Source</th><th>Orders</th><th>Net merchandise</th><th>Commission</th></tr></thead><tbody><?php foreach($groups as $g): ?><tr><td><?= az_h(ucfirst($g['format'])) ?></td><td><?= az_h(array_column($campaigns,'title','id')[$g['card_campaign_id']]??'Regular sale') ?></td><td><?= az_h(ucfirst($g['source'])) ?></td><td><?= (int)$g['orders'] ?></td><td><?= $money($g['net_cents']) ?></td><td><?= $money($g['commission_cents']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php if(!$groups): ?><p>No verified transactions in this range.</p><?php endif; ?></section><?php endforeach; ?>
<?php if($balance): ?><section class="azh-store-panel"><h2>Existing creator payout ledger</h2><p>All creator commissions, not just the selected campaign or date range. An eligible balance is not a completed payout.</p><div class="az-card-campaign-metrics"><?php foreach(['Available'=>$balance['eligibleCents'],'On hold'=>$balance['heldCents'],'Reserved'=>$balance['reservedCents'],'Recorded paid / transferred'=>$balance['recordedPaidCents'],'Overpayment liability'=>$balance['overpaidCents']] as $label=>$amount): ?><div><span><?= az_h($label) ?></span><strong><?= $money($amount) ?></strong></div><?php endforeach; ?></div><p>Staff manage approvals and verified transfers through existing Commerce &amp; Affiliates. A Connect transfer is not proof of a bank deposit.</p><a class="azh-store-button" href="commerce.php?tab=payouts">Open payout workspace</a></section><?php endif; ?>
<section class="azh-store-panel"><h2>Order history</h2><p>Owned print and digital order snapshots with confirmed Stripe attempts; confirmed offline records are shown separately. Link-source attribution is optional and session-scoped; video and live attribution follow their native checkout records. No buyer names, recipient addresses or private greetings are shown.</p><div class="az-card-report-table"><table><thead><tr><th>Paid date</th><th>Edition</th><th>Mode</th><th>Quantity</th><th>Merchandise</th><th>Refund</th><th>Status</th></tr></thead><tbody><?php foreach($report['orders'] as $o): ?><tr><td><?= az_h(substr($o['paid_at'],0,10)) ?></td><td><?= az_h($o['title']) ?> · <?= az_h($o['format']) ?></td><td><?= az_h($o['mode']) ?></td><td><?= (int)$o['quantity'] ?></td><td><?= $money($o['amount_cents']) ?></td><td><?= $money($o['refunded_cents']) ?></td><td><?= az_h($o['state']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php if(!$report['orders']): ?><p>No order history yet.</p><?php endif; ?><?php $base=['owner'=>$owner,'period'=>$period,'campaign'=>$selected??'']+($admin?['admin'=>1]:[]);if($page>1): ?><a href="?<?= az_h(http_build_query($base+['page'=>$page-1])) ?>">Previous</a><?php endif; ?> <?php if($report['more']): ?><a href="?<?= az_h(http_build_query($base+['page'=>$page+1])) ?>">Next</a><?php endif; ?></section>
<?php endif; az_shop_page_end(true); ?>
