<?php
declare(strict_types=1);

function az_cart_for_payment(mixed $pi): ?array
{
    if(!is_string($pi)||az_schema_version(az_db())<62)return null;
    $q=az_db()->prepare('SELECT * FROM shop_cart_checkouts WHERE payment_intent=?');$q->execute([$pi]);return $q->fetch()?:null;
}
function az_cart_refund_balances(string $checkoutId): array
{
    $q=az_db()->prepare("SELECT o.*,i.title,COALESCE((SELECT SUM(a.shipping_tax_cents) FROM shop_cart_refund_allocations a WHERE a.order_id=o.id),0) AS refunded_shipping_tax
        FROM shop_cart_checkout_items i JOIN commerce_orders o ON o.id=i.order_id WHERE i.checkout_id=? ORDER BY o.id");$q->execute([$checkoutId]);return array_column($q->fetchAll(),null,'id');
}
/** Recompute merchandise revenue only from verified, explicitly allocated refunds. */
function az_cart_refund_refresh(PDO $db,array $cart): void
{
    $q=$db->prepare("SELECT COALESCE(SUM(a.merchandise_cents+a.shipping_tax_cents),0) FROM shop_cart_refund_allocations a JOIN shop_cart_refunds r ON r.id=a.refund_id WHERE r.checkout_id=? AND r.status='succeeded'");$q->execute([$cart['id']]);$allocated=(int)$q->fetchColumn();
    $review=(int)$cart['refunded_cents']>$allocated;
    foreach(az_cart_refund_balances($cart['id']) as $order){
        $q=$db->prepare("SELECT COALESCE(SUM(a.merchandise_cents),0) FROM shop_cart_refund_allocations a JOIN shop_cart_refunds r ON r.id=a.refund_id WHERE a.order_id=? AND r.status='succeeded'");$q->execute([$order['id']]);$merch=(int)$q->fetchColumn();
        if($merch>(int)$order['amount_cents'])throw new AzHttpError(409,'Allocated refund exceeds this item.','refund_mismatch');
        $state=in_array($order['state'],['disputed','reversed'],true)?$order['state']:($review?'refund_review':($merch===(int)$order['amount_cents']?'refunded':($merch?'partially_refunded':'paid')));
        $commission=in_array($state,['paid','partially_refunded'],true)?intdiv(max(0,(int)$order['amount_cents']-$merch)*(int)$order['commission_bps'],10000):0;
        $db->prepare('UPDATE commerce_orders SET refunded_cents=?,state=?,commission_cents=?,updated_at=? WHERE id=?')->execute([$merch,$state,$commission,az_now(),$order['id']]);
    }
    $state=$review?'refund_review':((int)$cart['refunded_cents']===(int)$cart['total_cents']?'refunded':((int)$cart['refunded_cents']?'partially_refunded':'paid'));
    $db->prepare('UPDATE shop_cart_checkouts SET state=?,updated_at=? WHERE id=?')->execute([$state,az_now(),$cart['id']]);
}
function az_cart_refund_allocate(PDO $db,array $refund,array $allocations,?int $actor): void
{
    $orders=az_cart_refund_balances($refund['checkout_id']);$sum=0;$rows=[];
    $q=$db->prepare('SELECT COUNT(*) FROM shop_cart_refund_allocations WHERE refund_id=?');$q->execute([$refund['id']]);
    if((int)$q->fetchColumn())throw new AzHttpError(409,'This refund has already been allocated.','refund_allocated');
    foreach($allocations as $id=>$parts){
        if(!isset($orders[$id])||!is_array($parts))throw new AzHttpError(400,'Choose items from this payment.','invalid_allocation');
        $merch=az_integer($parts['merchandise']??0,0,100000000,'Merchandise refund');$other=az_integer($parts['shippingTax']??0,0,100000000,'Shipping and tax refund');
        $order=$orders[$id];
        if($merch>(int)$order['amount_cents']-(int)$order['refunded_cents']||$other>(int)$order['provider_total_cents']-(int)$order['amount_cents']-(int)$order['refunded_shipping_tax'])throw new AzHttpError(409,'Allocation exceeds the remaining item balance.','refund_balance_low');
        if($merch+$other){$sum+=$merch+$other;$rows[]=[$refund['id'],$id,$merch,$other,$actor,az_now()];}
    }
    if($sum!==(int)$refund['amount_cents']||$refund['status']!=='succeeded')throw new AzHttpError(409,'Allocate the exact verified refund amount.','refund_mismatch');
    $q=$db->prepare('INSERT INTO shop_cart_refund_allocations(refund_id,order_id,merchandise_cents,shipping_tax_cents,allocated_by,created_at) VALUES(?,?,?,?,?,?)');foreach($rows as $row)$q->execute($row);
}
function az_cart_apply_refund(PDO $db,array $cart,array $charge): void
{
    $total=$charge['amount_refunded']??null;
    if(($charge['currency']??'')!=='usd'||!is_int($total)||$total<0||$total>(int)$cart['total_cents'])throw new AzHttpError(409,'Refund payment total did not match.','refund_mismatch');
    $entries=$charge['refunds']['data']??[];
    if(!is_array($entries))throw new AzHttpError(400,'Refund objects invalid.','refund_invalid');
    if(!empty($charge['refunds']['has_more'])){
        $list=az_provider_stripe_request('GET','/refunds',['payment_intent'=>$cart['payment_intent'],'limit'=>100],az_stripe_config());
        if(($list['object']??'')!=='list'||!is_array($list['data']??null)||!empty($list['has_more']))throw new AzHttpError(409,'Refund list incomplete. Review this payment before allocating.','refund_list_incomplete');
        $entries=$list['data'];
    }
    foreach($entries as $r){
        if(!is_array($r)||!preg_match('/\Are_[A-Za-z0-9_]{6,}\z/D',(string)($r['id']??''))||($r['payment_intent']??'')!==$cart['payment_intent']||($r['currency']??'')!=='usd'||!is_int($r['amount']??null)||$r['amount']<1||$r['amount']>(int)$cart['total_cents']||!in_array($r['status']??'',['succeeded','pending','failed','canceled','requires_action'],true))throw new AzHttpError(409,'Refund object did not match this payment.','refund_mismatch');
        $q=$db->prepare('SELECT * FROM shop_cart_refunds WHERE id=?');$q->execute([$r['id']]);$old=$q->fetch();
        if($old&&($old['checkout_id']!==$cart['id']||(int)$old['amount_cents']!==$r['amount']))throw new AzHttpError(409,'Refund identity changed.','refund_mismatch');
        if(!$old){$db->prepare('INSERT INTO shop_cart_refunds(id,checkout_id,amount_cents,status,created_at) VALUES(?,?,?,?,?)')->execute([$r['id'],$cart['id'],$r['amount'],$r['status'],az_now()]);}
        elseif($old['status']!=='succeeded')$db->prepare('UPDATE shop_cart_refunds SET status=? WHERE id=?')->execute([$r['status'],$r['id']]);
        if($r['status']!=='succeeded')continue;
        $q=$db->prepare('SELECT COUNT(*) FROM shop_cart_refund_allocations WHERE refund_id=?');$q->execute([$r['id']]);if((int)$q->fetchColumn())continue;
        // Only a saved staff-authorized item refund supplies an automatic
        // allocation. Dashboard refunds remain visible for staff review.
        $return=$r['metadata']['azh_return_id']??'';$orderId=$r['metadata']['azh_order_id']??'';
        if(!is_string($return)||!az_valid_id($return)||!is_string($orderId)||!az_valid_id($orderId))continue;
        $request=az_provider_refund_row($return);
        if(!$request||$request['order_id']!==$orderId||$request['payment_intent_id']!==$cart['payment_intent']||(int)$request['amount_cents']!==$r['amount']||!in_array($request['status'],['pending','needs_review','provider_pending','ledger_verified'],true)||($request['stripe_refund_id']!==null&&$request['stripe_refund_id']!==$r['id']))continue;
        $refund=['id'=>$r['id'],'checkout_id'=>$cart['id'],'amount_cents'=>$r['amount'],'status'=>'succeeded'];
        az_cart_refund_allocate($db,$refund,[$orderId=>['merchandise'=>$r['amount'],'shippingTax'=>0]],null);
        $db->prepare("UPDATE commerce_provider_refunds SET stripe_refund_id=?,status='provider_pending',updated_at=? WHERE return_id=? AND status<>'ledger_verified'")->execute([$r['id'],az_now(),$return]);
        // Make subsequent allocations in the same event see this balance.
        $cart['refunded_cents']=max((int)$cart['refunded_cents'],$total);az_cart_refund_refresh($db,$cart);
    }
    $q=$db->prepare("SELECT COALESCE(SUM(amount_cents),0) FROM shop_cart_refunds WHERE checkout_id=? AND status='succeeded'");$q->execute([$cart['id']]);
    $cart['refunded_cents']=max((int)$cart['refunded_cents'],$total,(int)$q->fetchColumn());
    if($cart['refunded_cents']>(int)$cart['total_cents'])throw new AzHttpError(409,'Refunds exceed the original payment.','refund_mismatch');
    $db->prepare('UPDATE shop_cart_checkouts SET refunded_cents=?,updated_at=? WHERE id=?')->execute([$cart['refunded_cents'],az_now(),$cart['id']]);
    az_cart_refund_refresh($db,$cart);
    az_provider_refund_signed_order($db,$cart['payment_intent'],['refunds'=>['data'=>$entries]]);
    if((int)$cart['refunded_cents']>0)az_shop_notify_cart($cart['id'],'refund',(string)$cart['refunded_cents'],'Refund confirmed','Verified refunds recorded for this purchase: $'.number_format((int)$cart['refunded_cents']/100,2).' USD. See your receipt for the updated balance.');
    az_commerce_queue_admins('cart-refund:'.$cart['id'].':'.$cart['refunded_cents'],(int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn(),'stripe_refund','Cart refund received','Review item allocations in shop payment receipts. Unallocated refunds hold the affected orders for review.',true);
}
function az_cart_refund_admin_allocate(array $user,array $body): void
{
    az_commerce_admin(az_feed_engagement_actor($user));
    $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($user,$body):array{
        $id=az_text($body['refundId']??'',128,'Refund');$q=az_db()->prepare('SELECT * FROM shop_cart_refunds WHERE id=?');$q->execute([$id]);$refund=$q->fetch();if(!$refund)throw new AzHttpError(404,'Verified refund not found.','not_found');
        $parts=$body['allocations']??[];if(!is_array($parts))throw new AzHttpError(400,'Refund allocation invalid.','invalid_allocation');
        az_cart_refund_allocate(az_db(),$refund,$parts,(int)$user['id']);$cart=az_cart_checkout_row($refund['checkout_id']);az_cart_refund_refresh(az_db(),$cart);
        az_commerce_queue_admins('cart-refund-allocation:'.$id,(int)$user['id'],'stripe_refund','Refund allocated to items','Staff assigned the exact verified refund to merchandise, shipping and tax. No provider request was sent.',true);return [];
    });}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_cart_apply_dispute(PDO $db,array $cart,array $dispute,bool $closed): void
{
    if($closed&&!in_array($dispute['status']??'',['won','lost','expired'],true))return;
    foreach(az_cart_refund_balances($cart['id']) as $order){
        if($closed&&$order['state']!=='disputed')continue;
        $state=$closed?(($dispute['status']==='won')?'paid':'reversed'):'disputed';
        $db->prepare('UPDATE commerce_orders SET state=?,commission_cents=0,updated_at=? WHERE id=?')->execute([$state,az_now(),$order['id']]);
    }
    if($closed&&$dispute['status']==='won')az_cart_refund_refresh($db,$cart);
    az_commerce_queue_admins('cart-dispute:'.$cart['id'].':'.($closed?($dispute['status']??''):'open'),(int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn(),'stripe_dispute','Cart payment dispute',$closed?'A signed dispute outcome updated every item order.':'All item orders on this payment are held for dispute review.',true);
}
