<?php
declare(strict_types=1);

function az_upgrade_shop_reviews_schema(PDO $db): void
{
    if(az_schema_version($db)<72||az_schema_version($db)>=73)return;
    az_prepare_storage();$lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Review upgrade unavailable.');
    try{
        if(az_schema_version($db)>=73)return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if(!$mysql)$db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_product_reviews(id CHAR(32) PRIMARY KEY,product_id CHAR(32) NOT NULL,user_id $uid NOT NULL,order_id CHAR(32) NOT NULL,rating INTEGER NOT NULL,title VARCHAR(400) NOT NULL DEFAULT '',body TEXT NOT NULL,public_name VARCHAR(200) NOT NULL DEFAULT '',state VARCHAR(16) NOT NULL DEFAULT 'pending',moderation_reason VARCHAR(1600) NOT NULL DEFAULT '',revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,UNIQUE(product_id,user_id),FOREIGN KEY(product_id) REFERENCES commerce_products(id),FOREIGN KEY(user_id) REFERENCES users(id),FOREIGN KEY(order_id) REFERENCES commerce_orders(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_review_audit(id CHAR(32) PRIMARY KEY,review_id CHAR(32) NOT NULL,actor_id $uid NOT NULL,action VARCHAR(16) NOT NULL,snapshot_json TEXT NOT NULL,reason VARCHAR(1600) NOT NULL DEFAULT '',created_at VARCHAR(32) NOT NULL,FOREIGN KEY(review_id) REFERENCES shop_product_reviews(id),FOREIGN KEY(actor_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_review_requests(user_id $uid NOT NULL,request_token CHAR(32) NOT NULL,fingerprint CHAR(64) NOT NULL,result_json TEXT NOT NULL,created_at VARCHAR(32) NOT NULL,PRIMARY KEY(user_id,request_token),FOREIGN KEY(user_id) REFERENCES users(id))$suffix");
        foreach([['shop_product_reviews','shop_reviews_public','(product_id,state,created_at)'],['shop_product_reviews','shop_reviews_author','(user_id,created_at)'],['shop_product_reviews','shop_reviews_moderation','(state,updated_at)'],['shop_model_gifts','shop_gifts_wish','(wish_id)'],['shop_model_gifts','shop_gifts_giver','(giver_id,created_at)'],['shop_model_gifts','shop_gifts_recipient','(recipient_id,created_at)']]as[$table,$index,$columns]){
            if($mysql){$q=$db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');$q->execute([$table,$index]);if(!(int)$q->fetchColumn())$db->exec("CREATE INDEX $index ON $table $columns");}
            else $db->exec("CREATE INDEX IF NOT EXISTS $index ON $table $columns");
        }
        if($mysql)$db->beginTransaction();$db->exec('UPDATE studio_schema SET version=73 WHERE id=1');$db->commit();
    }catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}finally{flock($lock,LOCK_UN);fclose($lock);}
}
/** Payment claims and checkout ownership are required, including the original live mode.
 * Refunds do not erase purchase history or suppress a customer's honest review. */
function az_review_purchase(int $userId,string $product): ?string
{
    $q=az_db()->prepare("SELECT o.id FROM commerce_orders o JOIN shop_payment_claims pc ON pc.payment_intent=o.provider_payment_id
        WHERE o.buyer_id=? AND o.product_id=? AND o.provider='stripe' AND o.paid_at IS NOT NULL AND (
          (pc.kind='single' AND pc.source_id=o.id AND EXISTS(SELECT 1 FROM commerce_checkout_attempts a WHERE a.id=SUBSTR(o.external_reference,8) AND a.buyer_id=o.buyer_id AND a.product_id=o.product_id AND a.mode='live' AND a.state='paid' AND a.session_id IS NOT NULL))
          OR (pc.kind='cart' AND EXISTS(SELECT 1 FROM shop_cart_checkout_items i JOIN shop_cart_checkouts c ON c.id=i.checkout_id JOIN commerce_checkout_attempts a ON a.id=i.attempt_id WHERE i.order_id=o.id AND a.product_id=o.product_id AND c.id=pc.source_id AND c.buyer_id=o.buyer_id AND c.mode='live' AND c.payment_intent=o.provider_payment_id AND c.session_id IS NOT NULL AND a.mode='live' AND a.state='paid')))
        ORDER BY o.paid_at DESC,o.id DESC LIMIT 1");$q->execute([$userId,$product]);return($id=$q->fetchColumn())?(string)$id:null;
}
function az_review_row(string $id): ?array
{
    if(!az_valid_id($id))return null;$q=az_db()->prepare('SELECT * FROM shop_product_reviews WHERE id=?');$q->execute([$id]);return$q->fetch()?:null;
}
function az_review_owned(int $userId,string $product): ?array
{
    $q=az_db()->prepare('SELECT * FROM shop_product_reviews WHERE user_id=? AND product_id=?');$q->execute([$userId,$product]);return$q->fetch()?:null;
}
function az_review_audit(array $review,array $actor,string $action,string $reason=''): void
{
    az_db()->prepare('INSERT INTO shop_review_audit(id,review_id,actor_id,action,snapshot_json,reason,created_at) VALUES(?,?,?,?,?,?,?)')->execute([az_id(),$review['id'],$actor['id'],$action,json_encode($review,JSON_THROW_ON_ERROR),$reason,az_now()]);
}
function az_review_mutate(array $actor,string $action,array $body): array
{
    $actor=az_feed_engagement_actor($actor);$action=az_enum($action,['save','withdraw','publish','hide'],'Review action');
    $token=az_text($body['requestToken']??'',32,'Request token');if(!az_valid_id($token))throw new AzHttpError(400,'Reload before saving your review.','invalid_request');
    $fingerprint=hash('sha256',json_encode([$action,$body],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));$lock=az_community_lock();
    try{return az_creator_club_write(az_db(),function()use($actor,$action,$body,$token,$fingerprint):array{
        $q=az_db()->prepare('SELECT * FROM shop_review_requests WHERE user_id=? AND request_token=?');$q->execute([$actor['id'],$token]);
        if($receipt=$q->fetch()){if(!hash_equals($receipt['fingerprint'],$fingerprint))throw new AzHttpError(409,'This request was used for another review change.','request_conflict');return json_decode($receipt['result_json'],true,8,JSON_THROW_ON_ERROR);}
        $id=az_text($body['id']??'',32,'Review');$revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Review revision');$old=null;
        if(in_array($action,['publish','hide'],true)){
            az_shop_admin($actor);$old=az_review_row($id);if(!$old)throw new AzHttpError(404,'Review unavailable.','review_unavailable');
            if((int)$old['revision']!==$revision)throw new AzHttpError(409,'This review changed. Reload before moderating.','revision_conflict');
            if($old['state']==='withdrawn')throw new AzHttpError(409,'The author withdrew this review.','review_withdrawn');
            $reason=az_gift_text($body['reason']??'',400,'Moderation reason');if($action==='hide'&&mb_strlen($reason)<3)throw new AzHttpError(400,'Explain why this review needs to be hidden.','reason_required');
            az_review_audit($old,$actor,$action,$reason);
            az_db()->prepare('UPDATE shop_product_reviews SET state=?,moderation_reason=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$action==='publish'?'published':'hidden',$reason,az_now(),$id]);
        }else{
            $product=az_text($body['productId']??'',32,'Product');if(!az_valid_id($product))throw new AzHttpError(404,'Product unavailable.','product_unavailable');
            $old=az_review_owned((int)$actor['id'],$product);
            if(($old&&($id!==$old['id']||$revision!==(int)$old['revision']))||(!$old&&($id!==''||$revision!==0)))throw new AzHttpError(409,'Your review changed. Reload before saving.','revision_conflict');
            if($action==='withdraw'){
                if(!$old)throw new AzHttpError(404,'Review unavailable.','review_unavailable');$id=$old['id'];az_review_audit($old,$actor,'withdraw');
                az_db()->prepare("UPDATE shop_product_reviews SET state='withdrawn',moderation_reason='',revision=revision+1,updated_at=? WHERE id=?")->execute([az_now(),$id]);
            }else{
                az_shop_product_available($product);$order=az_review_purchase((int)$actor['id'],$product);
                if(!$order)throw new AzHttpError(403,'A verified live purchase of this product is required to review it.','verified_purchase_required');
                $rating=az_integer($body['rating']??0,1,5,'Rating');$title=az_gift_text($body['title']??'',100,'Review title');$text=az_gift_text($body['body']??'',2000,'Review');$name=az_gift_text($body['publicName']??'',50,'Public display name');
                if($text==='')throw new AzHttpError(400,'Write a few words about your experience.','review_required');
                if($old){$id=$old['id'];az_review_audit($old,$actor,'edit');az_db()->prepare("UPDATE shop_product_reviews SET rating=?,title=?,body=?,public_name=?,state='pending',moderation_reason='',revision=revision+1,updated_at=? WHERE id=?")->execute([$rating,$title,$text,$name,az_now(),$id]);}
                else{$id=az_id();$now=az_now();az_db()->prepare('INSERT INTO shop_product_reviews(id,product_id,user_id,order_id,rating,title,body,public_name,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$id,$product,$actor['id'],$order,$rating,$title,$text,$name,$now,$now]);az_review_audit(az_review_row($id),$actor,'submit');}
            }
        }
        $result=['id'=>$id,'saved'=>true];az_db()->prepare('INSERT INTO shop_review_requests(user_id,request_token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')->execute([$actor['id'],$token,$fingerprint,json_encode($result,JSON_THROW_ON_ERROR),az_now()]);return$result;
    });}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_reviews_public(string $product,int $page=1,int $limit=10): array
{
    az_shop_product_available($product);$limit=max(1,min(20,$limit));$page=max(1,$page);
    $filter=" FROM shop_product_reviews r JOIN users u ON u.id=r.user_id WHERE r.product_id=? AND r.state='published' AND u.status='active'";
    $q=az_db()->prepare('SELECT COUNT(*) AS total,AVG(r.rating) AS average'.$filter);$q->execute([$product]);$summary=$q->fetch();
    $q=az_db()->prepare('SELECT r.id,r.rating,r.title,r.body,r.public_name,r.created_at,r.updated_at'.$filter.' ORDER BY r.created_at DESC,r.id DESC LIMIT '.($limit+1).' OFFSET '.(($page-1)*$limit));$q->execute([$product]);$rows=$q->fetchAll();
    foreach($rows as&$row){$row['public_name']=$row['public_name']?:'AZHottie customer';$row['verifiedPurchase']=true;}unset($row);
    return ['items'=>array_slice($rows,0,$limit),'total'=>(int)$summary['total'],'average'=>$summary['average']!==null?round((float)$summary['average'],1):null,'hasMore'=>count($rows)>$limit,'page'=>$page];
}
