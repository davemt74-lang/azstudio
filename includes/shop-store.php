<?php
declare(strict_types=1);

function az_upgrade_shop_store_schema(PDO $db): void
{
    if (az_schema_version($db) < 59 || az_schema_version($db) >= 60) return;
    az_prepare_storage();
    $lock = fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Shop upgrade lock unavailable.');
    try {
        if (az_schema_version($db) >= 60) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        foreach (['commerce_checkout_attempts', 'commerce_orders'] as $table) {
            if (!az_stripe_has_column($db, $table, 'buyer_id')) $db->exec("ALTER TABLE $table ADD COLUMN buyer_id $uid NULL");
        }
        $db->exec("CREATE TABLE IF NOT EXISTS shop_categories (
            slug VARCHAR(24) PRIMARY KEY, name VARCHAR(80) NOT NULL, description VARCHAR(300) NOT NULL DEFAULT '',
            active INTEGER NOT NULL DEFAULT 1, sort_order INTEGER NOT NULL DEFAULT 0,
            revision INTEGER NOT NULL DEFAULT 1, updated_at VARCHAR(32) NOT NULL)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_admin_requests (
            actor_id $uid NOT NULL, request_token CHAR(32) NOT NULL, fingerprint CHAR(64) NOT NULL,
            result_json TEXT NOT NULL, created_at VARCHAR(32) NOT NULL, PRIMARY KEY(actor_id,request_token),
            FOREIGN KEY(actor_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        foreach (['commerce_checkout_attempts' => 'shop_checkout_buyer', 'commerce_orders' => 'shop_order_buyer'] as $table => $index) {
            if ($mysql) {
                $q = $db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?'); $q->execute([$table, $index]);
                if (!(int)$q->fetchColumn()) $db->exec("CREATE INDEX $index ON $table(buyer_id,created_at)");
            } else $db->exec("CREATE INDEX IF NOT EXISTS $index ON $table(buyer_id,created_at)");
        }
        if ($mysql) $db->beginTransaction();
        $insert = $db->prepare('INSERT INTO shop_categories(slug,name,sort_order,updated_at) VALUES(?,?,?,?)');
        $check = $db->prepare('SELECT 1 FROM shop_categories WHERE slug=?');
        foreach (az_shop_category_defaults() as $slug => $name) {
            $check->execute([$slug]);
            if (!$check->fetchColumn()) $insert->execute([$slug, $name, array_search($slug, array_keys(az_shop_category_defaults()), true), az_now()]);
        }
        $home = az_shop_homepage_state($db);
        $owner = (int)($db->query("SELECT u.id FROM users u JOIN user_roles r ON r.user_id=u.id WHERE r.role='admin' AND u.status='active' ORDER BY u.id LIMIT 1")->fetchColumn() ?: 0);
        if ($owner && !empty($home['published_json']['sampleEnabled'])) az_shop_import_starters($db, $owner);
        $db->exec('UPDATE studio_schema SET version=60 WHERE id=1');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

/** Stable identities make an interrupted import safe to resume without replacing edits. */
function az_shop_import_starters(PDO $db, int $owner): array
{
    $mapping = []; $created = 0;
    foreach (az_shop_homepage_demo_products() as $sample) {
        $id = substr(hash('sha256', 'azstudio-starter-v1:' . $sample['id']), 0, 32);
        $mapping[$sample['id']] = $id;
        $q = $db->prepare('SELECT 1 FROM commerce_products WHERE id=?'); $q->execute([$id]);
        if ($q->fetchColumn()) continue;
        $now = az_now();
        $description = str_replace(['Illustrative studio print preview.', 'Example digital gifting option.'], ['Studio editorial print.', 'An AZHottie gift card.'], $sample['description']);
        $db->prepare("INSERT INTO commerce_products(id,owner_id,title,description,price_cents,currency,checkout_url,checkout_mode,commission_bps,state,created_at,updated_at)
            VALUES(?,?,?,?,?,'USD','','stripe',0,'active',?,?)")
            ->execute([$id, $owner, $sample['title'], $description, $sample['priceCents'], $now, $now]);
        $db->prepare('INSERT INTO commerce_product_catalog(product_id,category,tagline,featured,updated_at) VALUES(?,?,?,1,?)')
            ->execute([$id, $sample['category'], $sample['tagline'], $now]);
        // No stock quantity was supplied. Staff records actual inventory before sales.
        $db->prepare("INSERT INTO commerce_product_fulfillment(product_id,sku,stock_mode,on_hand,updated_at) VALUES(?,?,'tracked',0,?)")
            ->execute([$id, 'AZH-' . strtoupper(substr($sample['id'], 5)), $now]);
        $imageId = substr(hash('sha256', 'azstudio-starter-image:' . $id), 0, 32);
        $name = $imageId . '.webp';
        $source = AZ_ROOT . '/' . $sample['images'][0]['src'];
        $destination = az_shop_images_dir() . '/' . $name;
        if (!is_file($source) || !copy($source, $destination)) throw new RuntimeException('Starter product photo could not be installed.');
        chmod($destination, 0600);
        $db->prepare("INSERT INTO commerce_product_images(id,product_id,storage_name,mime_type,alt_text,sort_order,created_at) VALUES(?,?,?,'image/webp',?,0,?)")
            ->execute([$imageId, $id, $name, $sample['title'], $now]);
        $created++;
    }
    $home = az_shop_homepage_state($db);
    foreach (['draft_json', 'published_json'] as $key) {
        $home[$key]['sampleEnabled'] = false;
        $home[$key]['featuredProductIds'] = array_map(static fn(string $id): string => $mapping[$id] ?? $id, $home[$key]['featuredProductIds']);
    }
    $db->prepare('UPDATE shop_homepage_settings SET draft_json=?,published_json=?,revision=revision+1,updated_at=? WHERE id=1')
        ->execute([json_encode($home['draft_json'], JSON_THROW_ON_ERROR), json_encode($home['published_json'], JSON_THROW_ON_ERROR), az_now()]);
    return ['created' => $created, 'mapping' => $mapping];
}

function az_shop_category_rows(): array
{
    if (az_schema_version(az_db()) < 60) return [];
    return az_db()->query('SELECT * FROM shop_categories ORDER BY sort_order,name,slug')->fetchAll();
}

function az_shop_category_enabled(string $category, array $layout): bool
{
    if (empty($layout['categories'][$category])) return false;
    if (az_schema_version(az_db()) < 60) return true;
    $q = az_db()->prepare('SELECT active FROM shop_categories WHERE slug=?'); $q->execute([$category]);
    return (int)$q->fetchColumn() === 1;
}

function az_shop_product_available(string $id, bool $checkout = false): array
{
    $layout = az_shop_homepage_public();
    $products = $layout['storeEnabled'] ? az_shop_public_products([$id]) : [];
    $product = $products[0] ?? null;
    if (!$product || !az_shop_category_enabled($product['category'], $layout)) throw new AzHttpError(404, 'This product is unavailable.', 'product_unavailable');
    $product['bundleContents']=array_values(array_filter($product['bundleContents']??[],static fn(array $part):bool=>az_shop_category_enabled($part['category']??'other',$layout)));
    if ($checkout && !$product['fulfillment']['inStock']) throw new AzHttpError(409, 'This product is currently out of stock.', 'out_of_stock');
    return $product;
}

/** Database filtering happens before the page limit; results span the whole catalog. */
function az_shop_store_page(array $layout, array $query, bool $admin = false): array
{
    $category = az_text($query['category'] ?? 'all', 24, 'Collection');
    $search = az_text($query['q'] ?? '', 100, 'Search');
    $sort = az_enum($query['sort'] ?? 'featured', ['featured', 'name', 'price-low', 'price-high'], 'Sort');
    $page = az_integer($query['page'] ?? 1, 1, 100000, 'Page');
    $state = $admin ? az_enum($query['state'] ?? 'all', ['all', 'active', 'draft', 'archived'], 'Product state') : 'active';
    $allowed = [];
    foreach (az_shop_categories() as $slug => $label) if ($admin || az_shop_category_enabled($slug, $layout)) $allowed[] = $slug;
    if ($category !== 'all' && !in_array($category, $allowed, true)) throw new AzHttpError(404, 'This collection is unavailable.', 'category_unavailable');
    $args = []; $where = $admin ? '1=1' : "p.state='active' AND " . az_shop_catalog_eligible_sql(az_db());
    if ($admin && $state !== 'all') { $where .= ' AND p.state=?'; $args[] = $state; }
    if (!$admin && !$layout['storeEnabled']) $where .= ' AND 1=0';
    if ($category !== 'all') { $where .= " AND COALESCE(c.category,'lifestyle')=?"; $args[] = $category; }
    elseif (!$admin) {
        $where .= $allowed ? " AND COALESCE(c.category,'lifestyle') IN (" . implode(',', array_fill(0, count($allowed), '?')) . ')' : ' AND 1=0';
        array_push($args, ...$allowed);
    }
    if ($search !== '') {
        $where .= " AND (LOWER(p.title) LIKE ? ESCAPE '!' OR LOWER(p.description) LIKE ? ESCAPE '!' OR LOWER(COALESCE(c.tagline,'')) LIKE ? ESCAPE '!')";
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%';
        array_push($args, $term, $term, $term);
    }
    $promotion=null;$sale=az_text($query['sale']??'',32,'Promotion');if(!$admin&&$sale!==''){$promotion=az_sale_public_row($sale);$where.=' AND '.az_sale_eligible_sql($promotion);}
    $from = ' FROM commerce_products p LEFT JOIN commerce_product_catalog c ON c.product_id=p.id WHERE ' . $where;
    $q = az_db()->prepare('SELECT COUNT(*)' . $from); $q->execute($args); $total = (int)$q->fetchColumn();
    $orders = ['featured' => 'COALESCE(c.featured,0) DESC,p.created_at DESC,p.id', 'name' => 'p.title,p.id', 'price-low' => 'p.price_cents,p.id', 'price-high' => 'p.price_cents DESC,p.id'];
    if(!$admin&&az_schema_version(az_db())>=63){
        $price="CASE WHEN EXISTS(SELECT 1 FROM shop_variant_settings vs WHERE vs.product_id=p.id AND vs.enabled=1) THEN COALESCE((SELECT MIN(COALESCE(v.price_cents,p.price_cents)) FROM shop_product_variants v WHERE v.product_id=p.id AND v.active=1),p.price_cents) ELSE p.price_cents END";
        $orders['price-low']=$price.',p.id';$orders['price-high']=$price.' DESC,p.id';
    }
    if(!$admin&&az_schema_version(az_db())>=66){$price=az_sale_sort_price_sql();$orders['price-low']=$price.',p.id';$orders['price-high']=$price.' DESC,p.id';}
    $q = az_db()->prepare('SELECT p.*,COALESCE(c.category,\'lifestyle\') AS category' . $from . ' ORDER BY ' . $orders[$sort] . ' LIMIT 24 OFFSET ' . (($page - 1) * 24));
    $q->execute($args); $rows = $q->fetchAll();
    if (!$admin) {
        $byId = array_column(az_shop_public_products(array_column($rows, 'id')), null, 'id');
        $rows = array_values(array_filter(array_map(static fn(array $row): ?array => $byId[$row['id']] ?? null, $rows)));
    }
    return ['products' => $rows, 'total' => $total, 'page' => $page, 'hasMore' => $page * 24 < $total,
        'category' => $category, 'search' => $search, 'sort' => $sort, 'state' => $state,'sale'=>$sale,'promotion'=>$promotion];
}

function az_shop_catalog_eligible_sql(PDO $db): string
{
    return "((p.checkout_mode<>'digital_card' AND (p.checkout_mode='stripe' OR p.checkout_url<>'' OR EXISTS(
        SELECT 1 FROM commerce_local_product_settings l WHERE l.product_id=p.id AND l.enabled=1)))
        OR (p.checkout_mode='digital_card' AND " . az_digital_catalog_sql($db) . "))";
}

function az_shop_store_counts(): array
{
    $q = az_db()->query("SELECT COALESCE(c.category,'lifestyle') AS category,COUNT(*) AS count
        FROM commerce_products p LEFT JOIN commerce_product_catalog c ON c.product_id=p.id
        WHERE p.state='active' AND " . az_shop_catalog_eligible_sql(az_db()) . "
        GROUP BY COALESCE(c.category,'lifestyle')");
    return array_column($q->fetchAll(), 'count', 'category');
}

function az_shop_buyer(): array
{
    $user = az_account_user((int)($_SESSION['user_id'] ?? 0));
    $passwordValid = true;
    if ($user && az_schema_version(az_db()) >= 60) {
        $q = az_db()->prepare('SELECT password_version FROM users WHERE id=?'); $q->execute([$user['id']]);
        $passwordValid = (int)$q->fetchColumn() === (int)($_SESSION['password_version'] ?? 1);
    }
    if (!$user || $user['status'] !== 'active' || !$passwordValid) {
        throw new AzHttpError(401, 'Sign in or create an account to check out.', 'authentication_required');
    }
    return $user;
}

function az_shop_checkout_path(array $body): string
{
    $id = is_string($body['productId'] ?? null) && az_valid_id($body['productId']) ? $body['productId'] : '';
    $query = ['id' => $id, 'quantity' => max(1, min(10, (int)($body['quantity'] ?? 1)))];
    foreach (['channel', 'videoId', 'promotionId', 'roomId','variantId','printEdition','digitalEdition'] as $key) {
        $value = $body[$key] ?? '';
        if (is_string($value) && ($key === 'channel' ? in_array($value, ['shop', 'video', 'live'], true) : az_valid_id($value))) $query[$key] = $value;
    }
    return 'shop-checkout.php?' . http_build_query($query);
}

/** Authentication redirects are restricted to known routes and parameters. */
function az_shop_auth_return(mixed $value): string
{
    if (!is_string($value) || strlen($value) > 800 || preg_match('/[\x00-\x20\\\\]/', $value)) return '';
    if ($value === 'live.php') return 'live.php';
    $url = parse_url($value);
    if (!is_array($url) || array_diff(array_keys($url), ['path', 'query']) || !in_array($url['path'] ?? '', ['user.php','wishlist.php','shop-product.php','shop-checkout.php', 'shop-orders.php', 'cart.php','shop-cart-order.php','shop-notifications.php','my-digital-cards.php','club-digital-card.php','digital-gifts.php'], true)) return '';
    parse_str($url['query'] ?? '', $query);
    if ($url['path'] === 'user.php') {
        $id = filter_var($query['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id ? 'user.php?id=' . $id : '';
    }
    if ($url['path'] === 'wishlist.php') return 'wishlist.php' . (($query['list'] ?? '') === 'model' ? '?list=model' : '');
    if ($url['path'] === 'shop-product.php') {
        if (!is_string($query['id'] ?? null) || !az_valid_id($query['id'])) return '';
        return 'shop-product.php?id=' . $query['id']
            . (is_string($query['variantId'] ?? null) && az_valid_id($query['variantId']) ? '&variantId=' . $query['variantId'] : '')
            . (is_string($query['printEdition'] ?? null) && az_valid_id($query['printEdition']) ? '&printEdition=' . $query['printEdition'] : '')
            . (is_string($query['digitalEdition'] ?? null) && az_valid_id($query['digitalEdition']) ? '&digitalEdition=' . $query['digitalEdition'] : '');
    }
    if($url['path']==='my-digital-cards.php')return 'my-digital-cards.php';
    if($url['path']==='digital-gifts.php'){
        $safe=[];
        if(is_string($query['view']??null)&&in_array($query['view'],['deliveries','occasions','thanks'],true))$safe['view']=$query['view'];
        if(is_string($query['card']??null)&&az_valid_id($query['card']))$safe['card']=$query['card'];
        return 'digital-gifts.php'.($safe?'?'.http_build_query($safe):'');
    }
    if($url['path']==='club-digital-card.php')return is_string($query['id']??null)&&az_valid_id($query['id'])?'club-digital-card.php?id='.$query['id']:'';
    if($url['path']==='shop-notifications.php')return 'shop-notifications.php';
    if($url['path']==='shop-cart-order.php')return isset($query['id'])&&is_string($query['id'])&&az_valid_id($query['id'])?'shop-cart-order.php?id='.$query['id']:'';
    if ($url['path'] === 'cart.php') return 'cart.php';
    if ($url['path'] === 'shop-orders.php') {
        return isset($query['checkout']) && is_string($query['checkout']) && az_valid_id($query['checkout']) ? 'shop-orders.php?checkout=' . $query['checkout'] : 'shop-orders.php';
    }
    if (!is_string($query['id'] ?? null) || !az_valid_id($query['id'])) return '';
    return az_shop_checkout_path(['productId' => $query['id']] + $query);
}

function az_shop_price_input(mixed $value): int
{
    if (!is_string($value) || !preg_match('/\A([0-9]{1,7})(?:\.([0-9]{1,2}))?\z/D', trim($value), $parts)) {
        throw new AzHttpError(400, 'Enter a dollar amount with at most two decimal places.', 'invalid_price');
    }
    return (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
}

function az_shop_admin_mutate(array $actor, string $action, array $body): array
{
    $fresh = az_account_user((int)$actor['id']);
    if (!$fresh) throw new AzHttpError(403, 'Administrator access required.', 'role_required');
    az_shop_admin($fresh);
    $token = az_text($body['requestToken'] ?? '', 32, 'Request token');
    if (!az_valid_id($token)) throw new AzHttpError(400, 'Reload this form before trying again.', 'invalid_request');
    unset($body['csrf'], $body['requestToken']);
    $fingerprint = hash('sha256', json_encode([$action, $body], JSON_THROW_ON_ERROR));
    $db = az_db();
    return az_creator_club_write($db, function () use ($db, $fresh, $action, $body, $token, $fingerprint): array {
        $q = $db->prepare('SELECT * FROM shop_admin_requests WHERE actor_id=? AND request_token=?'); $q->execute([$fresh['id'], $token]);
        if ($receipt = $q->fetch()) {
            if (!hash_equals($receipt['fingerprint'], $fingerprint)) throw new AzHttpError(409, 'This request was used for another change.', 'request_conflict');
            return json_decode($receipt['result_json'], true, 16, JSON_THROW_ON_ERROR);
        }
        if ($action === 'product') $result = az_shop_admin_product_save($fresh, $body);
        elseif ($action === 'category') $result = az_shop_category_save($body);
        elseif ($action === 'starters') $result = az_shop_import_starters($db, (int)$fresh['id']);
        elseif ($action === 'coupon') $result = az_coupon_save($fresh, $body);
        elseif ($action === 'sale') $result = az_sale_save($fresh, $body);
        else throw new AzHttpError(400, 'Choose a valid catalog action.', 'invalid_action');
        $db->prepare('INSERT INTO shop_admin_requests(actor_id,request_token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')
            ->execute([$fresh['id'], $token, $fingerprint, json_encode($result, JSON_THROW_ON_ERROR), az_now()]);
        return $result;
    });
}

function az_shop_admin_product_save(array $actor, array $body): array
{
    $result = az_commerce_product_save($actor, $body);
    $catalog = ['productId' => $result['id'], 'category' => $body['category'] ?? 'other', 'tagline' => $body['tagline'] ?? '',
        'featured' => az_bool($body['featured'] ?? false, 'Featured'), 'revision' => az_integer($body['catalogRevision'] ?? 0, 0, PHP_INT_MAX, 'Catalog revision')];
    $old = az_db()->prepare('SELECT component_id FROM commerce_bundle_components WHERE bundle_id=? ORDER BY position'); $old->execute([$result['id']]);
    $catalog['components'] = $old->fetchAll(PDO::FETCH_COLUMN);
    az_shop_catalog_save($actor, $catalog);
    if (array_key_exists('creativeCardId', $body)) az_creative_link_product($result['id'], $body['creativeCardId']);
    return $result;
}

function az_shop_category_save(array $body): array
{
    $slug = az_text($body['slug'] ?? '', 24, 'Category slug');
    if (!preg_match('/\A[a-z][a-z0-9-]{0,23}\z/D', $slug) || $slug === 'all') throw new AzHttpError(400, 'Use a category slug with lowercase letters, numbers or dashes.', 'invalid_category');
    $name = az_text($body['name'] ?? '', 60, 'Category name');
    if ($name === '') throw new AzHttpError(400, 'Enter a category name.', 'invalid_category');
    $revision = az_integer($body['revision'] ?? 0, 0, PHP_INT_MAX, 'Category revision');
    $order = az_integer($body['sortOrder'] ?? 0, 0, 1000, 'Category order');
    $active = az_bool($body['active'] ?? false, 'Visible category') ? 1 : 0;
    if ($revision === 0) {
        if (count(az_shop_category_rows()) >= 50) throw new AzHttpError(400, 'Use up to 50 categories.', 'category_limit');
        $q = az_db()->prepare('SELECT 1 FROM shop_categories WHERE slug=?'); $q->execute([$slug]);
        if ($q->fetchColumn()) throw new AzHttpError(409, 'This category slug already exists.', 'revision_conflict');
        az_db()->prepare('INSERT INTO shop_categories(slug,name,active,sort_order,updated_at) VALUES(?,?,?,?,?)')->execute([$slug, $name, $active, $order, az_now()]);
    } else {
        $q = az_db()->prepare('UPDATE shop_categories SET name=?,active=?,sort_order=?,revision=revision+1,updated_at=? WHERE slug=? AND revision=?');
        $q->execute([$name, $active, $order, az_now(), $slug, $revision]);
        if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This category changed. Reload before saving.', 'revision_conflict');
    }
    $home = az_shop_homepage_state();
    foreach (['draft_json', 'published_json'] as $key) {
        $home[$key]['categoryCards'][$slug] = ['title' => $name, 'image' => $home[$key]['categoryCards'][$slug]['image'] ?? 'default'];
        $home[$key]['categories'][$slug] = (bool)$active;
        $home[$key]['categoryOrder'] = array_column(az_shop_category_rows(), 'slug');
    }
    az_db()->prepare('UPDATE shop_homepage_settings SET draft_json=?,published_json=?,revision=revision+1,updated_at=? WHERE id=1')
        ->execute([json_encode($home['draft_json'], JSON_THROW_ON_ERROR), json_encode($home['published_json'], JSON_THROW_ON_ERROR), az_now()]);
    return ['slug' => $slug, 'revision' => $revision + 1];
}
