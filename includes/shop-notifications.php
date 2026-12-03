<?php
declare(strict_types=1);

function az_upgrade_shop_notifications_schema(PDO $db): void
{
    if(az_schema_version($db)<63||az_schema_version($db)>=64)return;
    az_prepare_storage();$lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Order notifications upgrade unavailable.');
    try{
        if(az_schema_version($db)>=64)return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if(!$mysql)$db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_order_preferences(user_id $uid PRIMARY KEY,email_enabled INTEGER NOT NULL DEFAULT 1,revision INTEGER NOT NULL DEFAULT 1,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(user_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_order_notifications(id CHAR(32) PRIMARY KEY,event_key CHAR(64) NOT NULL UNIQUE,buyer_id $uid NOT NULL,
            order_id CHAR(32) NULL,checkout_id CHAR(32) NULL,kind VARCHAR(32) NOT NULL,title VARCHAR(200) NOT NULL,detail VARCHAR(600) NOT NULL,href VARCHAR(240) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(buyer_id) REFERENCES users(id),FOREIGN KEY(order_id) REFERENCES commerce_orders(id),FOREIGN KEY(checkout_id) REFERENCES shop_cart_checkouts(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_order_mail(id CHAR(32) PRIMARY KEY,buyer_id $uid NOT NULL,notification_id CHAR(32) NULL UNIQUE,parent_id CHAR(32) NULL,
            kind VARCHAR(12) NOT NULL,subject VARCHAR(200) NOT NULL,detail VARCHAR(600) NOT NULL,href VARCHAR(240) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',attempts INTEGER NOT NULL DEFAULT 0,next_epoch BIGINT NOT NULL DEFAULT 0,lease_epoch BIGINT NULL,
            recipient_ciphertext TEXT NULL,result_code VARCHAR(32) NOT NULL DEFAULT '',transport_id VARCHAR(150) NOT NULL DEFAULT '',revision INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,accepted_at VARCHAR(32) NULL,
            FOREIGN KEY(buyer_id) REFERENCES users(id),FOREIGN KEY(notification_id) REFERENCES shop_order_notifications(id),FOREIGN KEY(parent_id) REFERENCES shop_order_mail(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_order_mail_attempts(id CHAR(32) PRIMARY KEY,mail_id CHAR(32) NOT NULL,attempt_number INTEGER NOT NULL,status VARCHAR(20) NOT NULL,
            result_code VARCHAR(32) NOT NULL DEFAULT '',transport_id VARCHAR(150) NOT NULL DEFAULT '',started_at VARCHAR(32) NOT NULL,finished_at VARCHAR(32) NULL,
            UNIQUE(mail_id,attempt_number),FOREIGN KEY(mail_id) REFERENCES shop_order_mail(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_mail_admin_requests(request_key CHAR(64) PRIMARY KEY,fingerprint CHAR(64) NOT NULL,mail_id CHAR(32) NOT NULL,created_at VARCHAR(32) NOT NULL,FOREIGN KEY(mail_id) REFERENCES shop_order_mail(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_mail_audit(id CHAR(32) PRIMARY KEY,actor_id $uid NOT NULL,mail_id CHAR(32) NULL,action VARCHAR(24) NOT NULL,detail VARCHAR(240) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(actor_id) REFERENCES users(id),FOREIGN KEY(mail_id) REFERENCES shop_order_mail(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_mail_worker_health(id INTEGER PRIMARY KEY,last_started VARCHAR(32) NULL,last_finished VARCHAR(32) NULL,result_json TEXT NULL)$suffix");
        foreach([['shop_order_notifications','shop_notifications_buyer','(buyer_id,created_at)'],['shop_order_mail','shop_mail_due','(status,next_epoch)'],['shop_order_mail','shop_mail_buyer','(buyer_id,created_at)']] as [$table,$name,$columns]){
            if($mysql){$q=$db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute([$table,$name]);if(!(int)$q->fetchColumn())$db->exec("CREATE INDEX $name ON $table $columns");}
            else $db->exec("CREATE INDEX IF NOT EXISTS $name ON $table $columns");
        }
        if($mysql)$db->beginTransaction();
        if(!(int)$db->query('SELECT COUNT(*) FROM shop_mail_worker_health WHERE id=1')->fetchColumn())$db->exec('INSERT INTO shop_mail_worker_health(id) VALUES(1)');
        $db->exec('UPDATE studio_schema SET version=64 WHERE id=1');$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_shop_order_preferences(int $buyer): array
{
    $q=az_db()->prepare('SELECT * FROM shop_order_preferences WHERE user_id=?');$q->execute([$buyer]);return $q->fetch()?:['user_id'=>$buyer,'email_enabled'=>1,'revision'=>0];
}
function az_shop_order_preferences_save(array $user,array $body): void
{
    $user=az_feed_engagement_actor($user);$enabled=az_bool($body['emailEnabled']??false,'Order emails');$revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Preferences revision');
    $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($user,$enabled,$revision):array{
        $old=az_shop_order_preferences((int)$user['id']);if((int)$old['revision']!==$revision)throw new AzHttpError(409,'Your preferences changed. Reload before saving.','revision_conflict');
        if($revision)az_db()->prepare('UPDATE shop_order_preferences SET email_enabled=?,revision=revision+1,updated_at=? WHERE user_id=?')->execute([$enabled?1:0,az_now(),$user['id']]);
        else az_db()->prepare('INSERT INTO shop_order_preferences(user_id,email_enabled,updated_at) VALUES(?,?,?)')->execute([$user['id'],$enabled?1:0,az_now()]);
        if(!$enabled)az_db()->prepare("UPDATE shop_order_mail SET status='suppressed',result_code='preferences_disabled',revision=revision+1,updated_at=? WHERE buyer_id=? AND kind<>'test' AND status IN ('pending','retry_wait','blocked')")->execute([az_now(),$user['id']]);return [];
    });}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_shop_mail_insert(int $buyer,string $kind,string $subject,string $detail,string $href,?string $notification=null,?string $parent=null): string
{
    $id=az_id();$now=az_now();$status=$kind==='test'||az_shop_order_preferences($buyer)['email_enabled']?'pending':'suppressed';
    az_db()->prepare('INSERT INTO shop_order_mail(id,buyer_id,notification_id,parent_id,kind,subject,detail,href,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$buyer,$notification,$parent,$kind,mb_safe_trim($subject,200),mb_safe_trim($detail,600),az_agent_workspace_href($href),$status,$now,$now]);return $id;
}
/** Called in the source transaction; sending email never runs on this path. */
function az_shop_order_notice(string $key,int $buyer,int $actor,string $kind,string $title,string $detail,string $href,?string $order=null,?string $checkout=null): void
{
    if(az_schema_version(az_db())<64||$buyer<1||$actor<1)return;
    $user=az_account_user($buyer);if(!$user||$user['status']!=='active')return;
    $hash=hash('sha256',$key.'|'.$buyer);$q=az_db()->prepare('SELECT id FROM shop_order_notifications WHERE event_key=?');$q->execute([$hash]);if($q->fetchColumn())return;
    $id=az_id();$title=mb_safe_trim($title,200);$detail=mb_safe_trim($detail,600);$href=az_agent_workspace_href($href);
    az_db()->prepare('INSERT INTO shop_order_notifications(id,event_key,buyer_id,order_id,checkout_id,kind,title,detail,href,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$id,$hash,$buyer,$order,$checkout,$kind,$title,$detail,$href,az_now()]);
    az_commerce_queue('shop-notice:'.$hash,$actor,$buyer,'shop_'.$kind,$title,$detail,$href,false);
    az_shop_mail_insert($buyer,'order',$title,$detail,$href,$id);
}
function az_shop_notify_order(string $id,string $kind,string $key,string $title,string $detail): void
{
    if(az_schema_version(az_db())<64)return;
    $q=az_db()->prepare('SELECT buyer_id,recorded_by,external_reference FROM commerce_orders WHERE id=?');$q->execute([$id]);$order=$q->fetch();if(!$order||!$order['buyer_id'])return;
    if(az_gift_order_notice($id,$kind,$key,$title,$detail,(int)$order['recorded_by']))return;
    $q=az_db()->prepare('SELECT checkout_id,title FROM shop_cart_checkout_items WHERE order_id=?');$q->execute([$id]);$item=$q->fetch();
    $href=$item?'shop-cart-order.php?id='.$item['checkout_id']:'shop-orders.php?checkout='.substr($order['external_reference'],7);
    if(!str_starts_with($order['external_reference'],'stripe:'))$href='shop-notifications.php';
    $detail=($item?$item['title'].' · ':'').$detail;
    az_shop_order_notice($kind.':'.$id.':'.$key,(int)$order['buyer_id'],(int)$order['recorded_by'],$kind,$title,$detail,$href,$id,$item['checkout_id']??null);
}
function az_shop_notify_cart(string $id,string $kind,string $key,string $title,string $detail): void
{
    if(az_schema_version(az_db())<64)return;$cart=az_cart_checkout_row($id);$q=az_db()->prepare('SELECT o.recorded_by FROM shop_cart_checkout_items i JOIN commerce_orders o ON o.id=i.order_id WHERE i.checkout_id=? ORDER BY o.id LIMIT 1');$q->execute([$id]);$actor=(int)$q->fetchColumn();
    az_shop_order_notice($kind.':cart:'.$id.':'.$key,(int)$cart['buyer_id'],$actor,$kind,$title,($cart['mode']==='test'?'Stripe test mode · ':'').$detail,'shop-cart-order.php?id='.$id,null,$id);
}
function az_shop_notify_shipment(string $id,string $state,string $tracking=''): void
{
    $label=['packed'=>['packed','Your order is packed','Staff marked this item packed.'],'shipped'=>['shipped','Your order has shipped','Tracking details are available in your receipt.'],'out_for_delivery'=>['out_for_delivery','Your order is out for delivery','The carrier reports this item is out for delivery.'],'delivered'=>['delivered','Your order was delivered','Delivery was recorded. View your order for details.'],'exception'=>['exception','Your shipment needs attention','A shipping exception was recorded. View your order or contact the store.']][$state]??null;
    if($label)az_shop_notify_order($id,$label[0],$tracking,$label[1],$label[2]);
}
function az_shop_notifications_page(array $user,int $page=1): array
{
    $user=az_feed_engagement_actor($user);$q=az_db()->prepare('SELECT n.*,m.status AS email_status FROM shop_order_notifications n LEFT JOIN shop_order_mail m ON m.notification_id=n.id WHERE n.buyer_id=? ORDER BY n.created_at DESC,n.id DESC LIMIT 21 OFFSET '.(($page-1)*20));$q->execute([$user['id']]);$rows=$q->fetchAll();return ['items'=>array_slice($rows,0,20),'hasMore'=>count($rows)>20];
}
