<?php
declare(strict_types=1);

/**
 * Card campaigns wrap the reviewed editions, native Shop sale prices, stock,
 * Stripe attempts, Club rewards and commission settlements. They never create
 * a second payment, inventory or payout system. A durable product marker makes
 * an interrupted optional schema upgrade fail closed for affected products.
 */
const AZ_CARD_CAMPAIGN_TABLES = ['creative_card_campaigns','creative_card_campaign_items','creative_card_campaign_audit'];
const AZ_CARD_CAMPAIGN_KINDS = ['collection'=>'Collection','seasonal'=>'Seasonal release','presale'=>'Pre-sale print run','limited'=>'Limited edition','giveaway'=>'Promotional giveaway','monthly'=>'Monthly collectible'];
const AZ_CARD_CAMPAIGN_ACCESS = ['public'=>'Public campaign (regular retail remains available)','launch'=>'Scheduled purchase window','early'=>'Club early access, then public','club'=>'Club-exclusive purchase window'];

function az_card_campaign_columns(PDO $db, string $table, bool $refresh=false): array
{
    static $cache;
    $cache ??= new WeakMap();
    $tables=$cache[$db]??[];
    if (!$refresh && isset($tables[$table])) return $tables[$table];
    if (!in_array($table,['commerce_products','commerce_checkout_attempts','commerce_orders','shop_sale_campaigns','creative_digital_rewards'],true)) throw new InvalidArgumentException('Invalid campaign schema table.');
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            $q=$db->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=?');
            $q->execute([$table]); $cols=$q->fetchAll(PDO::FETCH_COLUMN);
        } else $cols=array_column($db->query('PRAGMA table_info('.$table.')')->fetchAll(),'name');
        $tables[$table]=array_fill_keys($cols,true);
        $cache[$db]=$tables;
        return $tables[$table];
    } catch (PDOException $e) { az_log_exception($e); return []; }
}
function az_card_campaign_has(PDO $db,string $table,string $column): bool
{
    return isset(az_card_campaign_columns($db,$table)[$column]);
}
function az_card_campaign_ready(PDO $db): bool
{
    if (!az_card_campaign_has($db,'commerce_products','card_campaign_id') ||
        !az_card_campaign_has($db,'shop_sale_campaigns','card_campaign_id') ||
        !az_card_campaign_has($db,'shop_sale_campaigns','card_tier_only') ||
        !az_card_campaign_has($db,'commerce_checkout_attempts','card_campaign_revision') ||
        !az_card_campaign_has($db,'commerce_checkout_attempts','card_campaign_source') ||
        !az_card_campaign_has($db,'commerce_checkout_attempts','card_campaign_id') ||
        !az_card_campaign_has($db,'commerce_checkout_attempts','card_commission_owner_id') ||
        !az_card_campaign_has($db,'commerce_orders','card_commission_owner_id') ||
        !az_card_campaign_has($db,'creative_digital_rewards','card_campaign_id')) return false;
    return az_creative_tables_ready($db,AZ_CARD_CAMPAIGN_TABLES);
}
function az_card_campaign_db(): PDO
{
    $db=az_digital_db();
    if (az_card_campaign_ready($db)) return $db;
    if ($db->inTransaction()) throw new AzHttpError(503,'Card campaigns are temporarily unavailable.','campaign_pending');
    $lock=null;
    try {
        az_prepare_storage();
        $lock=@fopen(AZ_STORAGE.'/schema-migration.lock','c+b');
        if (!$lock||!flock($lock,LOCK_EX)) throw new RuntimeException('Campaign setup unavailable.');
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $uid=$mysql?'BIGINT UNSIGNED':'INTEGER';
        $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creative_card_campaigns (
            id CHAR(32) PRIMARY KEY,owner_id $uid NOT NULL,title VARCHAR(120) NOT NULL,description TEXT NOT NULL,
            kind VARCHAR(16) NOT NULL,access_mode VARCHAR(12) NOT NULL,tier_id CHAR(32) NULL,
            starts_epoch BIGINT NOT NULL,public_epoch BIGINT NOT NULL,ends_epoch BIGINT NOT NULL,zone VARCHAR(80) NOT NULL,
            dispatch_date VARCHAR(10) NULL,public_discount INTEGER NOT NULL,member_discount INTEGER NOT NULL,
            commission_bps INTEGER NOT NULL DEFAULT 0,show_feed INTEGER NOT NULL DEFAULT 0,
            state VARCHAR(12) NOT NULL,revision INTEGER NOT NULL DEFAULT 1,review_note TEXT NOT NULL,
            reviewer_id $uid NULL,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(owner_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_card_campaign_items (
            campaign_id CHAR(32) NOT NULL,product_id CHAR(32) NOT NULL,edition_id CHAR(32) NOT NULL,format VARCHAR(8) NOT NULL,
            product_revision INTEGER NOT NULL,position INTEGER NOT NULL,quantity_cap INTEGER NULL,batch_quantity INTEGER NOT NULL DEFAULT 0,
            print_job_id CHAR(32) NULL,free_reward INTEGER NOT NULL DEFAULT 0,reward_id CHAR(32) NULL,
            PRIMARY KEY(campaign_id,product_id),FOREIGN KEY(campaign_id) REFERENCES creative_card_campaigns(id),
            FOREIGN KEY(product_id) REFERENCES commerce_products(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_card_campaign_audit (
            id CHAR(32) PRIMARY KEY,campaign_id CHAR(32) NOT NULL,actor_id $uid NOT NULL,revision INTEGER NOT NULL,
            action VARCHAR(24) NOT NULL,detail VARCHAR(240) NOT NULL,created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(campaign_id) REFERENCES creative_card_campaigns(id))$suffix");
        $columns=[
            'commerce_products'=>['card_campaign_id'=>'CHAR(32) NULL'],
            'shop_sale_campaigns'=>['card_campaign_id'=>'CHAR(32) NULL','card_tier_only'=>'INTEGER NOT NULL DEFAULT 0'],
            'commerce_checkout_attempts'=>['card_campaign_id'=>'CHAR(32) NULL','card_campaign_revision'=>'INTEGER NULL',
                'card_campaign_source'=>'VARCHAR(16) NULL','card_commission_owner_id'=>"$uid NULL"],
            'commerce_orders'=>['card_commission_owner_id'=>"$uid NULL"],
            'creative_digital_rewards'=>['card_campaign_id'=>'CHAR(32) NULL'],
        ];
        foreach($columns as $table=>$fields) {
            $current=az_card_campaign_columns($db,$table,true);
            foreach($fields as $column=>$type) if (!isset($current[$column])) $db->exec("ALTER TABLE $table ADD COLUMN $column $type");
            az_card_campaign_columns($db,$table,true);
        }
        $indexes=[['creative_card_campaigns','card_campaign_owner','owner_id,state,updated_at'],
            ['creative_card_campaign_items','card_campaign_product','product_id'],
            ['commerce_checkout_attempts','card_campaign_sales','card_campaign_id,product_id,mode,state'],
            ['commerce_orders','card_commission_owner','card_commission_owner_id']];
        foreach($indexes as [$table,$index,$fields]) {
            if($mysql) {
                $q=$db->prepare('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
                $q->execute([$table,$index]);
                if(!$q->fetchColumn())$db->exec("CREATE INDEX $index ON $table($fields)");
            } else $db->exec("CREATE INDEX IF NOT EXISTS $index ON $table($fields)");
        }
        if (!$mysql) $db->commit();
        if (!az_card_campaign_ready($db)) throw new RuntimeException('Campaign tables incomplete.');
        return $db;
    } catch(Throwable $e) {
        if($db->inTransaction())$db->rollBack();
        foreach(['commerce_products','shop_sale_campaigns','commerce_checkout_attempts','commerce_orders','creative_digital_rewards'] as $table)az_card_campaign_columns($db,$table,true);
        az_log_exception($e);
        throw new AzHttpError(503,'Card campaigns are temporarily unavailable. Existing non-campaign Shop products are unchanged.','campaign_pending');
    } finally { if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);} }
}
function az_card_campaign_missing(): never
{
    throw new AzHttpError(404,'This card campaign is unavailable.','campaign_unavailable');
}
function az_card_campaign_changed(string $message='This campaign or edition changed. Review it before continuing.'): never
{
    throw new AzHttpError(409,$message,'campaign_changed');
}
function az_card_campaign_author(array $actor): array
{
    $fresh=az_account_user((int)($actor['id']??0));
    if(!$fresh||$fresh['status']!=='active'||(!az_has_role($fresh,'model')&&!az_has_role($fresh,'admin')))
        throw new AzHttpError(403,'Model or administrator access is required.','role_required');
    return $fresh;
}
function az_card_campaign_viewer(): ?array
{
    if(empty($_SESSION['user_id']))return null;
    try{return az_shop_buyer();}catch(AzHttpError $e){if($e->status!==401)throw $e;return null;}
}
function az_card_campaign_row(PDO $db,string $id): array
{
    if(!az_valid_id($id)||!az_card_campaign_ready($db))az_card_campaign_missing();
    $q=$db->prepare('SELECT * FROM creative_card_campaigns WHERE id=?');$q->execute([$id]);
    return $q->fetch()?:az_card_campaign_missing();
}
function az_card_campaign_items(PDO $db,string $id): array
{
    $q=$db->prepare('SELECT * FROM creative_card_campaign_items WHERE campaign_id=? ORDER BY position,product_id');$q->execute([$id]);return $q->fetchAll();
}
function az_card_campaign_product(PDO $db,string $id): ?array
{
    if(!az_valid_id($id))return null;
    $q=$db->prepare("SELECT * FROM commerce_products WHERE id=? AND state='active' AND checkout_mode IN ('stripe','digital_card')");$q->execute([$id]);$p=$q->fetch();
    if(!$p||$p['currency']!=='USD'||(int)$p['price_cents']<50||az_variant_settings($id)['enabled'])return null;
    if($p['checkout_mode']==='digital_card'){
        $e=az_digital_product_edition($db,$id);
        if(!$e)return null;
        return $p+['edition_id'=>$e['id'],'card_owner'=>(int)$e['creator_id'],'format'=>'digital','card_id'=>$e['card_id'],'edition'=>$e];
    }
    if(!az_creative_schema_ready($db,71))return null;
    $e=az_print_product_edition($id);
    if(!$e||$e['state']!=='approved')return null;
    $u=az_account_user((int)$e['owner_id']);
    if(!$u||!az_creative_can_author($u))return null;
    return $p+['edition_id'=>$e['id'],'card_owner'=>(int)$e['owner_id'],'format'=>'print','card_id'=>$e['card_id'],'edition'=>$e];
}
function az_card_campaign_owner_products(PDO $db,int $owner,?int $limit=null): array
{
    if(!az_creative_schema_ready($db,71))return [];
    $sql="SELECT l.product_id,p.title FROM creative_print_products l JOIN creative_print_editions e ON e.id=l.edition_id JOIN commerce_products p ON p.id=l.product_id AND p.state='active' WHERE e.owner_id=?";
    $args=[$owner];
    if(az_digital_ready($db)){$sql.=" UNION SELECT l.product_id,p.title FROM creative_digital_products l JOIN creative_digital_editions e ON e.id=l.edition_id JOIN commerce_products p ON p.id=l.product_id AND p.state='active' WHERE e.creator_id=?";$args[]=$owner;}
    $q=$db->prepare($sql.' ORDER BY 2,1');$q->execute($args);$rows=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id) if($p=az_card_campaign_product($db,$id)){
        $rows[$id]=$p;if($limit!==null&&count($rows)>=$limit)break;
    }
    return $rows;
}
function az_card_campaign_tier(PDO $db,int $owner,?string $tier): ?array
{
    if($tier===null||!az_valid_id($tier))return null;
    $q=$db->prepare("SELECT * FROM creator_club_tiers WHERE id=? AND creator_id=? AND state='approved' AND archived=0");
    $q->execute([$tier,$owner]);return $q->fetch()?:null;
}
function az_card_campaign_member(PDO $db,array $c,?array $viewer,string $mode): bool
{
    if(!$viewer||!$c['tier_id']||!az_card_campaign_tier($db,(int)$c['owner_id'],$c['tier_id']))return false;
    // Existing invoice/refund/dispute checks; test grants never unlock live sales.
    return az_digital_reward_access($db,(int)$viewer['id'],['active'=>1,'creator_id'=>$c['owner_id'],'tier_id'=>$c['tier_id']],$mode)===$mode;
}
function az_card_campaign_restricted(array $c): bool
{
    return $c['access_mode']!=='public'||in_array($c['kind'],['presale','limited'],true);
}
function az_card_campaign_live(array $c,int $now): bool
{
    return $c['state']==='approved'&&$now>=(int)$c['starts_epoch']&&$now<(int)$c['ends_epoch'];
}
function az_card_campaign_visible(array $c,?array $viewer): bool
{
    $creator=az_account_user((int)$c['owner_id']);
    return $creator&&az_creative_can_author($creator)&&az_social_visible(az_social_row((int)$creator['id']),$viewer,$creator);
}
function az_card_campaign_audience(PDO $db,array $c,?array $viewer,string $mode,int $now): bool
{
    if(!az_card_campaign_live($c,$now)||!az_card_campaign_visible($c,$viewer))return false;
    if($c['access_mode']==='club'||($c['access_mode']==='early'&&$now<(int)$c['public_epoch']))
        return az_card_campaign_member($db,$c,$viewer,$mode);
    return true;
}
function az_card_campaign_matching(PDO $db,array $item,array $c): ?array
{
    $p=az_card_campaign_product($db,$item['product_id']);
    if(!$p||$p['card_owner']!==(int)$c['owner_id']||$p['edition_id']!==$item['edition_id']||
        $p['format']!==$item['format']||($p['card_campaign_id']??null)!==$c['id'])return null;
    if($p['format']==='print'&&$item['quantity_cap']!==null&&az_fulfillment_row($p['id'])['stock_mode']!=='tracked')return null;
    if(!az_digital_retail_enabled($p['id']))return null;
    return $p;
}
function az_card_campaign_schedule(array $body): array
{
    $zone=az_gift_zone($body['zone']??'America/Phoenix');
    $start=az_gift_wall_epoch(az_text($body['start']??'',16,'Campaign start'),$zone);
    $end=az_gift_wall_epoch(az_text($body['end']??'',16,'Campaign end'),$zone);
    $access=az_enum($body['access']??'public',array_keys(AZ_CARD_CAMPAIGN_ACCESS),'Purchase access');
    $public=$access==='early'?az_gift_wall_epoch(az_text($body['publicStart']??'',16,'Public launch'),$zone):$start;
    if($start<time()-86400||$end<=max(time(),$start)||$end>time()+366*86400||
        ($access==='early'&&($public<=$start||$public>=$end)))
        throw new AzHttpError(400,'Choose a valid upcoming campaign (up to one year), with public launch after early access and before the end.','campaign_schedule');
    return [$start,$public,$end,$zone->getName(),$access];
}
function az_card_campaign_write(PDO $db,callable $fn): mixed
{
    $lock=az_community_lock();
    try{return az_creator_club_write($db,$fn);}finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_card_campaign_audit(PDO $db,array $c,int $actor,string $action,string $detail=''): void
{
    $db->prepare('INSERT INTO creative_card_campaign_audit(id,campaign_id,actor_id,revision,action,detail,created_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([az_id(),$c['id'],$actor,$c['revision'],$action,$detail,az_now()]);
    $GLOBALS['az_sale_generation']=($GLOBALS['az_sale_generation']??0)+1;
}
function az_card_campaign_save(array $actor,array $body): array
{
    $actor=az_card_campaign_author($actor);$db=az_card_campaign_db();$owner=(int)$actor['id'];
    $id=az_creative_project_id($body['id']??null);
    $rev=az_integer($body['revision']??0,0,PHP_INT_MAX,'Campaign revision');
    $title=az_creative_library_text($body['title']??'',120,'a campaign title',true);
    $description=az_creative_library_text($body['description']??'',1600,'campaign description',true);
    $kind=az_enum($body['kind']??'collection',array_keys(AZ_CARD_CAMPAIGN_KINDS),'Campaign type');
    [$start,$public,$end,$zone,$access]=az_card_campaign_schedule($body);
    if(in_array($kind,['presale','limited'],true)&&$access==='public')throw new AzHttpError(400,'Pre-sale and limited campaigns require a scheduled purchase window.','campaign_access');
    $tier=az_text($body['tier']??'',32,'Club tier')?:null;
    $discount=az_integer($body['discountBps']??0,0,9000,'Public discount basis points');
    $member=az_integer($body['memberDiscountBps']??0,0,9000,'Member discount basis points');
    if(($access==='club'||$access==='early'||$member>0||$kind==='monthly')&&!$tier)throw new AzHttpError(400,'Select an approved Club tier.','campaign_tier');
    if($member>0&&$member<$discount)throw new AzHttpError(400,'Member discount must be at least the public discount.','campaign_discount');
    if($kind==='giveaway'&&($discount||$member||$access!=='public'))throw new AzHttpError(400,'Giveaway batches are promotional print jobs, not discounted retail checkout.','campaign_giveaway');
    $dispatch=null;
    if($kind==='presale'){
        $dispatch=az_text($body['dispatchDate']??'',10,'Expected dispatch date');
        $d=DateTimeImmutable::createFromFormat('!Y-m-d',$dispatch,new DateTimeZone($zone));
        if(!$d||$d->format('Y-m-d')!==$dispatch||$dispatch<(new DateTimeImmutable('@'.$end))->setTimezone(new DateTimeZone($zone))->format('Y-m-d'))
            throw new AzHttpError(400,'Enter an expected dispatch date on or after the pre-sale closes.','campaign_dispatch');
    }
    $ids=$body['productIds']??[];
    if(!is_array($ids)||count($ids)<1||count($ids)>12||count(array_filter($ids,static fn($v)=>is_string($v)&&az_valid_id($v)))!==count($ids)||count(array_unique($ids))!==count($ids))
        throw new AzHttpError(400,'Select 1–12 distinct approved card products.','campaign_products');
    foreach(['editions','productRevisions','limits','batches','rewards'] as $map)
        if(isset($body[$map])&&!is_array($body[$map]))throw new AzHttpError(400,'Choose valid card edition options.','campaign_products');
    $show=az_bool($body['showFeed']??false,'Feed announcement')?1:0;
    $submit=az_bool($body['submit']??false,'Submit for review');
    return az_card_campaign_write($db,function()use($db,$owner,$id,$rev,$title,$description,$kind,$access,$tier,$start,$public,$end,$zone,$dispatch,$discount,$member,$show,$ids,$body,$submit):array{
        az_creative_library_owner_lock($db,$owner);
        if($tier&&!az_card_campaign_tier($db,$owner,$tier))az_card_campaign_changed('Choose your own approved, available Club tier.');
        $q=$db->prepare('SELECT * FROM creative_card_campaigns WHERE id=?');$q->execute([$id]);$old=$q->fetch();
        if($old&&(int)$old['owner_id']!==$owner)az_card_campaign_missing();
        if(($old&&(!in_array($old['state'],['draft','declined'],true)||(int)$old['revision']!==$rev))||(!$old&&$rev!==0))az_card_campaign_changed();
        $items=[];$rewards=0;
        foreach($ids as $pos=>$pid){
            $p=az_card_campaign_product($db,$pid);
            if(!$p||$p['card_owner']!==$owner||$p['edition_id']!==($body['editions'][$pid]??null)||
                (int)$p['revision']!==az_integer($body['productRevisions'][$pid]??0,1,PHP_INT_MAX,'Product revision'))
                az_card_campaign_changed('Select your own current, approved card editions.');
            if(!az_digital_retail_enabled($pid))az_card_campaign_changed('Enable the Shop category before scheduling a campaign.');
            $cap=az_integer($body['limits'][$pid]??0,0,100000,'Edition quantity limit')?:null;
            $batch=az_integer($body['batches'][$pid]??0,0,1000,'Print batch quantity');
            $reward=az_bool($body['rewards'][$pid]??false,'Club digital reward')?1:0;
            if($p['format']==='digital'&&($cap!==null||$batch||in_array($kind,['presale','limited','giveaway'],true)))
                throw new AzHttpError(400,'Print-run campaigns and print quantities require printed editions.','campaign_print_required');
            if($p['format']==='print'&&$reward)throw new AzHttpError(400,'Free Club greetings require a digital edition.','campaign_reward');
            if(in_array($kind,['presale','limited'],true)&&$cap===null)throw new AzHttpError(400,'Set a quantity cap on each print edition.','campaign_limit');
            if($kind==='giveaway'&&($batch<1||$cap!==null))throw new AzHttpError(400,'Set the complimentary print batch quantity; no retail sales cap is needed.','campaign_giveaway');
            if($cap!==null&&($access==='public'||az_fulfillment_row($pid)['stock_mode']!=='tracked'))throw new AzHttpError(400,'A limited print edition needs tracked stock and a scheduled purchase window.','campaign_limit');
            if($reward&&!$tier)throw new AzHttpError(400,'Select a Club tier for free digital greetings.','campaign_tier');
            foreach([$discount,$member] as $bps)if($bps&&((int)$p['price_cents']-intdiv((int)$p['price_cents']*$bps,10000)<50))throw new AzHttpError(400,'Discounted card prices must be at least $0.50.','campaign_discount');
            $items[]=[$id,$pid,$p['edition_id'],$p['format'],$p['revision'],$pos,$cap,$batch,$reward];
            $rewards+=$reward;
        }
        if($kind==='monthly'&&!$rewards)throw new AzHttpError(400,'Choose at least one digital Club reward for the monthly collectible.','campaign_reward');
        $state=$submit?'pending':'draft';$now=az_now();
        if(!$old){
            $q=$db->prepare("SELECT COUNT(*) FROM creative_card_campaigns WHERE owner_id=? AND state IN ('draft','pending','approved','paused')");
            $q->execute([$owner]);if((int)$q->fetchColumn()>=50)throw new AzHttpError(409,'End or archive an earlier campaign first.','campaign_limit');
            $db->prepare('INSERT INTO creative_card_campaigns(id,owner_id,title,description,kind,access_mode,tier_id,starts_epoch,public_epoch,ends_epoch,zone,dispatch_date,public_discount,member_discount,show_feed,state,review_note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id,$owner,$title,$description,$kind,$access,$tier,$start,$public,$end,$zone,$dispatch,$discount,$member,$show,$state,'',$now,$now]);
        }else{
            $q=$db->prepare('UPDATE creative_card_campaigns SET title=?,description=?,kind=?,access_mode=?,tier_id=?,starts_epoch=?,public_epoch=?,ends_epoch=?,zone=?,dispatch_date=?,public_discount=?,member_discount=?,show_feed=?,state=?,review_note=?,revision=revision+1,updated_at=? WHERE id=? AND revision=?');
            $q->execute([$title,$description,$kind,$access,$tier,$start,$public,$end,$zone,$dispatch,$discount,$member,$show,$state,'',$now,$id,$rev]);if($q->rowCount()!==1)az_card_campaign_changed();
            $db->prepare('DELETE FROM creative_card_campaign_items WHERE campaign_id=?')->execute([$id]);
        }
        $q=$db->prepare('INSERT INTO creative_card_campaign_items(campaign_id,product_id,edition_id,format,product_revision,position,quantity_cap,batch_quantity,free_reward) VALUES(?,?,?,?,?,?,?,?,?)');
        foreach($items as $item)$q->execute($item);
        $c=az_card_campaign_row($db,$id);az_card_campaign_audit($db,$c,$owner,$state);
        if($submit)foreach(az_agent_workspace_admin_ids($db) as $admin)az_commerce_queue('card-campaign-review:'.$id.':'.$c['revision'].':'.$admin,$owner,$admin,'card_campaign_review','Card campaign review requested','Review the editions, schedule, stock and creator commission.','card-campaigns.php?review=1',false,$db);
        return $c;
    });
}
function az_card_campaign_sale_id(string $id,bool $member): string{return substr(hash('sha256','card-campaign:'.$id.':'.($member?'member':'public')),0,32);}
function az_card_campaign_sync_sales(PDO $db,array $c,array $items,int $actor): void
{
    foreach([false,true] as $member){
        $bps=(int)$c[$member?'member_discount':'public_discount'];
        $id=az_card_campaign_sale_id($c['id'],$member);
        $q=$db->prepare('SELECT id FROM shop_sale_campaigns WHERE id=? AND card_campaign_id=?');$q->execute([$id,$c['id']]);$exists=(bool)$q->fetchColumn();
        // Club-only offers are never activated as general-public discounts.
        $tierOnly=$member||$c['access_mode']==='club';
        $start=$tierOnly?(int)$c['starts_epoch']:(int)$c['public_epoch'];
        $state=$c['state']==='approved'&&$bps>0?'published':'paused';
        if(!$exists&&($bps===0||$c['state']!=='approved'))continue;
        if($state==='published'){
            $q=$db->prepare("SELECT COUNT(*) FROM shop_sale_campaigns WHERE state='published' AND id<>?");$q->execute([$id]);
            if((int)$q->fetchColumn()>=50)throw new AzHttpError(409,'Pause or end an older Shop promotion before approving this campaign.','promotion_limit');
        }
        $title=mb_safe_trim($c['title'].($member?' · Club':''),120);
        if($exists)$db->prepare('UPDATE shop_sale_campaigns SET title=?,value_amount=?,state=?,starts_epoch=?,ends_epoch=?,revision=revision+1,updated_at=? WHERE id=?')
            ->execute([$title,$bps,$state,$start,$c['ends_epoch'],az_now(),$id]);
        else {
            $db->prepare("INSERT INTO shop_sale_campaigns(id,title,description,kind,value_amount,scope,state,starts_epoch,ends_epoch,allow_coupon,show_banner,show_feed,created_by,published_at,created_at,updated_at,card_campaign_id,card_tier_only) VALUES(?,?,'','percent',?,'products',?,?,?,0,0,0,?,?,?,?,?,?)")
                ->execute([$id,$title,$bps,$state,$start,$c['ends_epoch'],$actor,gmdate('Y-m-d\TH:i:s\Z',$start),az_now(),az_now(),$c['id'],$tierOnly?1:0]);
            $q=$db->prepare('INSERT INTO shop_sale_products(campaign_id,product_id) VALUES(?,?)');foreach($items as $i)$q->execute([$id,$i['product_id']]);
        }
    }
}
function az_card_campaign_queue_print(PDO $db,array $c,array $i,array $p): void
{
    if((int)$i['batch_quantity']<1||$i['print_job_id'])return;
    $e=$p['edition'];$images=json_decode($e['images'],true,16,JSON_THROW_ON_ERROR);
    foreach(['outside','inside'] as $side)az_print_sheet_file(az_creative_asset($images[$side],(int)$c['owner_id']));
    $id=az_id();$purpose=$c['kind']==='presale'?'pre_sale':'promotion';
    $hash=hash('sha256',json_encode([$c['id'],$i['edition_id'],$i['batch_quantity'],$purpose,$images],JSON_THROW_ON_ERROR));
    $db->prepare("INSERT INTO creative_print_jobs(id,owner_id,card_id,card_revision,title,print_size,purpose,quantity,print_method,print_state,outside_asset,inside_asset,request_hash,created_at) VALUES(?,?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
        ->execute([$id,$c['owner_id'],$e['card_id'],$e['card_revision'],$e['title'],$e['print_size'],$purpose,$i['batch_quantity'],$e['print_method'],$images['outside'],$images['inside'],$hash,az_now()]);
    $db->prepare('UPDATE creative_card_campaign_items SET print_job_id=? WHERE campaign_id=? AND product_id=?')->execute([$id,$c['id'],$i['product_id']]);
}
function az_card_campaign_queue_reward(PDO $db,array $c,array $i): void
{
    if(!(int)$i['free_reward']||$i['reward_id'])return;
    $q=$db->prepare('SELECT * FROM creative_digital_rewards WHERE tier_id=? AND edition_id=?');$q->execute([$c['tier_id'],$i['edition_id']]);$existing=$q->fetch();
    if($existing){
        // A previously granted reward retains its own original lifecycle.
        if($c['kind']==='monthly'||!(int)$existing['active']||$existing['card_campaign_id']!==null)az_card_campaign_changed('Choose a new collectible edition or reactivate the existing independent reward first.');
        $id=$existing['id'];
    }else{
        $id=az_id();
        $db->prepare('INSERT INTO creative_digital_rewards(id,creator_id,tier_id,edition_id,created_at,card_campaign_id) VALUES(?,?,?,?,?,?)')
            ->execute([$id,$c['owner_id'],$c['tier_id'],$i['edition_id'],az_now(),$c['id']]);
    }
    $db->prepare('UPDATE creative_card_campaign_items SET reward_id=? WHERE campaign_id=? AND product_id=?')->execute([$id,$c['id'],$i['product_id']]);
}
function az_card_campaign_review(array $actor,array $body): array
{
    az_shop_admin($actor);$db=az_card_campaign_db();$id=az_creative_project_id($body['id']??null);
    $revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Campaign revision');
    $decision=az_enum($body['decision']??'',['approve','decline'],'Campaign review');
    $note=az_creative_library_text($body['note']??'',1000,'review feedback',$decision==='decline');
    $bps=az_integer($body['commissionBps']??0,0,10000,'Creator commission basis points');
    if($decision==='approve'&&!az_bool($body['confirmApproval']??false,'Confirm campaign approval'))throw new AzHttpError(400,'Confirm the reviewed campaign terms.','confirmation_required');
    return az_card_campaign_write($db,function()use($db,$actor,$id,$revision,$decision,$note,$bps):array{
        $c=az_card_campaign_row($db,$id);$owner=(int)$c['owner_id'];az_creative_library_owner_lock($db,$owner);
        $creator=az_card_campaign_author(az_account_user($owner)??[]);
        if($c['state']!=='pending'||(int)$c['revision']!==$revision)az_card_campaign_changed();
        $items=az_card_campaign_items($db,$id);
        if($decision==='approve'){
            if((int)$c['ends_epoch']<=time()||!$items||($c['tier_id']&&!az_card_campaign_tier($db,$owner,$c['tier_id'])))az_card_campaign_changed('Campaign dates or Club tier are no longer available.');
            if($bps&&!az_has_role($creator,'model'))throw new AzHttpError(400,'Creator commission settlements require an active model account.','campaign_commission');
            if($c['kind']==='giveaway'&&$bps)throw new AzHttpError(400,'Giveaway print jobs do not earn sales commissions.','campaign_commission');
            foreach($items as $i){
                $p=az_card_campaign_product($db,$i['product_id']);
                if(!$p||$p['card_owner']!==$owner||$p['edition_id']!==$i['edition_id']||(int)$p['revision']!==(int)$i['product_revision']||
                    !az_digital_retail_enabled($p['id'])||(!empty($p['card_campaign_id'])&&$p['card_campaign_id']!==$id))
                    az_card_campaign_changed('A selected listing changed or belongs to another campaign. Request an updated draft or end the earlier campaign.');
                if($c['kind']!=='giveaway'){
                    $q=$db->prepare("SELECT 1 FROM commerce_checkout_attempts WHERE product_id=? AND state IN ('creating','open') LIMIT 1");$q->execute([$p['id']]);
                    if($q->fetchColumn())az_card_campaign_changed('Wait for existing open checkouts to finish or expire before launching.');
                    $q=$db->prepare("SELECT 1 FROM commerce_orders WHERE product_id=? AND state='recorded' LIMIT 1");$q->execute([$p['id']]);
                    if($q->fetchColumn())az_card_campaign_changed('Reconcile existing unpaid or externally recorded orders before launching.');
                    if($p['format']==='print'){
                        $stock=az_fulfillment_row($p['id']);
                        if($i['quantity_cap']!==null&&($stock['stock_mode']!=='tracked'||(int)$stock['on_hand']-(int)$stock['reserved']<(int)$i['quantity_cap']))
                            az_card_campaign_changed('Record enough unreserved tracked print inventory (or pre-sale capacity) before approving the edition limit.');
                        if(az_local_options($p['id'])['available'])az_card_campaign_changed('Disable cash checkout for this campaign product; campaigns use verified online checkout.');
                    }
                    $q=$db->prepare("UPDATE commerce_products SET card_campaign_id=?,revision=revision+1,updated_at=? WHERE id=? AND revision=? AND (card_campaign_id IS NULL OR card_campaign_id=?) AND state='active'");
                    $q->execute([$id,az_now(),$p['id'],$p['revision'],$id]);if($q->rowCount()!==1)az_card_campaign_changed();
                }
                if((int)$i['batch_quantity'])az_card_campaign_queue_print($db,$c,$i,$p);
                if((int)$i['free_reward'])az_card_campaign_queue_reward($db,$c,$i);
            }
        }
        $state=$decision==='approve'?'approved':'declined';
        $db->prepare('UPDATE creative_card_campaigns SET state=?,commission_bps=?,review_note=?,reviewer_id=?,revision=revision+1,updated_at=? WHERE id=? AND revision=?')
            ->execute([$state,$decision==='approve'?$bps:0,$note,$actor['id'],az_now(),$id,$revision]);
        $c=az_card_campaign_row($db,$id);
        if($decision==='approve'&&$c['kind']!=='giveaway')az_card_campaign_sync_sales($db,$c,$items,(int)$actor['id']);
        az_card_campaign_audit($db,$c,(int)$actor['id'],$state,'Creator commission bps: '.$c['commission_bps']);
        az_commerce_queue('card-campaign-result:'.$id.':'.$c['revision'],(int)$actor['id'],$owner,'card_campaign_review','Card campaign review completed',$c['title'].' · '.($state==='approved'?'Approved.':'Changes requested.'),'card-campaigns.php?id='.$id,true,$db);
        return $c;
    });
}
function az_card_campaign_action(array $actor,array $body): void
{
    $actor=az_card_campaign_author($actor);$db=az_card_campaign_db();$id=az_creative_project_id($body['id']??null);
    $rev=az_integer($body['revision']??0,1,PHP_INT_MAX,'Campaign revision');
    $action=az_enum($body['decision']??'',['withdraw','pause','resume','end','release'],'Campaign action');
    az_card_campaign_write($db,function()use($db,$actor,$id,$rev,$action,$body):void{
        $c=az_card_campaign_row($db,$id);$admin=az_has_role($actor,'admin');
        if((int)$c['owner_id']!==(int)$actor['id']&&!$admin)az_card_campaign_missing();
        az_creative_library_owner_lock($db,(int)$c['owner_id']);
        if((int)$c['revision']!==$rev)az_card_campaign_changed();
        $state=match($action){'withdraw'=>'draft','pause'=>'paused','resume'=>'approved','end','release'=>'ended'};
        $valid=match($action){
            'withdraw'=>$c['state']==='pending',
            'pause'=>$c['state']==='approved',
            'resume'=>$admin&&$c['state']==='paused'&&(int)$c['ends_epoch']>time(),
            'end'=>in_array($c['state'],['draft','declined','pending','approved','paused'],true),
            'release'=>$admin&&$c['state']==='ended'&&az_card_campaign_restricted($c)&&az_bool($body['confirmRelease']??false,'Confirm release'),
        };
        if(!$valid)az_card_campaign_changed('This campaign cannot make that transition.');
        $items=az_card_campaign_items($db,$id);
        if($action==='resume'&&$c['kind']!=='giveaway')foreach($items as $i)if(!az_card_campaign_matching($db,$i,$c))az_card_campaign_changed('A listing has changed. End this campaign and create a new reviewed campaign.');
        if($action==='end'&&!az_card_campaign_restricted($c))
            $db->prepare('UPDATE commerce_products SET card_campaign_id=NULL,revision=revision+1,updated_at=? WHERE card_campaign_id=?')->execute([az_now(),$id]);
        // Ended limited/Club editions retain their closed purchase gate and
        // public preview. Staff may explicitly return them to unpublished draft.
        if($action==='release')
            $db->prepare("UPDATE commerce_products SET state='draft',card_campaign_id=NULL,revision=revision+1,updated_at=? WHERE card_campaign_id=?")->execute([az_now(),$id]);
        $db->prepare('UPDATE creative_card_campaigns SET state=?,revision=revision+1,updated_at=? WHERE id=? AND revision=?')->execute([$state,az_now(),$id,$rev]);
        $c=az_card_campaign_row($db,$id);
        if($c['kind']!=='giveaway'&&in_array($action,['pause','resume','end'],true))az_card_campaign_sync_sales($db,$c,$items,(int)$actor['id']);
        az_card_campaign_audit($db,$c,(int)$actor['id'],$action);
    });
}

/** Campaigns never hide public artwork; they control purchase eligibility. */
function az_card_campaign_remaining(PDO $db,array $item,string $mode): ?int
{
    if($item['quantity_cap']===null)return null;
    $q=$db->prepare("SELECT COALESCE(SUM(quantity),0) FROM commerce_checkout_attempts WHERE card_campaign_id=? AND product_id=? AND mode=? AND state IN ('creating','open','paid')");
    $q->execute([$item['campaign_id'],$item['product_id'],$mode]);
    // Paid units permanently count toward the edition, even after refunds.
    return max(0,(int)$item['quantity_cap']-(int)$q->fetchColumn());
}
function az_card_campaign_info(PDO $db,string $product,?array $viewer,string $mode,int $now,?string $knownMarker=null): array
{
    $regular=['allowed'=>true,'campaign'=>null,'item'=>null,'remaining'=>null,'message'=>'','onlineOnly'=>false];
    if(!az_card_campaign_has($db,'commerce_products','card_campaign_id'))return $regular;
    if($knownMarker!==null)$id=$knownMarker;else{$q=$db->prepare('SELECT card_campaign_id FROM commerce_products WHERE id=?');$q->execute([$product]);$id=$q->fetchColumn();}
    if(!$id)return $regular;
    $blocked=['allowed'=>false,'campaign'=>null,'item'=>null,'remaining'=>null,'message'=>'This card launch is temporarily unavailable.','onlineOnly'=>true];
    if(!az_card_campaign_ready($db))return $blocked;
    try{$c=az_card_campaign_row($db,$id);}catch(AzHttpError $e){if($e->status===404)return $blocked;throw $e;}
    $q=$db->prepare('SELECT * FROM creative_card_campaign_items WHERE campaign_id=? AND product_id=?');$q->execute([$id,$product]);$item=$q->fetch();
    if(!$item)return $blocked;
    $restricted=az_card_campaign_restricted($c);
    $audience=az_card_campaign_audience($db,$c,$viewer,$mode,$now);
    if(!$audience){
        if(!$restricted)return array_replace($regular,['onlineOnly'=>true]);
        $msg=match(true){
            $c['state']!=='approved'=>'This card launch is paused or unavailable.',
            $now<(int)$c['starts_epoch']=>'This card has not launched yet.',
            $now>=(int)$c['ends_epoch']=>'This card purchase window has ended.',
            $c['access_mode']==='early'||$c['access_mode']==='club'=>'Available to eligible Club members during this purchase window.',
            default=>'This card launch is unavailable.',
        };
        return array_replace($blocked,['message'=>$msg,'campaign'=>az_card_campaign_visible($c,$viewer)?$c:null,'item'=>az_card_campaign_visible($c,$viewer)?$item:null]);
    }
    if(!az_card_campaign_matching($db,$item,$c))return $blocked;
    $remaining=az_card_campaign_remaining($db,$item,$mode);
    return ['allowed'=>$remaining===null||$remaining>0,'campaign'=>$c,'item'=>$item,'remaining'=>$remaining,
        'message'=>$remaining===0?'This limited edition is sold out.':'','onlineOnly'=>true];
}
function az_card_campaign_public_product(array $p): array
{
    $db=az_db();if(!az_card_campaign_has($db,'commerce_products','card_campaign_id'))return $p;
    try{
        $q=$db->prepare('SELECT card_campaign_id FROM commerce_products WHERE id=?');$q->execute([$p['id']]);$marker=$q->fetchColumn();
        if(!$marker)return $p;
        $info=az_card_campaign_info($db,$p['id'],az_card_campaign_viewer(),az_stripe_config()['mode'],az_sale_now(),$marker);
    }
    catch(Throwable $e){az_log_exception($e);$info=['allowed'=>false,'campaign'=>null,'item'=>null,'remaining'=>null,'message'=>'Card launch availability could not be verified.','onlineOnly'=>true];}
    if(!$info['onlineOnly'])return $p;
    $c=$info['campaign'];$i=$info['item'];
    $p['localEnabled']=false;
    $p['cardCampaign']=['id'=>$c['id']??null,'available'=>$info['allowed'],'message'=>$info['message'],
        'title'=>$c&&az_card_campaign_visible($c,az_card_campaign_viewer())?$c['title']:null,
        'kind'=>$c['kind']??null,'dispatchDate'=>$c['dispatch_date']??null,
        'quantityCap'=>$i['quantity_cap']??null,'remaining'=>$info['remaining'],'creatorId'=>$c['owner_id']??null,
        'mode'=>az_stripe_config()['mode']];
    if($info['remaining']!==null){
        $stock=$p['fulfillment']['available']??null;
        $p['fulfillment']['available']=$stock===null?$info['remaining']:min((int)$stock,$info['remaining']);
        $p['fulfillment']['inStock']=$p['fulfillment']['inStock']&&$p['fulfillment']['available']>0;
    }
    if(!$info['allowed']){$p['stripeReady']=false;$p['fulfillment']['inStock']=false;}
    return $p;
}
function az_card_campaign_filter_sale(PDO $db,array $sale,int $now): ?array
{
    if(empty($sale['card_campaign_id']))return $sale;
    if(!az_card_campaign_ready($db))return null;
    try{$c=az_card_campaign_row($db,$sale['card_campaign_id']);}catch(AzHttpError $e){if($e->status===404)return null;throw $e;}
    $viewer=az_card_campaign_viewer();$mode=az_stripe_config()['mode'];
    if(!az_card_campaign_audience($db,$c,$viewer,$mode,$now)||((int)$sale['card_tier_only']&&!az_card_campaign_member($db,$c,$viewer,$mode)))return null;
    $valid=[];
    foreach(az_card_campaign_items($db,$c['id']) as $i)
        if(isset($sale['products'][$i['product_id']])&&az_card_campaign_matching($db,$i,$c))$valid[$i['product_id']]=true;
    if(!$valid)return null;
    $sale['products']=$valid;return $sale;
}
function az_card_campaign_is_managed_sale(array $sale): bool{return !empty($sale['card_campaign_id']);}
function az_card_campaign_checkout_terms(PDO $db,array $product,int $unit,int $qty,array $buyer,string $mode,string $channel,?string $promotion,string $variantId=''): array
{
    $terms=['id'=>null,'revision'=>null,'source'=>null,'commissionOwner'=>null,'commissionBps'=>null];
    if(!array_key_exists('card_campaign_id',$product)&&!az_card_campaign_has($db,'commerce_products','card_campaign_id'))return $terms;
    // The caller holds the normal checkout lock and transaction. Read current
    // product state rather than accepting a stale page or cart price.
    $current=$db->prepare('SELECT * FROM commerce_products WHERE id=?'.($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $current->execute([$product['id']]);$p=$current->fetch();
    if(!$p)return $terms;
    if(!empty($p['card_campaign_id'])){
        if(!az_card_campaign_ready($db))throw new AzHttpError(503,'Card launch checkout is temporarily unavailable.','campaign_pending');
        $info=az_card_campaign_info($db,$p['id'],$buyer,$mode,time());
        if(!$info['allowed'])throw new AzHttpError(409,$info['message'],'campaign_purchase_unavailable');
        if($info['remaining']!==null&&$qty>$info['remaining'])throw new AzHttpError(409,'Only '.$info['remaining'].' copies remain in this limited edition.','campaign_limit');
        if($p['state']!=='active'||(int)$p['revision']!==(int)$product['revision'])az_card_campaign_changed('Review the latest card listing and price before checkout.');
        // Reprice through the native engine at transaction time, even
        // when an ordinary public campaign just ended. Preserve the actual
        // winning sale and coupon terms, not an old page's discount.
        $base=(int)$p['price_cents'];
        if($variantId!==''){
            $variant=az_variant_row($variantId);
            if($variant['product_id']!==$p['id']||!(int)$variant['active'])az_card_campaign_changed();
            if($variant['price_cents']!==null)$base=(int)$variant['price_cents'];
        }
        $GLOBALS['az_sale_generation']=($GLOBALS['az_sale_generation']??0)+1;
        $ctx=az_sale_context($p['id']);$ctx['campaigns']=az_sale_active(time());
        $fresh=az_sale_price($p['id'],$base,$p['checkout_mode'],$ctx);
        if($fresh['unitCents']!==$unit)az_card_campaign_changed('Your card campaign price changed. Review the latest price.');
        $terms['freshPrice']=$fresh;
        if($c=$info['campaign']){
            $terms['id']=$c['id'];$terms['revision']=(int)$c['revision'];
            // A single order has one beneficiary. A reviewed affiliate
            // attribution takes priority; no double commission is created.
            if($promotion===null&&(int)$c['commission_bps']>0&&az_has_role(az_account_user((int)$c['owner_id'])??[],'model')){
                $terms['commissionOwner']=(int)$c['owner_id'];$terms['commissionBps']=(int)$c['commission_bps'];
            }
        }
    }
    $ref=$_SESSION['az_card_campaign_referrals'][$p['id']]??null;
    if($channel==='live'||$channel==='video')$terms['source']=$channel;
    elseif(is_array($ref)&&($ref['expires']??0)>=time()&&($ref['viewer']??0)===(int)$buyer['id']&&
        in_array($ref['source']??'', ['campaign','profile','club','feed','shop'],true)&&($ref['campaign']??null)===$terms['id']&&
        ($ref['campaignRevision']??null)===$terms['revision'])$terms['source']=$ref['source'];
    elseif($terms['id'])$terms['source']='shop';
    return $terms;
}
function az_card_campaign_pin_attempt(PDO $db,string $attempt,array $terms): void
{
    if(!isset($terms['id'])&&!isset($terms['source'])&&!isset($terms['commissionOwner']))return;
    if(!az_card_campaign_has($db,'commerce_checkout_attempts','card_campaign_id'))throw new AzHttpError(503,'Card checkout attribution is temporarily unavailable.','campaign_pending');
    $db->prepare('UPDATE commerce_checkout_attempts SET card_campaign_id=?,card_campaign_revision=?,card_campaign_source=?,card_commission_owner_id=? WHERE id=?')
        ->execute([$terms['id'],$terms['revision'],$terms['source'],$terms['commissionOwner'],$attempt]);
}
function az_card_campaign_pin_paid(PDO $db,string $order,array $attempt): void
{
    $owner=$attempt['card_commission_owner_id']??null;
    if(!$owner||$attempt['mode']!=='live'||$attempt['promotion_id']!==null)return;
    if(!az_card_campaign_has($db,'commerce_orders','card_commission_owner_id'))throw new AzHttpError(503,'Creator settlement attribution must be restored before reconciliation.','campaign_pending');
    $db->prepare('UPDATE commerce_orders SET card_commission_owner_id=? WHERE id=?')->execute([$owner,$order]);
}
function az_card_campaign_assert_non_stripe(PDO $db,string $product): void
{
    // Lock the listing in the caller's transaction before any manual/cash
    // order is created. The same product row is updated by campaign approval.
    $q=$db->prepare('SELECT * FROM commerce_products WHERE id=?'.($db->inTransaction()&&$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute([$product]);
    if(!empty(($q->fetch()?:[])['card_campaign_id']))throw new AzHttpError(409,'This card is assigned to an online campaign. Use its verified Stripe checkout.','campaign_online_only');
}
function az_card_campaign_claim_open(PDO $db,array $reward,?array $viewer): bool
{
    if(empty($reward['card_campaign_id']))return true;
    if(!az_card_campaign_ready($db))return false;
    try{$c=az_card_campaign_row($db,$reward['card_campaign_id']);}catch(AzHttpError $e){if($e->status===404)return false;throw $e;}
    if(!az_card_campaign_live($c,time())||!az_card_campaign_visible($c,$viewer))return false;
    $q=$db->prepare('SELECT * FROM creative_card_campaign_items WHERE campaign_id=? AND reward_id=? AND edition_id=?');
    $q->execute([$c['id'],$reward['id'],$reward['edition_id']]);
    $i=$q->fetch();
    return $i&&az_card_campaign_matching($db,$i,$c)!==null;
}
function az_card_campaign_public_rows(?int $owner,?array $viewer,bool $teasers=false,int $limit=24): array
{
    $db=az_db();if(!az_card_campaign_ready($db))return [];
    try{
        $now=az_sale_now();$args=[$now];$sql="SELECT * FROM creative_card_campaigns WHERE state='approved' AND ends_epoch>?";
        if($owner!==null){$sql.=' AND owner_id=?';$args[]=$owner;}
        $sql.=' ORDER BY starts_epoch DESC,id LIMIT 250';
        $q=$db->prepare($sql);$q->execute($args);$rows=[];
        $mode=az_stripe_config()['mode'];
        foreach($q->fetchAll() as $c){
            if(!az_card_campaign_visible($c,$viewer))continue;
            $available=az_card_campaign_audience($db,$c,$viewer,$mode,$now);
            if(!$available&&!$teasers)continue;
            // Do not advertise a campaign when every approved listing changed.
            $matches=false;
            foreach(az_card_campaign_items($db,$c['id']) as $i){
                if($c['kind']==='giveaway'){
                    $p=az_card_campaign_product($db,$i['product_id']);
                    $matches=$p&&$p['card_owner']===(int)$c['owner_id']&&$p['edition_id']===$i['edition_id']&&az_digital_retail_enabled($p['id']);
                }else $matches=az_card_campaign_matching($db,$i,$c)!==null;
                if($matches)break;
            }
            if(!$matches)continue;
            $rows[]=$c+['available'=>$available];
            if(count($rows)>=$limit)break;
        }
        return $rows;
    }catch(Throwable $e){az_log_exception($e);return [];}
}
function az_card_campaign_public_row(string $id,?array $viewer): array
{
    $db=az_db();$c=az_card_campaign_row($db,$id);
    if($c['state']!=='approved'||(int)$c['ends_epoch']<=az_sale_now()||!az_card_campaign_visible($c,$viewer))az_card_campaign_missing();
    $matching=false;
    foreach(az_card_campaign_items($db,$id) as $i){
        if($c['kind']==='giveaway'){
            $p=az_card_campaign_product($db,$i['product_id']);
            $matching=$p&&$p['edition_id']===$i['edition_id']&&$p['card_owner']===(int)$c['owner_id']&&az_digital_retail_enabled($p['id']);
        }else $matching=az_card_campaign_matching($db,$i,$c)!==null;
        if($matching)break;
    }
    if(!$matching)az_card_campaign_missing();
    return $c+['available'=>az_card_campaign_audience($db,$c,$viewer,az_stripe_config()['mode'],az_sale_now())];
}
/** A new discovery surface must not turn a private Club attachment into a
 * public profile offer. A separately published release or an expressly
 * approved campaign is independent of the private post's audience. */
function az_card_campaign_store_discoverable(PDO $db,array $p,?array $viewer): bool
{
    // Reviewed digital editions already require a current public source.
    if($p['format']==='digital')return true;
    $revision=(int)$p['edition']['card_revision'];
    $q=$db->prepare('SELECT post_id FROM creative_card_publications WHERE card_id=? AND draft_revision=?');
    $q->execute([$p['card_id'],$revision]);$release=$q->fetch();
    if($release&&$release['post_id']===null)return true;
    if(!empty($p['card_campaign_id'])&&az_card_campaign_ready($db)){
        $c=az_card_campaign_row($db,$p['card_campaign_id']);
        $q=$db->prepare('SELECT * FROM creative_card_campaign_items WHERE campaign_id=? AND product_id=?');
        $q->execute([$c['id'],$p['id']]);$item=$q->fetch();
        if($item&&az_card_campaign_matching($db,$item,$c)&&az_card_campaign_audience($db,$c,$viewer,az_stripe_config()['mode'],az_sale_now()))return true;
    }
    // If attachment metadata is unavailable, do not guess that a print is public.
    if(!az_post_cards_ready($db))return false;
    $q=$db->prepare('SELECT club_id FROM creative_post_cards WHERE card_id=? AND card_revision=? AND owner_id=? AND club_id IS NOT NULL');
    $q->execute([$p['card_id'],$revision,$p['card_owner']]);$posts=$q->fetchAll(PDO::FETCH_COLUMN);
    if(!empty($release['post_id']))$posts[]=$release['post_id'];
    if(!$posts)return true;
    if(!$viewer)return false;
    foreach(array_unique($posts) as $id){
        try{
            $post=az_creator_club_post_row($id,$viewer,$db);
            if((int)$post['creator_id']===$p['card_owner'])return true;
        }catch(AzHttpError $e){if($e->status!==404)throw $e;}
    }
    return false;
}
function az_card_campaign_store_products(PDO $db,int $owner,?int $limit=null,?array $viewer=null): array
{
    $out=[];$layout=az_shop_homepage_public();
    if(!$layout['storeEnabled'])return [];
    foreach(az_card_campaign_owner_products($db,$owner) as $id=>$p){
        try{
            if(!az_card_campaign_store_discoverable($db,$p,$viewer))continue;
            $shop=az_shop_product_available($id);
            if(($shop['creativeCard']['id']??'')===$p['edition_id']){$out[$id]=$shop;if($limit!==null&&count($out)>=$limit)break;}
        }catch(AzHttpError $e){if($e->status!==404)throw $e;}
    }
    return $out;
}
function az_card_campaign_remember_source(array $product,array $query,?array $viewer): void
{
    if(!az_card_campaign_ready(az_db())||!$viewer)return;
    $source=$query['cardFrom']??'';
    if(!is_string($source)||!in_array($source,['campaign','profile','club','feed','shop'],true))return;
    $db=az_db();$p=az_card_campaign_product($db,$product['id']);
    if(!$p)return;
    $creator=az_account_user($p['card_owner']);
    if(!$creator||!az_social_visible(az_social_row($p['card_owner']),$viewer,$creator))return;
    $info=az_card_campaign_info($db,$p['id'],$viewer,az_stripe_config()['mode'],az_sale_now());$c=$info['campaign'];
    $requested=$query['cardCampaign']??'';
    if($requested!==''&&(!$c||$requested!==$c['id']||!$info['allowed']))return;
    if(in_array($source,['campaign','club','feed'],true)&&(!$c||!$info['allowed']))return;
    $refs=$_SESSION['az_card_campaign_referrals']??[];
    if(!is_array($refs))$refs=[];
    unset($refs[$p['id']]);
    $refs[$p['id']]=['viewer'=>(int)$viewer['id'],'source'=>$source,'campaign'=>$c['id']??null,
        'campaignRevision'=>$c?(int)$c['revision']:null,'expires'=>time()+1800];
    $_SESSION['az_card_campaign_referrals']=array_slice($refs,-24,null,true);
}

/** Reporting only joins paid provider attempts and their pinned card editions.
 * Payout allocation records are the existing ledger, not estimates of cash.
 */
function az_card_campaign_sales_report(array $actor,int $owner,string $period='90',?string $campaign=null,int $page=1): array
{
    $actor=az_card_campaign_author($actor);$db=az_card_campaign_db();
    if($owner!==(int)$actor['id']&&!az_has_role($actor,'admin'))az_card_campaign_missing();
    if($campaign!==null&&(int)az_card_campaign_row($db,$campaign)['owner_id']!==$owner)az_card_campaign_missing();
    $days=az_enum($period,['30','90','365','all'],'Report period');
    $from=$days==='all'?'1970-01-01T00:00:00Z':gmdate('Y-m-d\TH:i:s\Z',time()-(int)$days*86400);
    $concat=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?"CONCAT('stripe:',a.id)":"('stripe:'||a.id)";
    $fields="o.id,o.product_id,o.quantity,o.amount_cents,o.refunded_cents,o.state,o.paid_at,a.mode,
        COALESCE(a.card_campaign_source,a.channel) AS source,a.card_campaign_id,
        CASE WHEN a.card_commission_owner_id=? OR m.model_id=? THEN o.commission_cents ELSE 0 END AS creator_commission,
        CASE WHEN a.mode='live' AND (o.card_commission_owner_id=? OR m.model_id=?) THEN COALESCE(
            (SELECT SUM(l.amount_cents) FROM commerce_payout_allocations l JOIN commerce_payout_batches b ON b.id=l.batch_id WHERE l.order_id=o.id AND b.state IN ('paid','transferred')),0) ELSE 0 END AS settled_cents,
        CASE WHEN a.mode='live' AND (o.card_commission_owner_id=? OR m.model_id=?) THEN COALESCE(
            (SELECT SUM(l.amount_cents) FROM commerce_payout_allocations l JOIN commerce_payout_batches b ON b.id=l.batch_id WHERE l.order_id=o.id AND b.state IN ('draft','approved')),0) ELSE 0 END AS reserved_cents";
    $join=" JOIN commerce_checkout_attempts a ON o.external_reference=$concat AND a.product_id=o.product_id AND a.state='paid'
        LEFT JOIN commerce_promotions m ON m.id=o.promotion_id";
    $common=" AND o.provider='stripe' AND o.paid_at>=?";
    if($campaign!==null)$common.=' AND a.card_campaign_id=?';
    $args=array_fill(0,7,$owner);$args[]=$from;if($campaign!==null)$args[]=$campaign;
    $union="SELECT $fields,e.title,'print' AS format FROM commerce_orders o JOIN creative_print_orders po ON po.order_id=o.id
        JOIN creative_print_editions e ON e.id=po.edition_id $join WHERE e.owner_id=? $common
        UNION ALL SELECT $fields,e.title,'digital' AS format FROM commerce_orders o JOIN creative_digital_deliveries d ON d.order_id=o.id AND d.source='purchase'
        JOIN creative_digital_editions e ON e.id=d.edition_id $join WHERE a.id=d.attempt_id AND e.creator_id=? $common";
    $all=[...$args,...$args];
    if($campaign===null){
        $union.=" UNION ALL SELECT o.id,o.product_id,o.quantity,o.amount_cents,o.refunded_cents,o.state,o.paid_at,'offline' AS mode,
            CASE WHEN o.provider='cash' THEN 'cash' ELSE 'recorded' END AS source,NULL AS card_campaign_id,
            CASE WHEN m.model_id=? THEN o.commission_cents ELSE 0 END AS creator_commission,
            CASE WHEN m.model_id=? THEN COALESCE((SELECT SUM(l.amount_cents) FROM commerce_payout_allocations l JOIN commerce_payout_batches b ON b.id=l.batch_id WHERE l.order_id=o.id AND b.state IN ('paid','transferred')),0) ELSE 0 END AS settled_cents,
            CASE WHEN m.model_id=? THEN COALESCE((SELECT SUM(l.amount_cents) FROM commerce_payout_allocations l JOIN commerce_payout_batches b ON b.id=l.batch_id WHERE l.order_id=o.id AND b.state IN ('draft','approved')),0) ELSE 0 END AS reserved_cents,
            e.title,'print' AS format FROM commerce_orders o JOIN creative_print_orders po ON po.order_id=o.id
            JOIN creative_print_editions e ON e.id=po.edition_id LEFT JOIN commerce_promotions m ON m.id=o.promotion_id
            LEFT JOIN commerce_local_orders lo ON lo.order_id=o.id
            WHERE e.owner_id=? AND o.provider<>'stripe' AND o.paid_at>=?
            AND (o.provider<>'cash' OR lo.payment_status='collected')";
        array_push($all,$owner,$owner,$owner,$owner,$from);
    }
    $sql=' FROM ('.$union.') s';
    $q=$db->prepare("SELECT mode,format,source,card_campaign_id,COUNT(*) AS orders,SUM(quantity) AS units,
        SUM(amount_cents) AS sales_cents,SUM(refunded_cents) AS refunds_cents,
        SUM(CASE WHEN state IN ('disputed','reversed','refund_review') THEN amount_cents-refunded_cents ELSE 0 END) AS held_sales_cents,
        SUM(CASE WHEN state IN ('paid','partially_refunded') THEN amount_cents-refunded_cents ELSE 0 END) AS net_cents,
        SUM(creator_commission) AS commission_cents,SUM(settled_cents) AS settled_cents,SUM(reserved_cents) AS reserved_cents".$sql.' GROUP BY mode,format,source,card_campaign_id');
    $q->execute($all);$groups=$q->fetchAll();
    $q=$db->prepare('SELECT *'.$sql.' ORDER BY paid_at DESC,id DESC LIMIT 25 OFFSET '.(($page-1)*24));$q->execute($all);$rows=$q->fetchAll();
    // Free rewards are not sales, and no recipient information is exported.
    $q=$db->prepare("SELECT d.mode,COUNT(*) AS claims FROM creative_digital_deliveries d JOIN creative_digital_editions e ON e.id=d.edition_id WHERE d.source='reward' AND e.creator_id=? AND d.created_at>=?".($campaign!==null?' AND EXISTS(SELECT 1 FROM creative_digital_rewards r WHERE r.id=d.reward_id AND r.card_campaign_id=?)':'').' GROUP BY d.mode');
    $rewardArgs=[$owner,$from];if($campaign!==null)$rewardArgs[]=$campaign;$q->execute($rewardArgs);
    return ['groups'=>$groups,'orders'=>array_slice($rows,0,24),'more'=>count($rows)>24,'claims'=>$q->fetchAll()];
}

function az_card_campaign_settlement_hold(PDO $db,array $order): ?string
{
    if(!az_card_campaign_has($db,'commerce_checkout_attempts','card_commission_owner_id')||
        !az_creative_schema_ready($db,71)||!str_starts_with($order['external_reference'],'stripe:'))
        return 'Card settlement source unavailable';
    $id=substr($order['external_reference'],7);
    $q=$db->prepare("SELECT * FROM commerce_checkout_attempts WHERE id=? AND product_id=? AND state='paid' AND mode='live' AND promotion_id IS NULL AND card_commission_owner_id=?");
    $q->execute([$id,$order['product_id'],$order['card_commission_owner_id']]);$a=$q->fetch();
    if(!$a||(int)$a['commission_bps']!==(int)$order['commission_bps'])return 'Verified live card commission source unavailable';
    $q=$db->prepare('SELECT po.print_state FROM creative_print_orders po JOIN creative_print_editions e ON e.id=po.edition_id JOIN creative_print_checkouts pc ON pc.edition_id=e.id AND pc.attempt_id=? WHERE po.order_id=? AND e.owner_id=?');
    $q->execute([$id,$order['id'],$order['card_commission_owner_id']]);$print=$q->fetchColumn();
    if($print!==false){
        if($print!=='printed')return 'Printed card fulfillment not confirmed';
        if($a['fulfillment_method']==='shipping'&&($order['shipment_status']??null)!=='delivered')return 'Shipment not confirmed delivered';
        return null;
    }
    if(!az_digital_ready($db))return 'Pinned digital delivery unavailable';
    $q=$db->prepare("SELECT 1 FROM creative_digital_deliveries d JOIN creative_digital_editions e ON e.id=d.edition_id WHERE d.attempt_id=? AND d.order_id=? AND d.source='purchase' AND d.mode='live' AND e.creator_id=?");
    $q->execute([$id,$order['id'],$order['card_commission_owner_id']]);
    return $q->fetchColumn()?null:'Pinned card delivery unavailable';
}

function az_card_campaign_attempt_snapshot(string $attempt): ?array
{
    $db=az_db();if(!az_valid_id($attempt)||!az_card_campaign_ready($db))return null;
    try{
        $q=$db->prepare('SELECT c.title,c.kind,c.dispatch_date,a.card_campaign_revision FROM commerce_checkout_attempts a JOIN creative_card_campaigns c ON c.id=a.card_campaign_id WHERE a.id=?');
        $q->execute([$attempt]);return $q->fetch()?:null;
    }catch(Throwable $e){az_log_exception($e);return null;}
}
