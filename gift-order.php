<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';require_once __DIR__.'/includes/shop-store-view.php';
header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
$id=is_string($_GET['id']??null)?$_GET['id']:'';$user=az_current_user();if(!$user)az_redirect('login.php?return='.rawurlencode('gift-order.php?id='.$id));$gift=null;$error='';
try{
 $gift=az_gift_order($user,$id);
 if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
  az_require_csrf();$action=az_text($_POST['action']??'',20,'Gift action');
  if($action==='received')az_gift_received($user,array_replace($_POST,['id'=>$id]));
  elseif($action==='cancel')az_shop_single_cancel($id);
  elseif($action==='resume'&&!$gift['recipient']){$row=az_gift_row($id);$r=az_stripe_checkout_start(json_decode($row['resume_json'],true,16,JSON_THROW_ON_ERROR));header('Location: '.$r['checkoutUrl'],true,303);exit;}
  else throw new AzHttpError(400,'Gift action unavailable.','invalid_action');
  az_redirect('gift-order.php?id='.$id.'&saved=1');
 }
}catch(AzHttpError $e){http_response_code($e->status);$error=$e->getMessage();}
az_shop_page_start('Gift details',$user,'wishlist');
?><link rel="stylesheet" href="assets/shop-gifts.css?v=1.74.0"><section class="azh-gift-scope"><p><a href="gift-orders.php">All my gifts</a></p><h1>Gift details.</h1><?php if($error):?><p class="azh-store-error" role="alert"><?=az_h($error)?></p><?php endif;?><?php if(isset($_GET['saved'])):?><p class="azh-store-success" role="status">Gift updated.</p><?php endif;?>
<?php if($gift):?><article class="azh-store-panel"><h2><?=az_h($gift['product_title'])?></h2><p>For @<?=az_h($gift['recipient_label'])?> · <?=(int)$gift['quantity']?> <?=$gift['quantity']==1?'item':'items'?></p><?php if($gift['mode']==='test'):?><p class="azh-store-note">Stripe test mode · This is a test gift.</p><?php endif;?>
<p><strong>Payment:</strong> <?=az_h(str_replace('_',' ',$gift['payment_state']?:$gift['checkout_state']))?></p><p>Items: $<?=number_format($gift['amount_cents']/100,2)?> USD · Delivery: $<?=number_format($gift['shipping_fee_cents']/100,2)?> USD<?php if($gift['provider_total_cents']!==null):?> · Paid total: $<?=number_format($gift['provider_total_cents']/100,2)?> USD<?php endif;?></p>
<?php if($gift['payment_state']):?><p><strong>Delivery:</strong> <?=az_h(str_replace('_',' ',$gift['shipping_status']??'awaiting dispatch'))?> · Received: <?=(int)$gift['received_quantity']?> / <?=(int)$gift['quantity']?></p><p>From <?=az_h($gift['from_name']?:'Anonymous admirer')?></p><?php if($gift['message']!==''):?><blockquote><?=nl2br(az_h($gift['message']))?></blockquote><?php endif;?><?php if((int)$gift['provider_refunded_cents']>0):?><p>Refunded: $<?=number_format($gift['provider_refunded_cents']/100,2)?> USD</p><?php endif;?><?php else:?><p>No payment has been confirmed. Returning from checkout does not confirm a purchase.</p><?php endif;?>
<?php if(in_array($gift['checkout_state'],['creating','open'],true)):?><div class="azh-gift-actions"><?php if(!$gift['recipient']):?><form method="post"><?php az_shop_form_hidden('resume');?><button class="azh-store-button" type="submit">Continue payment</button></form><?php endif;?><form method="post"><?php az_shop_form_hidden('cancel');?><button class="azh-store-button" type="submit">Cancel pending gift</button></form></div><p>Cancellation releases stock after Stripe confirms expiry.</p><?php endif;?>
<?php if($gift['recipient']&&az_has_role($user,'model')&&in_array($gift['payment_state'],['paid','partially_refunded'],true)):?><form method="post" class="azh-gift-form"><?php az_shop_form_hidden('received');?><input type="hidden" name="revision" value="<?=(int)$gift['revision']?>"><label>Quantity received<input type="number" min="0" max="<?=(int)$gift['quantity']?>" name="receivedQuantity" value="<?=(int)$gift['received_quantity']?>" required></label><button class="azh-store-button azh-store-button-primary" type="submit">Update received quantity</button></form><?php endif;?><p class="azh-store-note">The recipient’s address and tracking number stay private. <a href="returns.php">Contact the store about a return</a>.</p></article><?php endif;?></section><?php az_shop_page_end(); ?>
