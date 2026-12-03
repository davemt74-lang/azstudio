<?php
declare(strict_types=1);

function az_upgrade_shop_badges_schema(PDO $db): void
{
    if (az_schema_version($db) < 68 || az_schema_version($db) >= 69) return;
    az_prepare_storage(); $lock = fopen(AZ_STORAGE.'/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Product badge upgrade lock unavailable.');
    try {
        if (az_schema_version($db) >= 69) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_product_badges (
            product_id CHAR(32) PRIMARY KEY, config_json TEXT NOT NULL, updated_by $uid NOT NULL, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id) ON DELETE CASCADE, FOREIGN KEY(updated_by) REFERENCES users(id))$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=69 WHERE id=1'); $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

function az_shop_badge_types(): array
{
    return ['none' => 'No badge', 'best-seller' => 'Best Seller', 'new' => 'New', 'limited' => 'Limited Edition', 'exclusive' => 'Exclusive', 'custom' => 'Custom label'];
}
function az_shop_badge_shapes(): array { return ['circle' => 'Circle', 'square' => 'Square', 'banner' => 'Banner', 'pill' => 'Rounded tag']; }
function az_shop_badge_colors(): array { return ['rose' => 'Rose', 'ink' => 'Black', 'gold' => 'Gold', 'white' => 'White']; }
function az_shop_badge_defaults(): array
{
    return ['position' => 'top-left', 'size' => 'medium', 'saleMode' => 'savings', 'saleShape' => 'banner', 'saleColor' => 'rose', 'items' => []];
}

function az_shop_badge_config(mixed $input): array
{
    if (!is_array($input)) throw new AzHttpError(400, 'Choose valid product badges.', 'invalid_badges');
    $defaults = az_shop_badge_defaults(); $input = array_replace($defaults, $input);
    $config = ['position' => az_enum($input['position'], ['top-left','top-right','bottom-left','bottom-right'], 'Badge position'),
        'size' => az_enum($input['size'], ['small','medium','large'], 'Badge size'),
        'saleMode' => az_enum($input['saleMode'], ['hidden','sale','savings'], 'Automatic sale badge'),
        'saleShape' => az_enum($input['saleShape'], array_keys(az_shop_badge_shapes()), 'Sale badge shape'),
        'saleColor' => az_enum($input['saleColor'], array_keys(az_shop_badge_colors()), 'Sale badge color'), 'items' => []];
    if (!is_array($input['items']) || count($input['items']) > 3) throw new AzHttpError(400, 'Use up to three custom product badges.', 'badge_limit');
    $seen = [];
    foreach ($input['items'] as $item) {
        if (!is_array($item)) throw new AzHttpError(400, 'Choose valid badge settings.', 'invalid_badges');
        $type = az_enum($item['type'] ?? 'none', array_keys(az_shop_badge_types()), 'Badge label');
        if ($type === 'none') continue;
        $text = $type === 'custom' ? az_text($item['text'] ?? '', 112, 'Custom badge label') : '';
        if ($type === 'custom' && ($text === '' || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > 28 || preg_match('/[\x00-\x1f\x7f]/u', $text))) throw new AzHttpError(400, 'Use a custom badge label of 1–28 characters on one line.', 'invalid_badge_label');
        $identity = $type === 'custom' ? 'custom:'.mb_strtolower($text) : $type;
        if (isset($seen[$identity])) throw new AzHttpError(400, 'Choose each badge label once.', 'duplicate_badge');
        $seen[$identity] = true;
        $config['items'][] = ['type' => $type, 'text' => $text,
            'shape' => az_enum($item['shape'] ?? 'pill', array_keys(az_shop_badge_shapes()), 'Badge shape'),
            'color' => az_enum($item['color'] ?? 'rose', array_keys(az_shop_badge_colors()), 'Badge color')];
    }
    return $config;
}

/** Fetch one batch for a catalog page, rather than one query per product. */
function az_shop_badge_configs(array $ids): array
{
    $ids = array_values(array_unique(array_filter($ids, static fn($id): bool => is_string($id) && az_valid_id($id))));
    if (!$ids || az_schema_version(az_db()) < 69) return [];
    $configs = [];
    foreach (array_chunk($ids, 200) as $chunk) {
        $q = az_db()->prepare('SELECT product_id,config_json FROM shop_product_badges WHERE product_id IN ('.implode(',', array_fill(0, count($chunk), '?')).')');
        $q->execute($chunk);
        foreach ($q->fetchAll() as $row) {
            try { $configs[$row['product_id']] = az_shop_badge_config(json_decode($row['config_json'], true, 12, JSON_THROW_ON_ERROR)); }
            catch (Throwable $error) { $configs[$row['product_id']] = az_shop_badge_defaults(); }
        }
    }
    return $configs;
}
function az_shop_badge_settings(string $id): array { return az_shop_badge_configs([$id])[$id] ?? az_shop_badge_defaults(); }

/** Called inside the existing atomic product/catalog save. */
function az_shop_badges_save(array $actor, string $id, mixed $input): void
{
    az_shop_admin(az_feed_engagement_actor($actor));
    $config = az_shop_badge_config($input);
    if (az_schema_version(az_db()) < 69) throw new AzHttpError(503, 'Product badges need the current database upgrade.', 'upgrade_required');
    az_commerce_row($id);
    $q = az_db()->prepare('SELECT 1 FROM shop_product_badges WHERE product_id=?'); $q->execute([$id]);
    $json = json_encode($config, JSON_THROW_ON_ERROR);
    if ($q->fetchColumn()) az_db()->prepare('UPDATE shop_product_badges SET config_json=?,updated_by=?,updated_at=? WHERE product_id=?')->execute([$json, $actor['id'], az_now(), $id]);
    else az_db()->prepare('INSERT INTO shop_product_badges(product_id,config_json,updated_by,updated_at) VALUES(?,?,?,?)')->execute([$id, $json, $actor['id'], az_now()]);
}

/** Percentages round down so a badge never promises more than the real saving. */
function az_shop_badge_savings(array $quotes): array
{
    $percents = []; $hasSale = false; $allSale = (bool)$quotes;
    foreach ($quotes as $quote) {
        $regular = (int)($quote['regularCents'] ?? 0); $unit = (int)($quote['unitCents'] ?? 0);
        $discounted = !empty($quote['sale']) && $regular > 0 && $unit >= 0 && $unit < $regular;
        $hasSale = $hasSale || $discounted; $allSale = $allSale && $discounted;
        $percents[] = $discounted ? intdiv(($regular - $unit) * 100, $regular) : 0;
    }
    $min = $percents ? min($percents) : 0; $max = $percents ? max($percents) : 0;
    $label = 'On Sale';
    if ($hasSale && $allSale && $min === $max) $label = $max > 0 ? 'Save '.$max.'%' : 'Save <1%';
    elseif ($max > 0) $label = 'Up to '.$max.'% off';
    return ['hasSale' => $hasSale, 'min' => $min, 'max' => $max, 'label' => $label];
}

function az_shop_badge_items(array $product, ?array $config = null): array
{
    $config ??= $product['badgeSettings'] ?? az_shop_badge_defaults();
    $items = [];
    foreach ($config['items'] as $item) {
        if ($item['type'] === 'none') continue;
        $items[] = ['type' => $item['type'], 'label' => $item['type'] === 'custom' ? $item['text'] : az_shop_badge_types()[$item['type']], 'shape' => $item['shape'], 'color' => $item['color']];
    }
    $saving = $product['badgeSavings'] ?? az_shop_badge_savings([['regularCents' => $product['regularPriceCents'] ?? 0, 'unitCents' => $product['priceCents'] ?? 0, 'sale' => $product['sale'] ?? null]]);
    if ($config['saleMode'] !== 'hidden' && ($product['checkoutMode'] ?? '') === 'stripe' && $saving['hasSale']) {
        $items[] = ['type' => 'automatic-sale', 'label' => $config['saleMode'] === 'sale' ? 'On Sale' : $saving['label'], 'shape' => $config['saleShape'], 'color' => $config['saleColor']];
    }
    return $items;
}

function az_render_shop_badges(array $product, ?array $config = null): void
{
    $config ??= $product['badgeSettings'] ?? az_shop_badge_defaults();
    $items = az_shop_badge_items($product, $config); if (!$items) return;
    ?><div class="azh-product-badges azh-product-badges--<?= az_h($config['size']) ?>" data-product-badges data-position="<?= az_h($config['position']) ?>" aria-label="Product badges"><?php foreach ($items as $item): ?><span class="azh-product-badge azh-product-badge--<?= az_h($item['shape']) ?> azh-product-badge--<?= az_h($item['color']) ?><?= mb_strlen($item['label']) > 18 ? ' azh-product-badge--long' : '' ?>" data-product-badge="<?= az_h($item['type']) ?>"><?= az_h($item['label']) ?></span><?php endforeach; ?></div><?php
}
