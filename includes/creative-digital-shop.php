<?php
declare(strict_types=1);

/**
 * Digital greetings are a distinct, non-physical product type. Edition snapshots
 * survive ordinary listing changes; their artwork is never resolved from a
 * mutable editor project after payment. Optional DDL must not block storefronts
 * on shared hosts which have not yet enabled the feature.
 */
const AZ_DIGITAL_TABLES = [
    'creative_digital_editions', 'creative_digital_products', 'creative_digital_assets',
    'creative_digital_rewards', 'creative_digital_deliveries',
];
function az_digital_ready(PDO $db): bool
{
    if (az_schema_version($db)<73||!az_creative_schema_ready($db)||!az_creative_tables_ready($db,AZ_DIGITAL_TABLES)) return false;
    try {
        // If a host lost the reference table and it was recreated, do not
        // serve or collect editions until references have been reconstructed.
        return !$db->query("SELECT 1 FROM creative_digital_editions e WHERE e.state IN ('pending','approved','revoked')
            AND NOT EXISTS(SELECT 1 FROM creative_digital_assets a WHERE a.edition_id=e.id) LIMIT 1")->fetchColumn();
    } catch(PDOException $e) { az_log_exception($e); return false; }
}
function az_digital_db(): PDO
{
    $db = az_creative_db();
    if (az_digital_ready($db)) return $db;
    if ($db->inTransaction() || az_schema_version($db) < 73) throw new AzHttpError(503, 'Digital cards are temporarily unavailable.', 'digital_pending');
    $lock = null;
    try {
        az_prepare_storage();
        $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Digital card upgrade unavailable.');
        if (az_digital_ready($db)) return $db;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creative_digital_editions (
            id CHAR(32) PRIMARY KEY,card_id CHAR(32) NOT NULL,creator_id $uid NOT NULL,
            source_version CHAR(32) NOT NULL,card_revision INTEGER NOT NULL,title VARCHAR(160) NOT NULL,
            description $text NOT NULL,price_cents BIGINT NOT NULL,rights_confirmed INTEGER NOT NULL,snapshot $text NOT NULL,password_hash VARCHAR(255) NULL,
            state VARCHAR(16) NOT NULL,review_note $text NOT NULL,reviewer_id $uid NULL,
            revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(creator_id) REFERENCES users(id),FOREIGN KEY(reviewer_id) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_digital_products (
            product_id CHAR(32) PRIMARY KEY,card_id CHAR(32) NOT NULL UNIQUE,edition_id CHAR(32) NOT NULL UNIQUE,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id),FOREIGN KEY(edition_id) REFERENCES creative_digital_editions(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_digital_assets (
            edition_id CHAR(32) NOT NULL,asset_id CHAR(32) NOT NULL,PRIMARY KEY(edition_id,asset_id),
            FOREIGN KEY(edition_id) REFERENCES creative_digital_editions(id) ON DELETE CASCADE,
            FOREIGN KEY(asset_id) REFERENCES creative_assets(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_digital_rewards (
            id CHAR(32) PRIMARY KEY,creator_id $uid NOT NULL,tier_id CHAR(32) NOT NULL,edition_id CHAR(32) NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,
            UNIQUE(tier_id,edition_id),FOREIGN KEY(creator_id) REFERENCES users(id),
            FOREIGN KEY(tier_id) REFERENCES creator_club_tiers(id),FOREIGN KEY(edition_id) REFERENCES creative_digital_editions(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_digital_deliveries (
            id CHAR(32) PRIMARY KEY,owner_id $uid NOT NULL,edition_id CHAR(32) NOT NULL,
            source VARCHAR(12) NOT NULL,attempt_id CHAR(32) NULL UNIQUE,order_id CHAR(32) NULL UNIQUE,
            reward_id CHAR(32) NULL,mode VARCHAR(8) NOT NULL,share_token CHAR(32) NULL UNIQUE,
            recipient VARCHAR(80) NOT NULL,sender VARCHAR(80) NOT NULL,message $text NOT NULL,animation VARCHAR(8) NOT NULL,
            request_hash CHAR(64) NOT NULL,revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            UNIQUE(reward_id,owner_id,mode),FOREIGN KEY(owner_id) REFERENCES users(id),
            FOREIGN KEY(edition_id) REFERENCES creative_digital_editions(id),FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id),
            FOREIGN KEY(order_id) REFERENCES commerce_orders(id),FOREIGN KEY(reward_id) REFERENCES creative_digital_rewards(id))$suffix");
        if ($mysql) $db->beginTransaction();
        az_digital_restore_references($db);
        if (!$mysql) {
            $db->exec('CREATE INDEX IF NOT EXISTS digital_editions_creator ON creative_digital_editions(creator_id,created_at)');
            $db->exec('CREATE INDEX IF NOT EXISTS digital_assets_lookup ON creative_digital_assets(asset_id)');
            $db->exec('CREATE INDEX IF NOT EXISTS digital_deliveries_owner ON creative_digital_deliveries(owner_id,created_at)');
        }
        $db->commit();
        if (!az_digital_ready($db)) throw new RuntimeException('Digital card tables are incomplete.');
        return $db;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        az_log_exception($error);
        throw new AzHttpError(503, 'Digital cards are temporarily unavailable. The rest of the Shop is unchanged.', 'digital_pending');
    } finally {
        if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
    }
}
function az_digital_restore_references(PDO $db): void
{
    $q=$db->query("SELECT e.id,e.creator_id,e.snapshot FROM creative_digital_editions e WHERE e.state IN ('pending','approved','revoked')
        AND NOT EXISTS(SELECT 1 FROM creative_digital_assets a WHERE a.edition_id=e.id)");
    $insert=$db->prepare('INSERT INTO creative_digital_assets(edition_id,asset_id) VALUES(?,?)');
    foreach($q->fetchAll() as $e){
        $snapshot=json_decode($e['snapshot'],true,32,JSON_THROW_ON_ERROR);
        $files=array_values($snapshot['faces']);
        foreach($snapshot['clips'] as $clip)if($clip['kind']==='upload')$files[]=$clip['asset'];
        foreach(array_unique($files) as $id){
            az_creative_asset($id,(int)$e['creator_id']);
            $insert->execute([$e['id'],$id]);
        }
    }
}

function az_digital_missing(): never
{
    throw new AzHttpError(404, 'This digital card is unavailable.', 'digital_missing');
}
function az_digital_changed(): never
{
    throw new AzHttpError(409, 'This digital card edition changed or is no longer available. Return to the product page.', 'digital_edition_changed');
}

/** Shared edition joins for pagination and current (locking) checkout reads. */
function az_digital_catalog_joins(): string
{
    return "creative_digital_products dp
        JOIN creative_digital_editions de ON de.id=dp.edition_id AND de.card_id=dp.card_id AND de.state='approved' AND de.rights_confirmed=1
        JOIN creative_card_publications cp ON cp.card_id=de.card_id AND cp.post_id IS NULL
            AND cp.version_id=de.source_version AND cp.draft_revision=de.card_revision
        JOIN creative_projects pr ON pr.id=cp.card_id AND pr.owner_id=de.creator_id
        JOIN users du ON du.id=de.creator_id AND du.status='active'";
}
/** This predicate assumes the caller's commerce_products alias is p. */
function az_digital_catalog_sql(PDO $db): string
{
    if (!az_digital_ready($db)) return '1=0';
    return "EXISTS(SELECT 1 FROM ".az_digital_catalog_joins()."
        WHERE dp.product_id=p.id AND EXISTS(SELECT 1 FROM user_roles dr WHERE dr.user_id=du.id
            AND dr.role IN ('model','professional','editor','admin')))";
}
function az_digital_product_edition(PDO $db, string $productId, bool $locking = false): ?array
{
    if (!az_valid_id($productId) || !az_digital_ready($db)) return null;
    $current = $locking && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    // Join directly rather than use a nested non-locking snapshot in the checkout transaction.
    $q = $db->prepare("SELECT de.*,p.revision AS product_revision,p.price_cents AS product_price,dp.product_id
        FROM ".az_digital_catalog_joins()." JOIN commerce_products p ON p.id=dp.product_id
        JOIN user_roles dr ON dr.user_id=du.id AND dr.role IN ('model','professional','editor','admin')
        WHERE p.id=? AND p.state='active' AND p.checkout_mode='digital_card' LIMIT 1".$current);
    $q->execute([$productId]);
    return $q->fetch() ?: null;
}
function az_digital_edition(PDO $db, string $id): array
{
    $q = $db->prepare('SELECT * FROM creative_digital_editions WHERE id=?');
    $q->execute([az_creative_project_id($id)]);
    return $q->fetch() ?: az_digital_missing();
}
function az_digital_content(array $edition, string $identity): array
{
    return [
        'card_id'=>$identity, 'version_id'=>$edition['id'], 'owner_id'=>(int)$edition['creator_id'],
        'name'=>$edition['title'], 'password_hash'=>$edition['password_hash'], 'post_id'=>null,
        'content'=>json_decode($edition['snapshot'], true, 32, JSON_THROW_ON_ERROR),
    ];
}
function az_digital_require_author(array $actor): void
{
    if (!az_creative_can_author($actor)) throw new AzHttpError(403, 'A Creative Studio account is required.', 'role_required');
}
function az_digital_current_source(PDO $db, int $owner, string $cardId, string $version): array
{
    $q = $db->prepare('SELECT p.*,d.owner_id ' . az_creative_public_card_sql() . ' AND d.owner_id=? AND p.card_id=? AND p.version_id=?');
    $q->execute([$owner,$cardId,$version]);
    return $q->fetch() ?: az_digital_changed();
}
function az_digital_submit(array $actor, array $body): array
{
    az_digital_require_author($actor);
    $db = az_digital_db(); $owner = (int)$actor['id'];
    $cardId = az_creative_project_id($body['card'] ?? null);
    $version = az_creative_project_id($body['version'] ?? null);
    $title = az_creative_library_text($body['title'] ?? '',160,'a listing title',true);
    $description = az_creative_library_text($body['description'] ?? '',2000,'a listing description');
    $price = az_integer($body['priceCents'] ?? 0,50,1000000,'Digital card price in cents');
    if (!az_bool($body['rights'] ?? false,'Digital distribution rights')) throw new AzHttpError(400,'Confirm that this design and its included media may be sold and shared by buyers.','digital_rights_required');
    return az_creator_club_write($db, function () use ($db,$owner,$cardId,$version,$title,$description,$price): array {
        az_creative_library_owner_lock($db,$owner);
        $source = az_digital_current_source($db,$owner,$cardId,$version);
        $q=$db->prepare("SELECT 1 FROM creative_digital_editions WHERE card_id=? AND state='pending'");
        $q->execute([$cardId]);
        if ($q->fetchColumn()) throw new AzHttpError(409,'Review or withdraw your pending submission first.','digital_review_pending');
        $snapshot=json_decode($source['snapshot'],true,32,JSON_THROW_ON_ERROR);
        $files=array_values($snapshot['faces']);
        foreach ($snapshot['clips'] as $clip) if ($clip['kind']==='upload') $files[]=$clip['asset'];
        $id=az_id(); $now=az_now();
        $db->prepare("INSERT INTO creative_digital_editions(id,card_id,creator_id,source_version,card_revision,title,description,price_cents,rights_confirmed,snapshot,password_hash,state,review_note,created_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,1,?,?,'pending','',?,?)")->execute([$id,$cardId,$owner,$version,$source['draft_revision'],$title,$description,$price,$source['snapshot'],$source['password_hash'],$now,$now]);
        $ref=$db->prepare('INSERT INTO creative_digital_assets(edition_id,asset_id) VALUES(?,?)');
        foreach (array_unique($files) as $file) {
            az_creative_asset($file,$owner);
            $ref->execute([$id,$file]);
        }
        foreach(az_agent_workspace_admin_ids($db) as $admin) az_commerce_queue('digital-review:'.$id.':'.$admin,$owner,$admin,'digital_review',
            'Digital card review requested','A creator submitted a digital greeting for sale. Review the exact edition in Digital card reviews.','shop-digital-reviews.php',false,$db);
        return ['id'=>$id,'revision'=>1,'state'=>'pending'];
    });
}
function az_digital_review(array $actor, array $body): array
{
    az_shop_admin($actor); $db=az_digital_db();
    $id=az_creative_project_id($body['id']??null);
    $revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Edition revision');
    $decision=az_enum($body['decision']??'', ['approve','decline'],'Review decision');
    $note=az_creative_library_text($body['note']??'',1000,'review feedback',$decision==='decline');
    $owner=(int)az_digital_edition($db,$id)['creator_id'];
    return az_creator_club_write($db,function() use($db,$actor,$id,$revision,$decision,$note,$owner):array {
        az_creative_library_owner_lock($db,$owner);
        $e=az_digital_edition($db,$id);
        if ($e['state']!=='pending'||(int)$e['revision']!==$revision) az_digital_changed();
        $productId=null;
        if ($decision==='approve') {
            az_digital_current_source($db,$owner,$e['card_id'],$e['source_version']);
            $q=$db->prepare('SELECT product_id FROM creative_digital_products WHERE card_id=?');$q->execute([$e['card_id']]);
            $productId=$q->fetchColumn();
            if ($productId) {
                $q=$db->prepare("UPDATE commerce_products SET title=?,description=?,price_cents=?,state='active',revision=revision+1,updated_at=? WHERE id=? AND checkout_mode='digital_card'");
                $q->execute([$e['title'],$e['description'],$e['price_cents'],az_now(),$productId]);
                if ($q->rowCount()!==1) throw new AzHttpError(409,'Digital product record is inconsistent.','digital_product_conflict');
                $db->prepare('UPDATE creative_digital_products SET edition_id=? WHERE product_id=?')->execute([$id,$productId]);
            } else {
                $productId=az_id();$now=az_now();
                $db->prepare("INSERT INTO commerce_products(id,owner_id,title,description,price_cents,currency,checkout_url,checkout_mode,commission_bps,state,created_at,updated_at)
                    VALUES(?,?,?,?,?,'USD','','digital_card',0,'active',?,?)")->execute([$productId,(int)$actor['id'],$e['title'],$e['description'],$e['price_cents'],$now,$now]);
                $categories=az_shop_categories();
                $category=isset($categories['digital'])?'digital':(isset($categories['other'])?'other':array_key_first($categories));
                if ($category===null) throw new AzHttpError(409,'Configure a Shop category before approving.','category_unavailable');
                $db->prepare("INSERT INTO commerce_product_catalog(product_id,category,tagline,featured,revision,updated_at) VALUES(?,?,'Personalized digital greeting',0,1,?)")->execute([$productId,$category,$now]);
                $db->prepare('INSERT INTO creative_digital_products(product_id,card_id,edition_id) VALUES(?,?,?)')->execute([$productId,$e['card_id'],$id]);
            }
        }
        $state=$decision==='approve'?'approved':'declined';
        $q=$db->prepare('UPDATE creative_digital_editions SET state=?,revision=revision+1,review_note=?,reviewer_id=?,updated_at=? WHERE id=? AND revision=?');
        $q->execute([$state,$note,(int)$actor['id'],az_now(),$id,$revision]);
        if ($q->rowCount()!==1) az_digital_changed();
        if ($state==='declined') $db->prepare('DELETE FROM creative_digital_assets WHERE edition_id=?')->execute([$id]);
        az_commerce_queue('digital-review-result:'.$id,(int)$actor['id'],$owner,'digital_review','Digital card review complete',$e['title'].' · '.($state==='approved'?'Approved for the Shop.':'Changes requested. See the review feedback.'),'digital-card-store.php',true,$db);
        return ['state'=>$state,'productId'=>$productId];
    });
}
function az_digital_listing_action(array $actor,array $body): void
{
    az_digital_require_author($actor);$db=az_digital_db();
    $id=az_creative_project_id($body['id']??null);
    $revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Edition revision');
    $action=az_enum($body['action']??'', ['withdraw','pause','resume','revoke'],'Listing action');
    $owner=(int)az_digital_edition($db,$id)['creator_id'];
    if ($owner!==(int)$actor['id']&&!az_has_role($actor,'admin')) az_digital_missing();
    if ($action==='revoke') az_shop_admin($actor);
    az_creator_club_write($db,function()use($db,$id,$owner,$revision,$action):void {
        az_creative_library_owner_lock($db,$owner);
        $e=az_digital_edition($db,$id);
        if ((int)$e['revision']!==$revision) az_digital_changed();
        if ($action==='withdraw'&&$e['state']==='pending') {
            $db->prepare("UPDATE creative_digital_editions SET state='withdrawn',revision=revision+1,updated_at=? WHERE id=?")->execute([az_now(),$id]);
            $db->prepare('DELETE FROM creative_digital_assets WHERE edition_id=?')->execute([$id]);
            return;
        }
        if ($e['state']!=='approved') az_digital_changed();
        $q=$db->prepare('SELECT product_id FROM creative_digital_products WHERE edition_id=?');$q->execute([$id]);$product=$q->fetchColumn();
        if ($action==='revoke') {
            // Staff moderation is distinct from pausing sales; existing links stop.
            $db->prepare("UPDATE creative_digital_editions SET state='revoked',revision=revision+1,updated_at=? WHERE id=?")->execute([az_now(),$id]);
        } elseif (!$product || $action==='withdraw') az_digital_changed();
        else {
            if ($action==='resume') az_digital_current_source($db,$owner,$e['card_id'],$e['source_version']);
            $db->prepare('UPDATE creative_digital_editions SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$id]);
        }
        if ($product) $db->prepare('UPDATE commerce_products SET state=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$action==='resume'?'active':'archived',az_now(),$product]);
    });
}
function az_digital_metadata(array $edition): array
{
    $id=$edition['product_id'];$query='digitalProduct='.$id.'&digitalEdition='.$edition['id'];
    return ['id'=>$edition['id'],'name'=>$edition['title'],'digital'=>true,
        'url'=>'creator-card.php?'.$query,'cover'=>'creative-media.php?'.$query.'&face=front'];
}
function az_digital_product_cards(array $ids): array
{
    $result=[];$db=az_db();
    if (!$ids||!az_digital_ready($db)) return $result;
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $q=$db->prepare("SELECT DISTINCT de.id,de.title,dp.product_id FROM ".az_digital_catalog_joins()."
        JOIN commerce_products p ON p.id=dp.product_id
        JOIN user_roles dr ON dr.user_id=du.id AND dr.role IN ('model','professional','editor','admin')
        WHERE p.state='active' AND p.checkout_mode='digital_card' AND dp.product_id IN ($marks)");
    $q->execute($ids);
    foreach ($q->fetchAll() as $edition) $result[$edition['product_id']]=az_digital_metadata($edition);
    return $result;
}
function az_digital_listing_for_card(string $cardId,?int $revision=null,?int $owner=null,?array $faces=null,?string $size=null): ?array
{
    try { return az_digital_resolve_card_listing($cardId,$revision,$owner,$faces,$size); }
    catch (Throwable $error) { az_log_exception($error); return null; }
}
function az_digital_resolve_card_listing(string $cardId,?int $revision,?int $owner,?array $faces,?string $size): ?array
{
    $db=az_db();
    if (!az_digital_ready($db)) return null;
    $q=$db->prepare('SELECT product_id FROM creative_digital_products WHERE card_id=?');$q->execute([$cardId]);
    $id=$q->fetchColumn();
    if (!$id || !($e=az_digital_product_edition($db,$id))) return null;
    if (($revision!==null&&(int)$e['card_revision']!==$revision)||($owner!==null&&(int)$e['creator_id']!==$owner)) return null;
    if ($faces!==null) {
        $content=json_decode($e['snapshot'],true,32,JSON_THROW_ON_ERROR);
        foreach (['front','back','left','right'] as $side) if (($faces[$side]??null)!==$content['faces'][$side]) return null;
        if ($size!==null&&$size!==$content['size']) return null;
    }
    try { return az_shop_product_available($id); }
    catch (AzHttpError $error) { if ($error->status!==404) throw $error; return null; }
}
function az_digital_preview(array $input,?array $viewer): array
{
    $db=az_creative_db();
    if (!az_digital_ready($db)) az_digital_missing();
    $id=az_creative_project_id($input['digitalEdition']??null);
    if (isset($input['digitalProduct'])) {
        $product=az_creative_project_id($input['digitalProduct']);
        $e=az_digital_product_edition($db,$product);
        if (!$e||$e['id']!==$id||!az_digital_retail_enabled($product)) az_digital_missing();
        return $e;
    }
    // Review snapshots are only available to their own creator and active staff.
    $e=az_digital_edition($db,$id);
    if (!$viewer||!az_creative_can_author($viewer)||((int)$viewer['id']!==(int)$e['creator_id']&&!az_has_role($viewer,'admin'))
        ||!in_array($e['state'],['pending','approved','revoked'],true)) az_digital_missing();
    return $e;
}

function az_digital_retail_enabled(string $id): bool
{
    $layout=az_shop_homepage_public();
    $category=az_shop_catalog_row($id)['category'];
    return $layout['storeEnabled']&&az_shop_category_enabled($category,$layout);
}
