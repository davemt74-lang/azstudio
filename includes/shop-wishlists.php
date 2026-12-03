<?php
declare(strict_types=1);

function az_upgrade_shop_wishlists_schema(PDO $db): void
{
    if (az_schema_version($db) < 70 || az_schema_version($db) >= 71) return;
    az_prepare_storage(); $lock = fopen(AZ_STORAGE.'/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Wishlist upgrade unavailable.');
    try {
        if (az_schema_version($db) >= 71) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_wishlists (
            id CHAR(32) PRIMARY KEY, user_id $uid NOT NULL, kind VARCHAR(12) NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL,
            UNIQUE(user_id,kind), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_wishlist_items (
            id CHAR(32) PRIMARY KEY, wishlist_id CHAR(32) NOT NULL, product_id CHAR(32) NOT NULL,
            variant_key CHAR(32) NOT NULL DEFAULT '', note VARCHAR(1120) NOT NULL DEFAULT '', revision INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL,
            UNIQUE(wishlist_id,product_id,variant_key), FOREIGN KEY(wishlist_id) REFERENCES shop_wishlists(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_wishlist_requests (
            user_id $uid NOT NULL, request_token CHAR(32) NOT NULL, fingerprint CHAR(64) NOT NULL,
            result_json TEXT NOT NULL, created_at VARCHAR(32) NOT NULL,
            PRIMARY KEY(user_id,request_token), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=71 WHERE id=1'); $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

function az_wishlist_kind(array $actor, mixed $value): string
{
    $kind = az_enum($value, ['personal','model'], 'Wishlist');
    if ($kind === 'model' && !az_has_role($actor, 'model')) throw new AzHttpError(403, 'A model account is required for a profile wishlist.', 'model_required');
    return $kind;
}

function az_wishlist_row(int $userId, string $kind): ?array
{
    if (az_schema_version(az_db()) < 71) return null;
    $q = az_db()->prepare('SELECT * FROM shop_wishlists WHERE user_id=? AND kind=?'); $q->execute([$userId, $kind]);
    return $q->fetch() ?: null;
}

function az_wishlist_option(array $product, string $variantId): ?array
{
    if ($variantId === '') return null;
    if (!az_valid_id($variantId) || empty($product['hasVariants'])) throw new AzHttpError(409, 'Choose a current product option.', 'variant_unavailable');
    $variant = az_variant_row($variantId);
    if ($variant['product_id'] !== $product['id'] || !(int)$variant['active']) throw new AzHttpError(409, 'Choose a current product option.', 'variant_unavailable');
    return $variant;
}

function az_wishlist_mutate(array $actor, string $action, array $body): array
{
    $actor = az_feed_engagement_actor($actor);
    if (az_schema_version(az_db()) < 71) throw new AzHttpError(503, 'Wishlists need the current database upgrade.', 'upgrade_required');
    $kind = az_wishlist_kind($actor, $body['list'] ?? 'personal');
    $action = az_enum($action, ['add','update','remove'], 'Wishlist action');
    $token = az_text($body['requestToken'] ?? '', 32, 'Request token');
    if (!az_valid_id($token)) throw new AzHttpError(400, 'Reload this form before saving.', 'invalid_request');
    $id = az_text($body['id'] ?? '', 32, 'Saved item');
    $revision = az_integer($body['revision'] ?? 0, 0, PHP_INT_MAX, 'Saved item revision');
    $productId = az_text($body['productId'] ?? '', 32, 'Product');
    $variantId = az_text($body['variantId'] ?? '', 32, 'Preferred option');
    $note = az_text($body['note'] ?? '', 1120, 'Wishlist note');
    if (!mb_check_encoding($note, 'UTF-8') || mb_strlen($note) > 280 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', $note)) throw new AzHttpError(400, 'Use a wishlist note of up to 280 characters.', 'invalid_wishlist_note');
    $requested = az_integer($body['requestedQuantity'] ?? 1, 0, 99, 'Requested quantity');
    $fingerprint = hash('sha256', json_encode([$kind,$action,$id,$revision,$productId,$variantId,$note,$requested], JSON_THROW_ON_ERROR));
    $lock = az_community_lock();
    try {
        return az_creator_club_write(az_db(), function () use ($actor,$kind,$action,$token,$id,$revision,$productId,$variantId,$note,$requested,$fingerprint): array {
            $db = az_db();
            $q = $db->prepare('SELECT * FROM shop_wishlist_requests WHERE user_id=? AND request_token=?'); $q->execute([$actor['id'],$token]);
            if ($receipt = $q->fetch()) {
                if (!hash_equals($receipt['fingerprint'], $fingerprint)) throw new AzHttpError(409, 'This save request was already used for a different change.', 'request_conflict');
                return json_decode($receipt['result_json'], true, 8, JSON_THROW_ON_ERROR);
            }
            $list = az_wishlist_row((int)$actor['id'], $kind); $item = null;
            if ($action !== 'add') {
                if (!$list || !az_valid_id($id)) throw new AzHttpError(404, 'Saved item unavailable.', 'wishlist_item_unavailable');
                $q = $db->prepare('SELECT * FROM shop_wishlist_items WHERE id=? AND wishlist_id=?'); $q->execute([$id,$list['id']]);
                $item = $q->fetch();
                if (!$item) throw new AzHttpError(404, 'Saved item unavailable.', 'wishlist_item_unavailable');
                if ((int)$item['revision'] !== $revision) throw new AzHttpError(409, 'This saved item changed. Reload before editing it.', 'revision_conflict');
            }
            if ($item && $kind==='model') az_gift_assert_wish_edit($item,$action,$variantId,$requested);
            if ($action === 'remove') {
                $db->prepare('DELETE FROM shop_wishlist_items WHERE id=? AND wishlist_id=?')->execute([$id,$list['id']]);
                $result = ['id'=>$id,'list'=>$kind,'removed'=>true];
            } else {
                $product = az_shop_product_available($item ? $item['product_id'] : $productId);
                az_wishlist_option($product, $variantId);
                if (!$list) {
                    $list = ['id'=>az_id()]; $now = az_now();
                    $db->prepare('INSERT INTO shop_wishlists(id,user_id,kind,created_at,updated_at) VALUES(?,?,?,?,?)')->execute([$list['id'],$actor['id'],$kind,$now,$now]);
                }
                $q = $db->prepare('SELECT id FROM shop_wishlist_items WHERE wishlist_id=? AND product_id=? AND variant_key=?'); $q->execute([$list['id'],$product['id'],$variantId]); $duplicate = $q->fetchColumn();
                if ($action === 'add' && $duplicate) $result = ['id'=>$duplicate,'list'=>$kind,'alreadySaved'=>true];
                else {
                    if ($duplicate && $duplicate !== $id) throw new AzHttpError(409, 'This product and option are already on this wishlist.', 'wishlist_duplicate');
                    if ($action === 'add') {
                        $q = $db->prepare('SELECT COUNT(*) FROM shop_wishlist_items WHERE wishlist_id=?'); $q->execute([$list['id']]);
                        if ((int)$q->fetchColumn() >= 200) throw new AzHttpError(400, 'Keep up to 200 items on each wishlist.', 'wishlist_limit');
                        $savedId = az_id(); $now = az_now();
                        $db->prepare('INSERT INTO shop_wishlist_items(id,wishlist_id,product_id,variant_key,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')->execute([$savedId,$list['id'],$product['id'],$variantId,$note,$now,$now]);
                    } else {
                        $savedId = $id;
                        $db->prepare('UPDATE shop_wishlist_items SET variant_key=?,note=?,revision=revision+1,updated_at=? WHERE id=? AND wishlist_id=?')->execute([$variantId,$note,az_now(),$id,$list['id']]);
                    }
                    if(az_schema_version($db)>=72&&$kind==='model')$db->prepare('UPDATE shop_wishlist_items SET requested_quantity=? WHERE id=?')->execute([$requested,$savedId]);
                    $result = ['id'=>$savedId,'list'=>$kind,'alreadySaved'=>false];
                }
            }
            $db->prepare('UPDATE shop_wishlists SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$list['id']]);
            $db->prepare('INSERT INTO shop_wishlist_requests(user_id,request_token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')->execute([$actor['id'],$token,$fingerprint,json_encode($result,JSON_THROW_ON_ERROR),az_now()]);
            return $result;
        });
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

/** All IDs are hydrated in batches before filtering and pagination. */
function az_wishlist_entries(int $userId, string $kind, bool $owner, int $page, int $pageSize = 20): array
{
    $list = az_wishlist_row($userId, $kind); $rows = [];
    if ($list) { $q = az_db()->prepare('SELECT * FROM shop_wishlist_items WHERE wishlist_id=? ORDER BY created_at DESC,id DESC LIMIT 200'); $q->execute([$list['id']]); $rows = $q->fetchAll(); }
    $home = az_shop_homepage_public(); $products = []; $enabled = [];
    if ($home['storeEnabled']) foreach (array_chunk(array_values(array_unique(array_column($rows,'product_id'))),24) as $ids) {
        foreach (az_shop_public_products($ids) as $product) {
            $category = $product['category'];
            if (!array_key_exists($category,$enabled)) $enabled[$category] = az_shop_category_enabled($category,$home);
            if ($enabled[$category]) $products[$product['id']] = $product;
        }
    }
    $items = [];
    foreach ($rows as $row) {
        $product = $products[$row['product_id']] ?? null; $variant = null;
        if ($product && $row['variant_key'] !== '') {
            try {
                $variant = az_wishlist_option($product,$row['variant_key']);
                $product = az_variant_cart_product($product,$row['variant_key']);
                $product['priceFrom'] = false;
                $image = az_variant_image($variant,$product['images']);
                if ($image) $product['images'] = [$image];
            } catch (AzHttpError $error) { if (!in_array($error->status,[404,409],true)) throw $error; $product = null; }
        }
        if (!$product && !$owner) continue;
        $items[] = ['row'=>$row,'product'=>$product,'variant'=>$variant];
    }
    $pageSize = max(1,min(24,$pageSize)); $page = max(1,$page);
    return ['items'=>array_slice($items,($page-1)*$pageSize,$pageSize),'total'=>count($items),'hasMore'=>count($items)>$page*$pageSize,'page'=>$page,'list'=>$kind];
}

function az_wishlist_owned_page(array $actor, string $kind, int $page = 1): array
{
    $actor = az_feed_engagement_actor($actor); $kind = az_wishlist_kind($actor,$kind);
    return az_wishlist_entries((int)$actor['id'],$kind,true,$page);
}

function az_wishlist_model_owner(int $userId, ?array $viewer): array
{
    $target = az_social_target(null,$userId);
    $viewer = $viewer ? az_account_user((int)$viewer['id']) : null;
    if ($viewer && $viewer['status'] !== 'active') $viewer = null;
    if (!$target || !az_has_role($target,'model') || !az_social_visible(az_social_row($userId),$viewer,$target)) throw new AzHttpError(404, 'Model wishlist unavailable.', 'wishlist_unavailable');
    return $target;
}

function az_wishlist_model_page(int $userId, ?array $viewer, int $page = 1, int $pageSize = 20): array
{
    az_wishlist_model_owner($userId,$viewer);
    return az_wishlist_entries($userId,'model',false,$page,$pageSize);
}
