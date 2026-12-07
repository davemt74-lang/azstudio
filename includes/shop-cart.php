<?php
declare(strict_types=1);

function az_upgrade_shop_cart_schema(PDO $db): void
{
    if (az_schema_version($db) < 60 || az_schema_version($db) >= 61) return;
    az_prepare_storage(); $lock = fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cart migration lock unavailable.');
    try {
        if (az_schema_version($db) >= 61) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_carts (
            id CHAR(32) PRIMARY KEY,user_id $uid NULL UNIQUE,guest_hash CHAR(64) NULL UNIQUE,
            state VARCHAR(16) NOT NULL DEFAULT 'active',revision INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_lines (
            id CHAR(32) PRIMARY KEY,cart_id CHAR(32) NOT NULL,product_id CHAR(32) NOT NULL,
            variant_key CHAR(32) NOT NULL DEFAULT '',quantity INTEGER NOT NULL,
            title_seen VARCHAR(200) NOT NULL,unit_seen BIGINT NOT NULL,
            revision INTEGER NOT NULL DEFAULT 1,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            UNIQUE(cart_id,product_id,variant_key),FOREIGN KEY(cart_id) REFERENCES shop_carts(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_cart_requests (
            cart_id CHAR(32) NOT NULL,token CHAR(32) NOT NULL,fingerprint CHAR(64) NOT NULL,
            result_json TEXT NOT NULL,created_at VARCHAR(32) NOT NULL,PRIMARY KEY(cart_id,token),
            FOREIGN KEY(cart_id) REFERENCES shop_carts(id) ON DELETE CASCADE)$suffix");
        $db->exec('UPDATE studio_schema SET version=61 WHERE id=1');
        if (!$mysql) $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

function az_cart_cookie_token(): string
{
    $value = $_COOKIE['azh_cart'] ?? '';
    return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) ? $value : '';
}
function az_cart_cookie_set(string $token): void
{
    if (PHP_SAPI !== 'cli') setcookie('azh_cart', $token, ['expires' => $token !== '' ? time()+30*86400 : time()-3600,
        'path' => rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443,
        'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE['azh_cart'] = $token;
}
function az_cart_guest(): ?array
{
    $token = az_cart_cookie_token(); if ($token === '') return null;
    $q = az_db()->prepare("SELECT * FROM shop_carts WHERE guest_hash=? AND user_id IS NULL AND state='active'");
    $q->execute([hash_hmac('sha256', $token, az_config()['app_secret'])]); return $q->fetch() ?: null;
}
function az_cart_current(bool $create = false): ?array
{
    $actor = !empty($_SESSION['user_id']) ? az_shop_buyer() : null;
    if ($actor) {
        $q = az_db()->prepare("SELECT * FROM shop_carts WHERE user_id=? AND state='active'"); $q->execute([$actor['id']]);
        $cart = $q->fetch() ?: null;
    } else $cart = az_cart_guest();
    if ($cart || !$create) return $cart;
    $id = az_id(); $now = az_now(); $token = $actor ? '' : bin2hex(random_bytes(32));
    az_db()->prepare('INSERT INTO shop_carts(id,user_id,guest_hash,created_at,updated_at) VALUES(?,?,?,?,?)')
        ->execute([$id, $actor['id'] ?? null, $token !== '' ? hash_hmac('sha256', $token, az_config()['app_secret']) : null, $now, $now]);
    if ($token !== '') az_cart_cookie_set($token);
    $q = az_db()->prepare('SELECT * FROM shop_carts WHERE id=?'); $q->execute([$id]); return $q->fetch();
}

/** Called after authentication, using the independent HttpOnly guest-cart token. */
function az_cart_merge_after_login(): void
{
    if (az_schema_version(az_db()) < 61 || !az_cart_guest()) return;
    $lock = az_community_lock();
    try {
        az_creator_club_write(az_db(), function (): array {
            $guest = az_cart_guest(); if (!$guest) return [];
            $cart = az_cart_current(true);
            if (function_exists('az_cart_open_checkout') && az_cart_open_checkout($cart['id'])) return [];
            $q = az_db()->prepare('SELECT * FROM shop_cart_lines WHERE cart_id=? ORDER BY created_at,id'); $q->execute([$guest['id']]);
            foreach ($q->fetchAll() as $line) {
                $existing = az_db()->prepare('SELECT id,quantity FROM shop_cart_lines WHERE cart_id=? AND product_id=? AND variant_key=?'); $existing->execute([$cart['id'], $line['product_id'], $line['variant_key']]);
                if ($row = $existing->fetch()) {
                    az_db()->prepare('UPDATE shop_cart_lines SET quantity=quantity+?,revision=revision+1,updated_at=? WHERE id=?')->execute([$line['quantity'],az_now(),$row['id']]);
                    az_db()->prepare('DELETE FROM shop_cart_lines WHERE id=?')->execute([$line['id']]);
                } else az_db()->prepare('UPDATE shop_cart_lines SET cart_id=? WHERE id=?')->execute([$cart['id'], $line['id']]);
            }
            // Preserve add receipts through authentication so a back-button
            // resubmission cannot add the same guest request a second time.
            $q=az_db()->prepare('SELECT * FROM shop_cart_requests WHERE cart_id=?');$q->execute([$guest['id']]);
            foreach($q->fetchAll() as $receipt){
                $check=az_db()->prepare('SELECT fingerprint FROM shop_cart_requests WHERE cart_id=? AND token=?');$check->execute([$cart['id'],$receipt['token']]);
                $existing=$check->fetchColumn();
                if($existing!==false){if($existing!==$receipt['fingerprint'])throw new AzHttpError(409,'A cart request conflicts with this account. Please retry from the shop.','request_conflict');continue;}
                az_db()->prepare('INSERT INTO shop_cart_requests(cart_id,token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')->execute([$cart['id'],$receipt['token'],$receipt['fingerprint'],$receipt['result_json'],$receipt['created_at']]);
            }
            az_db()->prepare('UPDATE shop_carts SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$cart['id']]);
            if(az_schema_version(az_db())>=65&&az_cart_coupon_code($cart['id'])===''&&($code=az_cart_coupon_code($guest['id']))!=='')az_db()->prepare('INSERT INTO shop_cart_coupons(cart_id,code,updated_at) VALUES(?,?,?)')->execute([$cart['id'],$code,az_now()]);
            az_db()->prepare("UPDATE shop_carts SET state='merged',guest_hash=NULL,revision=revision+1,updated_at=? WHERE id=?")->execute([az_now(),$guest['id']]);
            az_cart_cookie_set(''); return [];
        });
    } finally { flock($lock,LOCK_UN);fclose($lock); }
}

function az_cart_line_product(array $line): array
{
    $product = az_shop_product_available($line['product_id']);
    if ($product['checkoutMode'] === 'digital_card') throw new AzHttpError(409,'Personalize digital cards and purchase them one at a time from their product pages.','digital_checkout_required');
    if ($product['checkoutMode'] !== 'stripe') throw new AzHttpError(409,'This product uses a separate seller checkout.','cart_product_unavailable');
    if (function_exists('az_variant_cart_product')) $product = az_variant_cart_product($product, $line['variant_key']);
    elseif ($line['variant_key'] !== '') throw new AzHttpError(404,'This product option is unavailable.','variant_unavailable');
    return $product;
}

function az_cart_mutate(string $action, array $body): array
{
    $action = az_enum($action,['add','set','remove','clear'],'Cart action');
    $token = az_text($body['requestToken'] ?? '',32,'Request token');
    if (!az_valid_id($token)) throw new AzHttpError(400,'Refresh the page and retry.','invalid_request');
    $productId = az_text($body['productId'] ?? '',32,'Product'); $lineId = az_text($body['lineId'] ?? '',32,'Cart item');
    $variant = az_text($body['variantId'] ?? '',32,'Product option');
    $printEdition = $action === 'add' ? az_print_expected_edition($body['printEdition'] ?? '') : '';
    $quantity = az_integer($body['quantity'] ?? 1,1,99,'Quantity');
    $revision = az_integer($body['revision'] ?? 0,0,PHP_INT_MAX,'Cart revision');
    $fingerprintParts = [$action,$productId,$lineId,$variant,$quantity,$revision];
    if ($printEdition !== '') $fingerprintParts[] = $printEdition;
    $fingerprint = hash('sha256',json_encode($fingerprintParts,JSON_THROW_ON_ERROR));
    $lock = az_community_lock();
    try { return az_creator_club_write(az_db(), function () use ($action,$token,$productId,$lineId,$variant,$quantity,$revision,$fingerprint,$printEdition): array {
        $cart = az_cart_current(true);
        $q = az_db()->prepare('SELECT fingerprint,result_json FROM shop_cart_requests WHERE cart_id=? AND token=?');$q->execute([$cart['id'],$token]);
        if ($receipt=$q->fetch()) { if(!hash_equals($receipt['fingerprint'],$fingerprint))throw new AzHttpError(409,'This request was used for a different cart change.','request_conflict'); return json_decode($receipt['result_json'],true,16,JSON_THROW_ON_ERROR); }
        if (function_exists('az_cart_open_checkout') && az_cart_open_checkout($cart['id'])) throw new AzHttpError(409,'Continue or cancel your open checkout before changing this cart.','checkout_open');
        if ($action !== 'add' && $revision !== (int)$cart['revision']) throw new AzHttpError(409,'Your cart changed in another tab. Review the latest items before saving.','revision_conflict');
        if ($action === 'add') {
            $product = az_cart_line_product(['product_id'=>$productId,'variant_key'=>$variant]);
            if ($printEdition !== '' && !az_print_product_matches_edition($product, $printEdition)) az_print_edition_changed();
            $q=az_db()->prepare('SELECT * FROM shop_cart_lines WHERE cart_id=? AND product_id=? AND variant_key=?');$q->execute([$cart['id'],$productId,$variant]);$old=$q->fetch();
            $qty=$quantity+(int)($old['quantity']??0);
            if($qty>99)throw new AzHttpError(400,'Use up to 99 of each item.','quantity_limit');
            if(!$product['fulfillment']['inStock'] || ($product['fulfillment']['available']!==null && $qty>$product['fulfillment']['available'])) throw new AzHttpError(409,'This quantity is not currently in stock.','insufficient_stock');
            if($old)az_db()->prepare('UPDATE shop_cart_lines SET quantity=?,unit_seen=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$qty,$product['priceCents'],az_now(),$old['id']]);
            else {
                $q=az_db()->prepare('SELECT COUNT(*) FROM shop_cart_lines WHERE cart_id=?');$q->execute([$cart['id']]);if((int)$q->fetchColumn()>=50)throw new AzHttpError(400,'Use up to 50 different items in one cart.','cart_limit');
                az_db()->prepare('INSERT INTO shop_cart_lines(id,cart_id,product_id,variant_key,quantity,title_seen,unit_seen,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([az_id(),$cart['id'],$productId,$variant,$quantity,$product['title'],$product['priceCents'],az_now(),az_now()]);
            }
        } elseif ($action==='clear') az_db()->prepare('DELETE FROM shop_cart_lines WHERE cart_id=?')->execute([$cart['id']]);
        else {
            $q=az_db()->prepare('SELECT * FROM shop_cart_lines WHERE cart_id=? AND id=?');$q->execute([$cart['id'],$lineId]);$line=$q->fetch();if(!$line)throw new AzHttpError(404,'This cart item is unavailable.','not_found');
            if($action==='remove')az_db()->prepare('DELETE FROM shop_cart_lines WHERE id=? AND cart_id=?')->execute([$lineId,$cart['id']]);
            else {
                $product=az_cart_line_product($line);
                if(!$product['fulfillment']['inStock'] || ($product['fulfillment']['available']!==null && $quantity>$product['fulfillment']['available']))throw new AzHttpError(409,'This quantity is not currently in stock.','insufficient_stock');
                az_db()->prepare('UPDATE shop_cart_lines SET quantity=?,unit_seen=?,revision=revision+1,updated_at=? WHERE id=? AND cart_id=?')->execute([$quantity,$product['priceCents'],az_now(),$lineId,$cart['id']]);
            }
        }
        az_db()->prepare('UPDATE shop_carts SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$cart['id']]);
        $result=['cartId'=>$cart['id'],'revision'=>(int)$cart['revision']+1];
        az_db()->prepare('INSERT INTO shop_cart_requests(cart_id,token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')->execute([$cart['id'],$token,$fingerprint,json_encode($result,JSON_THROW_ON_ERROR),az_now()]);
        return $result;
    }); } finally {flock($lock,LOCK_UN);fclose($lock);}
}

function az_cart_view(?array $cart, int $page=1): array
{
    if(!$cart)return ['id'=>null,'revision'=>0,'items'=>[],'count'=>0,'totalCents'=>0,'hasMore'=>false,'page'=>$page];
    $q=az_db()->prepare('SELECT COUNT(*) FROM shop_cart_lines WHERE cart_id=?');$q->execute([$cart['id']]);$count=(int)$q->fetchColumn();
    $q=az_db()->prepare('SELECT * FROM shop_cart_lines WHERE cart_id=? ORDER BY created_at,id LIMIT 50 OFFSET '.(($page-1)*50));$q->execute([$cart['id']]);
    $items=[];$total=0;
    foreach($q->fetchAll() as $line){
        try{$product=az_cart_line_product($line);$problem='';}
        catch(AzHttpError $error){if(!in_array($error->status,[404,409],true))throw $error;$product=null;$problem=$error->getMessage();}
        $unit=$product['priceCents']??(int)$line['unit_seen'];$total+=$unit*(int)$line['quantity'];
        $items[]=['id'=>$line['id'],'productId'=>$line['product_id'],'variantId'=>$line['variant_key'],'quantity'=>(int)$line['quantity'],
            'title'=>$product['title']??$line['title_seen'],'unitCents'=>$unit,'previousUnitCents'=>(int)$line['unit_seen'],
            'priceChanged'=>$unit!==(int)$line['unit_seen'],'image'=>$product['images'][0]??null,'available'=>$product!==null,
            'stock'=>$product['fulfillment']['available']??null,'problem'=>$problem,'shipping'=>$product['fulfillment']??null,'cardCampaign'=>$product['cardCampaign']??null,'sale'=>$product['sale']??null,'regularPriceCents'=>$product['regularPriceCents']??$unit];
    }
    return ['id'=>$cart['id'],'revision'=>(int)$cart['revision'],'items'=>$items,'count'=>$count,'totalCents'=>$total,'hasMore'=>$page*50<$count,'page'=>$page];
}

function az_cart_add_form(array $product): void
{
    if(($product['checkoutMode']??'')!=='stripe'||empty($product['fulfillment']['inStock']))return;
    if(!empty($product['hasVariants'])){ ?><a class="azh-store-button" href="shop-product.php?id=<?=az_h($product['id'])?>">Choose options</a><?php return;}
    ?><form action="cart.php" method="post" class="azh-cart-add"><input type="hidden" name="csrf" value="<?=az_h(az_csrf_token())?>"><input type="hidden" name="requestToken" value="<?=az_h(az_id())?>"><input type="hidden" name="action" value="add"><input type="hidden" name="productId" value="<?=az_h($product['id'])?>"><?php if ($edition = az_print_product_edition_id($product)): ?><input type="hidden" name="printEdition" value="<?= az_h($edition) ?>"><?php endif; ?><input type="hidden" name="quantity" value="1"><button class="azh-store-button" type="submit">Add to cart</button></form><?php
}
