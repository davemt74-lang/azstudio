<?php
declare(strict_types=1);

function az_upgrade_shop_option_style_schema(PDO $db): void
{
    if (az_schema_version($db) < 69 || az_schema_version($db) >= 70) return;
    az_prepare_storage(); $lock = fopen(AZ_STORAGE.'/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Product option display upgrade unavailable.');
    try {
        if (az_schema_version($db) >= 70) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_variant_presentation (
            variant_id CHAR(32) PRIMARY KEY, color_hex VARCHAR(7) NOT NULL DEFAULT '', image_id CHAR(32) NULL,
            updated_by $uid NOT NULL, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(variant_id) REFERENCES shop_product_variants(id) ON DELETE CASCADE,
            FOREIGN KEY(image_id) REFERENCES commerce_product_images(id) ON DELETE SET NULL,
            FOREIGN KEY(updated_by) REFERENCES users(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS shop_product_size_guides (
            product_id CHAR(32) PRIMARY KEY, guide_text TEXT NOT NULL, updated_by $uid NOT NULL, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id) ON DELETE CASCADE,
            FOREIGN KEY(updated_by) REFERENCES users(id))$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=70 WHERE id=1'); $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

/** Stored in the same transaction and revision as the SKU. */
function az_variant_presentation_save(array $actor, string $variantId, string $productId, array $body): void
{
    if (!array_key_exists('colorHex', $body) && !array_key_exists('imageId', $body)) return;
    if (az_schema_version(az_db()) < 70) throw new AzHttpError(503, 'Upgrade the product options display first.', 'upgrade_required');
    $old = az_variant_row($variantId);
    $color = strtolower(az_text($body['colorHex'] ?? $old['color_hex'] ?? '', 7, 'Swatch color'));
    if ($color !== '' && !preg_match('/\A#[a-f0-9]{6}\z/D', $color)) throw new AzHttpError(400, 'Use a six-digit hex color such as #ac285e, or leave it blank.', 'invalid_swatch_color');
    $image = az_text($body['imageId'] ?? $old['image_id'] ?? '', 32, 'Option photo');
    if ($image !== '') {
        if (!az_valid_id($image)) throw new AzHttpError(400, 'Choose one of this product’s photos.', 'invalid_option_photo');
        $q = az_db()->prepare('SELECT 1 FROM commerce_product_images WHERE id=? AND product_id=?'); $q->execute([$image, $productId]);
        if (!$q->fetchColumn()) throw new AzHttpError(400, 'Choose one of this product’s photos.', 'invalid_option_photo');
    }
    $q = az_db()->prepare('SELECT 1 FROM shop_variant_presentation WHERE variant_id=?'); $q->execute([$variantId]);
    if ($q->fetchColumn()) az_db()->prepare('UPDATE shop_variant_presentation SET color_hex=?,image_id=?,updated_by=?,updated_at=? WHERE variant_id=?')->execute([$color, $image ?: null, $actor['id'], az_now(), $variantId]);
    else az_db()->prepare('INSERT INTO shop_variant_presentation(variant_id,color_hex,image_id,updated_by,updated_at) VALUES(?,?,?,?,?)')->execute([$variantId, $color, $image ?: null, $actor['id'], az_now()]);
}

function az_variant_size_guide(string $productId): string
{
    if (az_schema_version(az_db()) < 70) return '';
    $q = az_db()->prepare('SELECT guide_text FROM shop_product_size_guides WHERE product_id=?'); $q->execute([$productId]);
    return (string)($q->fetchColumn() ?: '');
}

function az_variant_size_guide_save(array $actor, string $productId, mixed $input): void
{
    $guide = az_text($input, 2000, 'Size guide');
    if (az_schema_version(az_db()) < 70) throw new AzHttpError(503, 'Upgrade the product options display first.', 'upgrade_required');
    $q = az_db()->prepare('SELECT 1 FROM shop_product_size_guides WHERE product_id=?'); $q->execute([$productId]);
    if ($q->fetchColumn()) az_db()->prepare('UPDATE shop_product_size_guides SET guide_text=?,updated_by=?,updated_at=? WHERE product_id=?')->execute([$guide, $actor['id'], az_now(), $productId]);
    else az_db()->prepare('INSERT INTO shop_product_size_guides(product_id,guide_text,updated_by,updated_at) VALUES(?,?,?,?)')->execute([$productId, $guide, $actor['id'], az_now()]);
}

function az_variant_image(array $variant, array $images): ?array
{
    foreach ($images as $image) if ($image['id'] === ($variant['image_id'] ?? '')) return $image;
    return null;
}
