<?php
declare(strict_types=1);

function az_upgrade_shop_promotions_schema(PDO $db): void
{
    if(az_schema_version($db)<65||az_schema_version($db)>=66)return;
    az_prepare_storage();$lock=fopen(AZ_STORAGE.'/schema-migration.lock','c+b');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Shop promotions upgrade unavailable.');
    try{
        if(az_schema_version($db)>=66)return;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';$uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if(!$mysql)$db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_sale_campaigns(id CHAR(32) PRIMARY KEY,title VARCHAR(120) NOT NULL,description VARCHAR(1000) NOT NULL DEFAULT '',
            kind VARCHAR(12) NOT NULL,value_amount BIGINT NOT NULL,scope VARCHAR(12) NOT NULL,category VARCHAR(24) NULL,state VARCHAR(12) NOT NULL DEFAULT 'draft',
            starts_epoch BIGINT NULL,ends_epoch BIGINT NULL,priority INTEGER NOT NULL DEFAULT 0,allow_coupon INTEGER NOT NULL DEFAULT 0,
            show_banner INTEGER NOT NULL DEFAULT 1,show_feed INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,created_by $uid NOT NULL,
            published_at VARCHAR(32) NULL,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,FOREIGN KEY(created_by) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_sale_products(campaign_id CHAR(32) NOT NULL,product_id CHAR(32) NOT NULL,PRIMARY KEY(campaign_id,product_id),
            FOREIGN KEY(campaign_id) REFERENCES shop_sale_campaigns(id),FOREIGN KEY(product_id) REFERENCES commerce_products(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_sale_items(attempt_id CHAR(32) PRIMARY KEY,campaign_id CHAR(32) NOT NULL,title VARCHAR(120) NOT NULL,campaign_revision INTEGER NOT NULL,
            regular_unit_cents BIGINT NOT NULL,sale_unit_cents BIGINT NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id),FOREIGN KEY(campaign_id) REFERENCES shop_sale_campaigns(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_sale_audit(id CHAR(32) PRIMARY KEY,campaign_id CHAR(32) NOT NULL,actor_id $uid NOT NULL,revision INTEGER NOT NULL,detail VARCHAR(240) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(campaign_id) REFERENCES shop_sale_campaigns(id),FOREIGN KEY(actor_id) REFERENCES users(id))$suffix");
        if($mysql)$db->beginTransaction();$db->exec('UPDATE studio_schema SET version=66 WHERE id=1');$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_sale_now(): int{return PHP_SAPI==='cli'?time():(int)($_SERVER['REQUEST_TIME']??time());}
function az_sale_row(string $id): array
{
    if(!az_valid_id($id)||az_schema_version(az_db())<66)throw new AzHttpError(404,'Promotion unavailable.','not_found');$q=az_db()->prepare('SELECT * FROM shop_sale_campaigns WHERE id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new AzHttpError(404,'Promotion unavailable.','not_found');$q=az_db()->prepare('SELECT product_id FROM shop_sale_products WHERE campaign_id=? ORDER BY product_id');$q->execute([$id]);$r['product_ids']=$q->fetchAll(PDO::FETCH_COLUMN);return $r;
}
function az_sale_save(array $actor,array $body): array
{
    $id=az_text($body['id']??'',32,'Promotion');$old=$id!==''?az_sale_row($id):null;if($old&&az_card_campaign_is_managed_sale($old))throw new AzHttpError(409,'Manage this sale from Card campaigns.','campaign_managed');$revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Promotion revision');if($revision!==(int)($old['revision']??0))throw new AzHttpError(409,'This promotion changed. Reload before saving.','revision_conflict');
    $title=az_text($body['title']??'',120,'Promotion title');if($title==='')throw new AzHttpError(400,'Enter a promotion title.','invalid_promotion');$description=az_text($body['description']??'',1000,'Description');
    $kind=az_enum($body['kind']??'percent',['percent','fixed'],'Discount type');$value=az_integer($body['valueAmount']??0,1,$kind==='percent'?9999:95000000,'Discount value');$scope=az_enum($body['scope']??'category',['store','category','products'],'Applies to');$state=az_enum($body['state']??'draft',['draft','published','paused','archived'],'State');
    $category=$scope==='category'?az_text($body['category']??'',24,'Category'):null;if($category!==null&&!array_key_exists($category,az_shop_categories()))throw new AzHttpError(400,'Choose a current category.','invalid_category');
    $ids=$body['productIds']??[];if(!is_array($ids)||count($ids)>100)throw new AzHttpError(400,'Select up to 100 products.','product_limit');foreach($ids as $pid)if(!is_string($pid)||!az_valid_id($pid))throw new AzHttpError(400,'Choose valid products.','invalid_product');$ids=array_values(array_unique($ids));
    if($scope==='products'&&!$ids)throw new AzHttpError(400,'Choose at least one product.','product_required');
    if($scope!=='products')$ids=[];foreach($ids as $pid){if(!is_string($pid)||!az_valid_id($pid))throw new AzHttpError(400,'Choose valid products.','invalid_product');$p=az_commerce_row($pid);if(!in_array($p['checkout_mode'],['stripe','digital_card'],true))throw new AzHttpError(409,'Promotions require products using Stripe checkout.','invalid_product');}
    $start=($body['startsEpoch']??null)===null?null:az_integer($body['startsEpoch'],1,4102444800,'Start');$end=($body['endsEpoch']??null)===null?null:az_integer($body['endsEpoch'],1,4102444800,'End');if($start!==null&&$end!==null&&$end<=$start)throw new AzHttpError(400,'End must be after start.','invalid_schedule');
    $priority=az_integer($body['priority']??0,0,100,'Display priority');$coupon=az_bool($body['allowCoupon']??false,'Allow coupons')?1:0;$banner=az_bool($body['showBanner']??true,'Shop banner')?1:0;$feed=az_bool($body['showFeed']??false,'Feed post')?1:0;
    if($state==='published'){$q=az_db()->prepare("SELECT COUNT(*) FROM shop_sale_campaigns WHERE state='published' AND id<>?");$q->execute([$id]);if((int)$q->fetchColumn()>=50)throw new AzHttpError(409,'Pause or archive a promotion before publishing another. Up to 50 may be published or scheduled.','promotion_limit');}
    $now=az_now();$published=$old['published_at']??null;if($state==='published')$published=gmdate('Y-m-d\TH:i:s\Z',$start??min(time(),$published!==null?strtotime($published):time()));$id=$old['id']??az_id();
    if(!$old)az_db()->prepare('INSERT INTO shop_sale_campaigns(id,title,description,kind,value_amount,scope,category,state,starts_epoch,ends_epoch,priority,allow_coupon,show_banner,show_feed,created_by,published_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$title,$description,$kind,$value,$scope,$category,$state,$start,$end,$priority,$coupon,$banner,$feed,$actor['id'],$published,$now,$now]);
    else az_db()->prepare('UPDATE shop_sale_campaigns SET title=?,description=?,kind=?,value_amount=?,scope=?,category=?,state=?,starts_epoch=?,ends_epoch=?,priority=?,allow_coupon=?,show_banner=?,show_feed=?,published_at=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$title,$description,$kind,$value,$scope,$category,$state,$start,$end,$priority,$coupon,$banner,$feed,$published,$now,$id]);
    az_db()->prepare('DELETE FROM shop_sale_products WHERE campaign_id=?')->execute([$id]);$q=az_db()->prepare('INSERT INTO shop_sale_products(campaign_id,product_id) VALUES(?,?)');foreach($ids as $pid)$q->execute([$id,$pid]);
    az_db()->prepare('INSERT INTO shop_sale_audit(id,campaign_id,actor_id,revision,detail,created_at) VALUES(?,?,?,?,?,?)')->execute([az_id(),$id,$actor['id'],$revision+1,$state.' · '.$scope.' · '.$kind.' '.$value,$now]);
    $GLOBALS['az_sale_generation']=(int)($GLOBALS['az_sale_generation']??0)+1;return ['id'=>$id,'revision'=>$revision+1];
}
function az_sale_active(?int $now=null): array
{
    if(az_schema_version(az_db())<66)return [];$now=$now??az_sale_now();$key=spl_object_id(az_db()).'|'.$now.'|'.($GLOBALS['az_sale_generation']??0).'|'.(int)($_SESSION['user_id']??0).'|'.az_stripe_config()['mode'];
    if(($GLOBALS['az_sale_cache_key']??'')===$key)return $GLOBALS['az_sale_cache'];
    $q=az_db()->prepare("SELECT * FROM shop_sale_campaigns WHERE state='published' AND (starts_epoch IS NULL OR starts_epoch<=?) AND (ends_epoch IS NULL OR ends_epoch>?) ORDER BY priority DESC,id LIMIT 50");$q->execute([$now,$now]);$rows=$q->fetchAll();$targets=[];
    if($rows){$ids=array_column($rows,'id');$q=az_db()->prepare('SELECT campaign_id,product_id FROM shop_sale_products WHERE campaign_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);foreach($q->fetchAll() as $r)$targets[$r['campaign_id']][$r['product_id']]=true;}
    $filtered=[];foreach($rows as $row){$row['products']=$targets[$row['id']]??[];try{if($sale=az_card_campaign_filter_sale(az_db(),$row,$now))$filtered[]=$sale;}catch(Throwable $e){az_log_exception($e);}}
    $GLOBALS['az_sale_cache_key']=$key;$GLOBALS['az_sale_cache']=$filtered;return $filtered;
}
function az_sale_context(string $id): array
{
    $q=az_db()->prepare('SELECT category FROM commerce_product_catalog WHERE product_id=?');$q->execute([$id]);return ['category'=>(string)($q->fetchColumn()?:'lifestyle'),'campaigns'=>az_sale_active()];
}
function az_sale_price(string $id,int $base,string $checkout='stripe',?array $context=null): array
{
    $result=['unitCents'=>$base,'regularCents'=>$base,'sale'=>null];if(!in_array($checkout,['stripe','digital_card'],true)||az_schema_version(az_db())<66)return $result;$context=$context??az_sale_context($id);
    foreach($context['campaigns'] as $row){
        if(($row['scope']==='category'&&$row['category']!==$context['category'])||($row['scope']==='products'&&!isset($row['products'][$id])))continue;
        $net=$base-($row['kind']==='percent'?intdiv($base*(int)$row['value_amount'],10000):(int)$row['value_amount']);
        if($net<50||$net>=$result['unitCents'])continue;
        $result['unitCents']=$net;$result['sale']=['id'=>$row['id'],'title'=>$row['title'],'revision'=>(int)$row['revision'],'allowCoupon'=>(bool)$row['allow_coupon'],'endsEpoch'=>$row['ends_epoch']!==null?(int)$row['ends_epoch']:null];
    }return $result;
}
function az_sale_product_row(array $row): array
{
    $price=az_sale_price($row['id'],(int)$row['price_cents'],$row['checkout_mode']??'');$row['regular_unit_cents']=$price['regularCents'];$row['price_cents']=$price['unitCents'];$row['sale']=$price['sale'];return $row;
}
function az_sale_public_product(array $product): array
{
    $price=az_sale_price($product['id'],(int)$product['priceCents'],$product['checkoutMode']??'');$product['regularPriceCents']=$price['regularCents'];$product['priceCents']=$price['unitCents'];$product['sale']=$price['sale'];return $product;
}
function az_sale_assert_coupon(string $code,array $products): void
{
    if($code==='')return;foreach($products as $p)if(!empty($p['sale'])&&!$p['sale']['allowCoupon'])throw new AzHttpError(409,'Coupons cannot be combined with the '.$p['sale']['title'].' sale. Remove the coupon or sale item.','coupon_sale_conflict');
}
function az_sale_snapshot(string $attempt,array $product): void
{
    if(empty($product['sale']))return;$s=$product['sale'];az_db()->prepare('INSERT INTO shop_sale_items(attempt_id,campaign_id,title,campaign_revision,regular_unit_cents,sale_unit_cents,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$attempt,$s['id'],$s['title'],$s['revision'],$product['regular_unit_cents']??$product['regularPriceCents'],$product['price_cents']??$product['priceCents'],az_now()]);
}
function az_sale_sql_target(array $s): string
{
    $db=az_db();
    if(az_card_campaign_is_managed_sale($s))return $s['products']?'p.id IN ('.implode(',',array_map(static fn($id)=>$db->quote($id),array_keys($s['products']))).')':'1=0';
    return match($s['scope']){'category'=>"COALESCE(c.category,'lifestyle')=".$db->quote($s['category']),'products'=>'EXISTS(SELECT 1 FROM shop_sale_products st WHERE st.product_id=p.id AND st.campaign_id='.$db->quote($s['id']).')',default=>'1=1'};
}
function az_sale_sql_net(array $s,string $base): string
{
    $discount=$s['kind']==='percent'?(az_db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'FLOOR(('.$base.')*'.(int)$s['value_amount'].'/10000)':'(('.$base.')*'.(int)$s['value_amount'].'/10000)'):(string)(int)$s['value_amount'];return '(('.$base.')-('.$discount.'))';
}
function az_sale_sql_price(string $base): string
{
    $terms=[$base];foreach(az_sale_active() as $s){$net=az_sale_sql_net($s,$base);$terms[]="CASE WHEN p.checkout_mode IN ('stripe','digital_card') AND (".az_sale_sql_target($s).') AND '.$net.'>=50 AND '.$net.'<('.$base.') THEN '.$net.' ELSE ('.$base.') END';}
    if(count($terms)===1)return $base;return (az_db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'LEAST':'MIN').'('.implode(',',$terms).')';
}
function az_sale_sort_price_sql(): string
{
    $base=az_sale_sql_price('p.price_cents');$variant=az_sale_sql_price('COALESCE(v.price_cents,p.price_cents)');return "CASE WHEN EXISTS(SELECT 1 FROM shop_variant_settings vs WHERE vs.product_id=p.id AND vs.enabled=1) THEN COALESCE((SELECT MIN($variant) FROM shop_product_variants v WHERE v.product_id=p.id AND v.active=1),$base) ELSE $base END";
}
function az_sale_eligible_sql(array $s): string
{
    $base=az_sale_sql_net($s,'p.price_cents');$variant=az_sale_sql_net($s,'COALESCE(v.price_cents,p.price_cents)');
    return "p.checkout_mode IN ('stripe','digital_card') AND (".az_sale_sql_target($s).") AND ((NOT EXISTS(SELECT 1 FROM shop_variant_settings vs WHERE vs.product_id=p.id AND vs.enabled=1) AND $base>=50 AND $base<p.price_cents) OR (EXISTS(SELECT 1 FROM shop_variant_settings vs WHERE vs.product_id=p.id AND vs.enabled=1) AND EXISTS(SELECT 1 FROM shop_product_variants v WHERE v.product_id=p.id AND v.active=1 AND $variant>=50 AND $variant<COALESCE(v.price_cents,p.price_cents))))";
}
function az_sale_public_campaigns(): array
{
    if(az_schema_version(az_db())<66)return [];$layout=az_shop_homepage_state()['published_json'];if(!$layout['storeEnabled'])return [];$allowed=[];foreach(az_shop_categories() as $slug=>$label)if(az_shop_category_enabled($slug,$layout))$allowed[]=$slug;if(!$allowed)return [];
    $out=[];foreach(az_sale_active() as $s){if(az_card_campaign_is_managed_sale($s))continue;$q=az_db()->prepare("SELECT COUNT(*) FROM commerce_products p LEFT JOIN commerce_product_catalog c ON c.product_id=p.id WHERE p.state='active' AND COALESCE(c.category,'lifestyle') IN (".implode(',',array_fill(0,count($allowed),'?')).') AND '.az_sale_eligible_sql($s));$q->execute($allowed);$s['product_count']=(int)$q->fetchColumn();if($s['product_count'])$out[]=$s;}return $out;
}
function az_sale_public_row(string $id): array
{
    if(!az_valid_id($id))throw new AzHttpError(404,'Promotion unavailable.','not_found');foreach(az_sale_public_campaigns() as $s)if($s['id']===$id)return $s;throw new AzHttpError(404,'This promotion has ended or is unavailable.','not_found');
}
function az_sale_admin_page(int $page): array
{
    $where=az_card_campaign_has(az_db(),'shop_sale_campaigns','card_campaign_id')?' WHERE card_campaign_id IS NULL':'';$rows=az_db()->query('SELECT * FROM shop_sale_campaigns'.$where.' ORDER BY updated_at DESC,id DESC LIMIT 21 OFFSET '.(($page-1)*20))->fetchAll();return ['items'=>array_slice($rows,0,20),'hasMore'=>count($rows)>20];
}
function az_sale_badge(array $product): void
{
    if(empty($product['sale']))return;?><p class="azh-sale-price" data-sale-badge><span><?=az_h($product['sale']['title'])?></span> <span>Was <s>$<?=number_format($product['regularPriceCents']/100,2)?></s></span></p><?php
}
function az_sale_banners(): void
{
    $sales=array_values(array_filter(az_sale_public_campaigns(),static fn(array $s):bool=>(bool)$s['show_banner']));if(!$sales)return;
    ?><aside class="azh-sale-banners" aria-label="Current shop offers"><?php foreach($sales as $index=>$s): if($index===3): ?><details><summary>More current offers (<?=count($sales)-3?>)</summary><?php endif; ?><section class="azh-sale-banner" data-sale-banner="<?=az_h($s['id'])?>"><div><p class="azh-shop-kicker">CURRENT OFFER</p><h2><?=az_h($s['title'])?></h2><p><?=az_h($s['description'])?></p><?php if($s['ends_epoch']!==null): ?><p>Ends <time datetime="<?=gmdate('Y-m-d\TH:i:s\Z',(int)$s['ends_epoch'])?>"><?=(new DateTimeImmutable('@'.$s['ends_epoch']))->setTimezone(new DateTimeZone('America/Phoenix'))->format('M j, g:i a')?> Phoenix time</time></p><?php endif; ?></div><a class="azh-store-button" href="shop.php?sale=<?=az_h($s['id'])?>#shop-browse">Shop this offer <span class="sr-only"><?=az_h($s['title'])?></span></a></section><?php endforeach; if(count($sales)>3): ?></details><?php endif; ?></aside><?php
}
function az_sale_search_products(string $search,int $page): array
{
    $where="checkout_mode IN ('stripe','digital_card') AND state IN ('active','draft')";$args=[];
    if($search!==''){$where.=" AND LOWER(title) LIKE ? ESCAPE '!'";$args[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],mb_strtolower($search)).'%';}
    $q=az_db()->prepare('SELECT id,title,state FROM commerce_products WHERE '.$where.' ORDER BY title,id LIMIT 25 OFFSET '.(($page-1)*24));$q->execute($args);$rows=$q->fetchAll();return ['items'=>array_slice($rows,0,24),'hasMore'=>count($rows)>24,'page'=>$page];
}
function az_sale_snapshots(array $attempts): array
{
    if(!$attempts||az_schema_version(az_db())<66)return [];$q=az_db()->prepare('SELECT attempt_id,title AS sale_title,regular_unit_cents,sale_unit_cents FROM shop_sale_items WHERE attempt_id IN ('.implode(',',array_fill(0,count($attempts),'?')).')');$q->execute($attempts);return array_column($q->fetchAll(),null,'attempt_id');
}
