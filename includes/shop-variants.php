<?php
declare(strict_types=1);

function az_upgrade_shop_variants_schema(PDO $db): void
{
    if(az_schema_version($db)<62||az_schema_version($db)>=63)return;
    az_prepare_storage();$lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Product options upgrade unavailable.');
    try{
        if(az_schema_version($db)>=63)return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if(!$mysql)$db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_variant_settings(product_id CHAR(32) PRIMARY KEY,enabled INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,FOREIGN KEY(product_id) REFERENCES commerce_products(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_product_variants(id CHAR(32) PRIMARY KEY,product_id CHAR(32) NOT NULL,option_key CHAR(64) NOT NULL,
            size_label VARCHAR(64) NOT NULL DEFAULT '',color_label VARCHAR(64) NOT NULL DEFAULT '',sku VARCHAR(64) NOT NULL,sku_key VARCHAR(64) NOT NULL UNIQUE,
            price_cents BIGINT NULL,stock_mode VARCHAR(16) NOT NULL DEFAULT 'tracked',on_hand BIGINT NOT NULL DEFAULT 0,reserved BIGINT NOT NULL DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1,revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            UNIQUE(product_id,option_key),FOREIGN KEY(product_id) REFERENCES commerce_products(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_variant_reservations(stock_key CHAR(64) PRIMARY KEY,variant_id CHAR(32) NOT NULL,quantity INTEGER NOT NULL,stock_mode VARCHAR(16) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'held',created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(variant_id) REFERENCES shop_product_variants(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_variant_attempts(attempt_id CHAR(32) PRIMARY KEY,variant_id CHAR(32) NOT NULL,title VARCHAR(200) NOT NULL,sku VARCHAR(64) NOT NULL,
            FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id),FOREIGN KEY(variant_id) REFERENCES shop_product_variants(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_variant_events(id CHAR(32) PRIMARY KEY,variant_id CHAR(32) NOT NULL,actor_id $uid NULL,kind VARCHAR(32) NOT NULL,quantity_delta INTEGER NOT NULL,detail VARCHAR(230) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(variant_id) REFERENCES shop_product_variants(id),FOREIGN KEY(actor_id) REFERENCES users(id))$suffix");
        foreach(['variant_id'=>'CHAR(32) NULL','variant_revision'=>'INTEGER NULL'] as $column=>$definition){
            if($mysql){$q=$db->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='commerce_customer_shipping_quotes' AND column_name=?");$q->execute([$column]);$has=(int)$q->fetchColumn()>0;}
            else $has=in_array($column,array_column($db->query('PRAGMA table_info(commerce_customer_shipping_quotes)')->fetchAll(),'name'),true);
            if(!$has)$db->exec('ALTER TABLE commerce_customer_shipping_quotes ADD COLUMN '.$column.' '.$definition);
        }
        if($mysql)$db->beginTransaction();$db->exec('UPDATE studio_schema SET version=63 WHERE id=1');$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_variant_settings(string $productId): array
{
    if(az_schema_version(az_db())<63)return ['enabled'=>0,'revision'=>0];
    $q=az_db()->prepare('SELECT * FROM shop_variant_settings WHERE product_id=?');$q->execute([$productId]);return $q->fetch()?:['enabled'=>0,'revision'=>0];
}
function az_variant_rows(string $productId,bool $activeOnly=false): array
{
    if(az_schema_version(az_db())<63)return [];
    $styled=az_schema_version(az_db())>=70;
    $q=az_db()->prepare('SELECT v.*'.($styled?",COALESCE(p.color_hex,'') AS color_hex,p.image_id":'').' FROM shop_product_variants v'.($styled?' LEFT JOIN shop_variant_presentation p ON p.variant_id=v.id':'').' WHERE v.product_id=?'.($activeOnly?' AND v.active=1':'').' ORDER BY v.size_label,v.color_label,v.id LIMIT 100');$q->execute([$productId]);return $q->fetchAll();
}
function az_variant_row(string $id): array
{
    if(!az_valid_id($id)||az_schema_version(az_db())<63)throw new AzHttpError(404,'Product option unavailable.','variant_unavailable');
    $styled=az_schema_version(az_db())>=70;
    $q=az_db()->prepare('SELECT v.*'.($styled?",COALESCE(p.color_hex,'') AS color_hex,p.image_id":'').' FROM shop_product_variants v'.($styled?' LEFT JOIN shop_variant_presentation p ON p.variant_id=v.id':'').' WHERE v.id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new AzHttpError(404,'Product option unavailable.','variant_unavailable');return $r;
}
function az_variant_label(array $v): string{return implode(' / ',array_filter([$v['size_label'],$v['color_label']],static fn($s)=>$s!==''));}
function az_variant_available(array $v): ?int{return $v['stock_mode']==='tracked'?max(0,(int)$v['on_hand']-(int)$v['reserved']):null;}
function az_variant_product(array $product,string $variantId): array
{
    $enabled=(bool)az_variant_settings($product['id'])['enabled'];
    if(!$enabled){if($variantId!=='')throw new AzHttpError(409,'Product options changed. Review this product.','variant_changed');return [az_sale_product_row($product),null];}
    if($variantId==='')throw new AzHttpError(409,'Choose a size or color on the product page.','variant_required');
    $variant=az_variant_row($variantId);
    if($variant['product_id']!==$product['id']||!(int)$variant['active'])throw new AzHttpError(409,'This product option is unavailable.','variant_unavailable');
    $product['price_cents']=$variant['price_cents']!==null?(int)$variant['price_cents']:(int)$product['price_cents'];
    $product['title']=mb_safe_trim($product['title'].' · '.az_variant_label($variant),200);
    return [az_sale_product_row($product),$variant];
}
/** Public availability summarizes options; each actual order requires one. */
function az_variant_public_product(array $product): array
{
    if(!az_variant_settings($product['id'])['enabled'])return az_sale_public_product($product);
    $variants=az_variant_rows($product['id'],true);$available=0;$unlimited=false;$prices=[];$best=null;$badgeQuotes=[];$availableBadgeQuotes=[];$context=az_schema_version(az_db())>=66&&($product['checkoutMode']??'')==='stripe'?az_sale_context($product['id']):null;
    foreach($variants as $v){$stock=az_variant_available($v);$available+=$stock??0;$unlimited=$unlimited||$stock===null;$quote=az_sale_price($product['id'],$v['price_cents']!==null?(int)$v['price_cents']:$product['priceCents'],$product['checkoutMode']??'',$context);$prices[]=$quote['unitCents'];$badgeQuotes[]=$quote;if($stock===null||$stock>0)$availableBadgeQuotes[]=$quote;if($best===null||$quote['unitCents']<$best['unitCents'])$best=$quote;}
    $product['hasVariants']=true;$product['localEnabled']=false;$product['priceCents']=$prices?min($prices):$product['priceCents'];$product['priceFrom']=count(array_unique($prices))>1;
    $product['fulfillment']['available']=$unlimited?null:$available;$product['fulfillment']['inStock']=$unlimited||$available>0;$product['fulfillment']['lowStock']=false;
    $product['regularPriceCents']=$best['regularCents']??$product['priceCents'];$product['sale']=$best['sale']??null;
    $product['badgeSavings']=az_shop_badge_savings($availableBadgeQuotes?:$badgeQuotes);
    return $product;
}
function az_variant_cart_product(array $product,string $variantId): array
{
    [$row,$v]=az_variant_product(az_commerce_row($product['id']),$variantId);$product['regularPriceCents']=$row['regular_unit_cents'];$product['priceCents']=$row['price_cents'];$product['sale']=$row['sale'];$product['badgeSavings']=az_shop_badge_savings([['regularCents'=>$row['regular_unit_cents'],'unitCents'=>$row['price_cents'],'sale'=>$row['sale']]]);if(!$v)return $product;
    $available=az_variant_available($v);$product['title']=$row['title'];$product['priceCents']=$row['price_cents'];$product['variantRevision']=(int)$v['revision'];$product['variantSku']=$v['sku'];
    $product['priceFrom']=false;$image=az_variant_image($v,$product['images']??[]);
    if($image)$product['images']=array_merge([$image],array_values(array_filter($product['images'],static fn($candidate)=>$candidate['id']!==$image['id'])));
    $product['fulfillment']['stockMode']=$v['stock_mode'];$product['fulfillment']['available']=$available;$product['fulfillment']['inStock']=$available===null||$available>0;
    return $product;
}
function az_variant_admin_save(array $user,string $action,array $body): array
{
    az_commerce_admin(az_feed_engagement_actor($user));
    $lock=az_community_lock();try{return az_creator_club_write(az_db(),function()use($user,$action,$body):array{
        $productId=az_text($body['productId']??'',32,'Product');$product=az_commerce_row($productId);$cfg=az_variant_settings($productId);
        if($product['checkout_mode']!=='stripe')throw new AzHttpError(409,'Product options require Stripe Checkout.','variant_checkout_required');
        if($action==='settings'){
            $revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Options revision');if($revision!==(int)$cfg['revision'])throw new AzHttpError(409,'Options settings changed. Reload before saving.','revision_conflict');
            $enabled=az_bool($body['enabled']??false,'Product options');
            if ($enabled !== (bool)$cfg['enabled']) {
            $q=az_db()->prepare("SELECT COUNT(*) FROM shop_variant_reservations r JOIN shop_product_variants v ON v.id=r.variant_id WHERE v.product_id=? AND r.status='held'");$q->execute([$productId]);if((int)$q->fetchColumn())throw new AzHttpError(409,'Finish open option checkouts or exchanges before switching inventory.','stock_reserved');
            $q=az_db()->prepare("SELECT COUNT(*) FROM commerce_checkout_attempts WHERE product_id=? AND state IN ('creating','open')");$q->execute([$productId]);if((int)$q->fetchColumn()||(int)az_fulfillment_row($productId)['reserved'])throw new AzHttpError(409,'Finish open product checkouts before switching inventory.','stock_reserved');
            if($enabled&&!az_variant_rows($productId,true))throw new AzHttpError(409,'Add at least one active size or color first.','variant_required');
            }
            if((int)$cfg['revision'])az_db()->prepare('UPDATE shop_variant_settings SET enabled=?,revision=revision+1 WHERE product_id=?')->execute([$enabled?1:0,$productId]);
            else az_db()->prepare('INSERT INTO shop_variant_settings(product_id,enabled) VALUES(?,?)')->execute([$productId,$enabled?1:0]);
            if (array_key_exists('sizeGuide', $body)) az_variant_size_guide_save($user, $productId, $body['sizeGuide']);
            return ['productId'=>$productId];
        }
        if($action!=='variant')throw new AzHttpError(400,'Unsupported options action.','invalid_action');
        $id=az_text($body['id']??'',32,'Option');$old=$id!==''?az_variant_row($id):null;
        if($old&&$old['product_id']!==$productId)throw new AzHttpError(404,'Option unavailable.','not_found');
        $revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Option revision');if($revision!==(int)($old['revision']??0))throw new AzHttpError(409,'This option changed. Reload before saving.','revision_conflict');
        $size=az_text($body['size']??'',64,'Size or option');$color=az_text($body['color']??'',64,'Color');if($size===''&&$color==='')throw new AzHttpError(400,'Enter a size, option or color.','option_required');
        $sku=az_text($body['sku']??'',64,'Option SKU');if($sku==='')throw new AzHttpError(400,'Enter a unique option SKU.','sku_required');
        if(!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/D',$sku))throw new AzHttpError(400,'Use letters, numbers, dots, dashes or underscores in the SKU.','invalid_sku');
        $price=$body['priceCents']??null;if($price!==null)$price=az_integer($price,1,100000000,'Option price');
        $mode=az_enum($body['stockMode']??'tracked',['tracked','made_to_order','unlimited'],'Option inventory');$hand=az_integer($body['onHand']??0,0,100000000,'On-hand quantity');$active=az_bool($body['active']??false,'Option active')?1:0;
        if($old){
            $q=az_db()->prepare("SELECT COUNT(*) FROM shop_variant_reservations WHERE variant_id=? AND status='held'");$q->execute([$id]);
            if($mode!==$old['stock_mode']&&(int)$q->fetchColumn())throw new AzHttpError(409,'Complete reserved orders before changing the inventory mode.','stock_reserved');
            if($mode==='tracked'&&$hand<(int)$old['reserved'])throw new AzHttpError(409,'Stock cannot be less than reserved units.','stock_reserved');
        }elseif(count(az_variant_rows($productId))>=100)throw new AzHttpError(400,'Use up to 100 options per product.','variant_limit');
        $key=hash('sha256',mb_strtolower($size).'|'.mb_strtolower($color));$skuKey=mb_strtolower($sku);
        if($old&&($old['size_label']!==$size||$old['color_label']!==$color||$old['sku']!==$sku)){
            $q=az_db()->prepare('SELECT COUNT(*) FROM shop_variant_reservations WHERE variant_id=?');$q->execute([$id]);
            if((int)$q->fetchColumn())throw new AzHttpError(409,'Size, color and SKU are fixed after checkout. Archive this option and add a new one.','variant_identity_locked');
        }
        $q=az_db()->prepare('SELECT id FROM shop_product_variants WHERE (sku_key=? OR (product_id=? AND option_key=?)) AND id<>?');$q->execute([$skuKey,$productId,$key,$id]);if($q->fetchColumn())throw new AzHttpError(409,'This SKU or size/color combination already exists.','variant_duplicate');
        $delta=$hand-(int)($old['on_hand']??0);$reason=az_text($body['stockReason']??'',180,'Stock change reason');if($delta&&$reason==='')throw new AzHttpError(400,'Record a reason for changing option stock.','stock_reason_required');
        $id=$old['id']??az_id();$now=az_now();
        if($old)az_db()->prepare('UPDATE shop_product_variants SET option_key=?,size_label=?,color_label=?,sku=?,sku_key=?,price_cents=?,stock_mode=?,on_hand=?,active=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$key,$size,$color,$sku,$skuKey,$price,$mode,$hand,$active,$now,$id]);
        else az_db()->prepare('INSERT INTO shop_product_variants(id,product_id,option_key,size_label,color_label,sku,sku_key,price_cents,stock_mode,on_hand,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$productId,$key,$size,$color,$sku,$skuKey,$price,$mode,$hand,$active,$now,$now]);
        if($delta)az_db()->prepare('INSERT INTO shop_variant_events(id,variant_id,actor_id,kind,quantity_delta,detail,created_at) VALUES(?,?,?,\'stock_adjusted\',?,?,?)')->execute([az_id(),$id,$user['id'],$delta,$reason,$now]);
        az_variant_presentation_save($user, $id, $productId, $body);
        return ['productId'=>$productId,'id'=>$id];
    });}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_variant_reserve(string $variantId,int $qty,string $reservation,string $source='stripe'): void
{
    if($qty<1||!az_valid_id($reservation)||!in_array($source,['stripe','exchange'],true))throw new InvalidArgumentException('Invalid option reservation.');
    $key=hash('sha256',$source.'|'.$reservation);$q=az_db()->prepare('SELECT * FROM shop_variant_reservations WHERE stock_key=?');$q->execute([$key]);if($old=$q->fetch()){if($old['variant_id']!==$variantId||(int)$old['quantity']!==$qty)throw new AzHttpError(409,'Reservation identity changed.','stock_reservation_conflict');return;}
    $v=az_variant_row($variantId);if(!(int)$v['active'])throw new AzHttpError(409,'This option is no longer available.','variant_unavailable');
    if($v['stock_mode']==='tracked'){
        $q=az_db()->prepare('UPDATE shop_product_variants SET reserved=reserved+?,revision=revision+1,updated_at=? WHERE id=? AND on_hand-reserved>=0+?');$q->execute([$qty,az_now(),$variantId,$qty]);if($q->rowCount()!==1)throw new AzHttpError(409,'This option no longer has enough stock.','insufficient_stock');
    }
    az_db()->prepare("INSERT INTO shop_variant_reservations(stock_key,variant_id,quantity,stock_mode,status,created_at,updated_at) VALUES(?,?,?,?,'held',?,?)")->execute([$key,$variantId,$qty,$v['stock_mode'],az_now(),az_now()]);
}
function az_variant_resolve(string $reservation,string $resolution,string $source='stripe'): bool
{
    if(!in_array($resolution,['consumed','released'],true))throw new InvalidArgumentException('Invalid option reservation state.');
    $key=hash('sha256',$source.'|'.$reservation);$q=az_db()->prepare('SELECT * FROM shop_variant_reservations WHERE stock_key=?');$q->execute([$key]);$r=$q->fetch();if(!$r)return false;
    if($r['status']===$resolution)return false;if($r['status']!=='held')throw new AzHttpError(409,'This option reservation already closed.','stock_reservation_conflict');
    if($r['stock_mode']==='tracked'){
        $qty=(int)$r['quantity'];$sql=$resolution==='consumed'?'on_hand=on_hand-?,reserved=reserved-?':'reserved=reserved-?';$args=$resolution==='consumed'?[$qty,$qty,az_now(),$r['variant_id'],$qty,$qty]:[$qty,az_now(),$r['variant_id'],$qty];
        $q=az_db()->prepare('UPDATE shop_product_variants SET '.$sql.',revision=revision+1,updated_at=? WHERE id=? AND reserved>=?'.($resolution==='consumed'?' AND on_hand>=?':''));$q->execute($args);if($q->rowCount()!==1)throw new AzHttpError(409,'Option inventory needs reconciliation.','stock_reservation_conflict');
    }
    az_db()->prepare('UPDATE shop_variant_reservations SET status=?,updated_at=? WHERE stock_key=?')->execute([$resolution,az_now(),$key]);
    az_db()->prepare('INSERT INTO shop_variant_events(id,variant_id,kind,quantity_delta,detail,created_at) VALUES(?,?,?,?,?,?)')->execute([az_id(),$r['variant_id'],$resolution==='consumed'?'sale_consumed':'reservation_released',$resolution==='consumed'?-(int)$r['quantity']:0,$source.' reservation '.$resolution,az_now()]);return true;
}
function az_variant_attempt(string $id): ?array
{
    if(az_schema_version(az_db())<63)return null;$q=az_db()->prepare('SELECT * FROM shop_variant_attempts WHERE attempt_id=?');$q->execute([$id]);return $q->fetch()?:null;
}
function az_variant_order(string $id): ?array
{
    if(az_schema_version(az_db())<63)return null;
    $q=az_db()->prepare('SELECT variant_id,title,sku FROM shop_cart_checkout_items WHERE order_id=? AND variant_id IS NOT NULL');$q->execute([$id]);if($r=$q->fetch())return $r;
    $concat=az_db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"CONCAT('stripe:',v.attempt_id)":"('stripe:'||v.attempt_id)";
    $q=az_db()->prepare('SELECT v.variant_id,v.title,v.sku FROM shop_variant_attempts v JOIN commerce_orders o ON o.external_reference='.$concat.' WHERE o.id=?');$q->execute([$id]);return $q->fetch()?:null;
}
function az_variant_return_restock(array $row,int $qty,int $actor): bool
{
    $option=az_variant_order($row['order_id']);if(!$option)return false;
    $v=az_variant_row($option['variant_id']);if($v['stock_mode']!=='tracked')return true;
    az_db()->prepare('UPDATE shop_product_variants SET on_hand=on_hand+?,revision=revision+1,updated_at=? WHERE id=?')->execute([$qty,az_now(),$v['id']]);
    az_db()->prepare('INSERT INTO shop_variant_events(id,variant_id,actor_id,kind,quantity_delta,detail,created_at) VALUES(?,?,?,\'return_inspected\',?,?,?)')->execute([az_id(),$v['id'],$actor,$qty,'Inspected return '.substr($row['id'],0,10),az_now()]);return true;
}
