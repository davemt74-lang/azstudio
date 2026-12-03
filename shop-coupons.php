<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';require_once __DIR__.'/includes/shop-store-view.php';
$user=az_require_admin();header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');$error='';$edit=null;
try{
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        az_require_csrf();$lock=az_community_lock();try{
            $body=['id'=>$_POST['id']??'','revision'=>az_integer($_POST['revision']??0,0,PHP_INT_MAX,'Revision'),'code'=>$_POST['code']??'','label'=>$_POST['label']??'',
                'kind'=>$_POST['kind']??'percent','valueAmount'=>az_shop_price_input($_POST['value']??''),'minCents'=>az_shop_price_input($_POST['minimum']??'0'),
                'startsEpoch'=>az_shop_schedule_epoch($_POST['starts']??'','America/Phoenix','start time'),'endsEpoch'=>az_shop_schedule_epoch($_POST['ends']??'','America/Phoenix','end time'),
                'maxUses'=>($_POST['maxUses']??'')===''?null:az_integer($_POST['maxUses'],1,10000000,'Usage limit'),
                'perBuyer'=>($_POST['perBuyer']??'')===''?null:az_integer($_POST['perBuyer'],1,1000000,'Uses per account'),'state'=>$_POST['state']??'draft','requestToken'=>$_POST['requestToken']??''];
            $saved=az_shop_admin_mutate(az_current_user()??[],'coupon',$body);
        }finally{flock($lock,LOCK_UN);fclose($lock);}az_redirect('shop-coupons.php?edit='.$saved['id'].'&saved=1');
    }
    if(isset($_GET['edit']))$edit=az_coupon_row(az_text($_GET['edit'],32,'Coupon'));
}catch(AzHttpError $e){http_response_code($e->status);$error=$e->getMessage();}
catch(Throwable $e){az_log_exception($e);http_response_code(503);$error='Coupon settings could not be saved. Reload to review the current values.';}
$page=az_integer($_GET['page']??1,1,100000,'Page');$mode=az_enum($_GET['mode']??az_stripe_config()['mode'],['test','live'],'Usage mode');$list=az_coupon_admin_page($page,$mode);
$v=$edit??['id'=>'','revision'=>0,'code'=>'','label'=>'','kind'=>'percent','value_amount'=>1000,'min_cents'=>0,'starts_epoch'=>null,'ends_epoch'=>null,'max_uses'=>null,'per_buyer'=>1,'state'=>'draft'];
$local=static fn($epoch):string=>$epoch===null?'':(new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone('America/Phoenix'))->format('Y-m-d\TH:i');
az_shop_page_start('Coupons',$user,'shop-coupons',true);
?><h1>Coupons.</h1><p>Storewide percentage or dollar discounts for Stripe items. One coupon per checkout. Shipping and tax are separate; discounts must leave at least $0.50 USD in items.</p><?php az_shop_admin_navigation('shop-coupons.php'); ?>
<?php if($error): ?><p class="azh-store-error" role="alert"><?=az_h($error)?></p><?php endif; if(isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Coupon saved.</p><?php endif; ?>
<section class="azh-store-panel"><h2><?=$edit?'Edit coupon':'Create coupon'?></h2><form method="post" class="azh-store-form" id="shop-coupon-editor"><?php az_shop_form_hidden('coupon'); ?><input type="hidden" name="id" value="<?=az_h($v['id'])?>"><input type="hidden" name="revision" value="<?=(int)$v['revision']?>">
<label>Coupon code<input name="code" value="<?=az_h($v['code'])?>" minlength="3" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9-]{2,31}" required<?=$edit?' readonly':''?>></label><label>Internal name<input name="label" maxlength="100" value="<?=az_h($v['label'])?>" required></label>
<label for="coupon-kind">Discount type</label><select name="kind" id="coupon-kind"><?php foreach(['percent'=>'Percentage','fixed'=>'Fixed dollars'] as $key=>$name): ?><option value="<?=$key?>"<?=$v['kind']===$key?' selected':''?>><?=$name?></option><?php endforeach; ?></select><label>Discount value (percent or USD)<input name="value" inputmode="decimal" value="<?=number_format((int)$v['value_amount']/100,2,'.','')?>" required></label>
<label>Minimum items subtotal (USD)<input name="minimum" inputmode="decimal" value="<?=number_format((int)$v['min_cents']/100,2,'.','')?>" required></label><p>Schedule times use Phoenix, Arizona (MST, UTC−7). Empty dates have no time restriction. The end time is exclusive.</p>
<label>Starts (Phoenix)<input type="datetime-local" name="starts" value="<?=az_h($local($v['starts_epoch']))?>"></label><label>Ends (Phoenix)<input type="datetime-local" name="ends" value="<?=az_h($local($v['ends_epoch']))?>"></label>
<label>Total uses per Stripe mode<input type="number" name="maxUses" min="1" max="10000000" placeholder="Unlimited" value="<?=az_h((string)($v['max_uses']??''))?>"></label><label>Uses per account per Stripe mode<input type="number" name="perBuyer" min="1" max="1000000" placeholder="Unlimited" value="<?=az_h((string)($v['per_buyer']??''))?>"></label>
<label for="coupon-state">State</label><select name="state" id="coupon-state"><?php foreach(['draft','active','paused','archived'] as $state): ?><option value="<?=$state?>"<?=$v['state']===$state?' selected':''?>><?=ucfirst($state)?></option><?php endforeach; ?></select><button class="azh-store-button" type="submit">Save coupon</button><?php if($edit): ?><a href="shop-coupons.php">Create another coupon</a><?php endif; ?></form></section>
<section class="azh-store-panel"><h2>Coupon usage</h2><p>Open checkouts reserve uses until a signed expiry/failure or provider-confirmed cancellation releases them. Verified payments redeem uses; refunds do not restore them. Test and live usage are counted separately. Existing checkout terms remain saved when a coupon is edited or paused.</p><form method="get"><label for="coupon-usage-mode">Usage mode</label><select name="mode" id="coupon-usage-mode"><option value="test"<?=$mode==='test'?' selected':''?>>Test</option><option value="live"<?=$mode==='live'?' selected':''?>>Live</option></select><button class="azh-store-button">Show usage</button></form></section>
<div data-store-append-list><?php foreach($list['items'] as $row): ?><article class="azh-store-order" data-store-item="<?=az_h($row['id'])?>"><h2><?=az_h($row['code'])?></h2><p><?=az_h($row['label'])?> · <?=az_h($row['state'])?> · <?=$row['kind']==='percent'?number_format((int)$row['value_amount']/100,2).'%':'$'.number_format((int)$row['value_amount']/100,2)?> off</p><p><?=$mode?>: <?=(int)$row['held']?> reserved · <?=(int)$row['redeemed']?> redeemed<?=$row['max_uses']!==null?' · limit '.(int)$row['max_uses']:''?></p><a href="shop-coupons.php?edit=<?=az_h($row['id'])?>">Edit <?=az_h($row['code'])?></a></article><?php endforeach; ?></div>
<?php if(!$list['items']): ?><p>No coupons yet.</p><?php endif; if($list['hasMore']): ?><a class="azh-store-button" data-store-more href="shop-coupons.php?mode=<?=$mode?>&amp;page=<?=$page+1?>">Load more</a><?php endif; ?><p data-store-load-status role="status"></p><script type="module" src="assets/shop-store.js?v=1.69.0"></script>
<?php az_shop_page_end(true); ?>
