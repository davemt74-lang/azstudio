<?php
declare(strict_types=1);

function az_upgrade_shop_category_pages_schema(PDO $db): void
{
    if (az_schema_version($db) < 66 || az_schema_version($db) >= 67) return;
    az_prepare_storage(); $lock = fopen(AZ_STORAGE.'/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Category upgrade lock unavailable.');
    try {
        if (az_schema_version($db) >= 67) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS shop_category_headers (
            category_slug VARCHAR(24) PRIMARY KEY,description VARCHAR(600) NOT NULL DEFAULT '',
            image_id CHAR(32) NULL UNIQUE,storage_name VARCHAR(80) NULL,mime_type VARCHAR(32) NULL,
            alt_text VARCHAR(180) NOT NULL DEFAULT '',width INTEGER NULL,height INTEGER NULL,
            updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(category_slug) REFERENCES shop_categories(slug) ON DELETE CASCADE)$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=67 WHERE id=1'); $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

function az_shop_category_details(string $slug, bool $public = true): array
{
    if (!preg_match('/\A[a-z][a-z0-9-]{0,23}\z/D', $slug)) throw new AzHttpError(404, 'Collection unavailable.', 'not_found');
    $q = az_db()->prepare('SELECT c.*,h.description,h.image_id,h.storage_name,h.mime_type,h.alt_text,h.width,h.height
        FROM shop_categories c LEFT JOIN shop_category_headers h ON h.category_slug=c.slug WHERE c.slug=?');
    $q->execute([$slug]); $row = $q->fetch();
    if (!$row) throw new AzHttpError(404, 'Collection unavailable.', 'not_found');
    if ($public) {
        $layout = az_shop_homepage_public();
        if (!$layout['storeEnabled'] || !az_shop_category_enabled($slug, $layout)) throw new AzHttpError(404, 'Collection unavailable.', 'not_found');
    }
    $row['description'] = $row['description'] ?? '';
    return $row;
}

function az_shop_category_url(string $slug, array $filters = []): string
{
    return 'shop-category.php?'.http_build_query(['category' => $slug] + array_intersect_key($filters, array_flip(['q', 'sort', 'sale', 'page'])));
}

function az_shop_category_images_dir(): string
{
    az_prepare_storage(); $dir = AZ_STORAGE.'/category-images';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Category image storage unavailable.');
    if (!is_file($dir.'/.htaccess')) file_put_contents($dir.'/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n", LOCK_EX);
    return $dir;
}

/** Header changes share the category revision with name/visibility changes. */
function az_shop_category_header_save(array $actor, string $action, array $body, array $file = []): void
{
    $fresh = az_account_user((int)$actor['id']);
    if (!$fresh) throw new AzHttpError(403, 'Administrator access required.', 'role_required');
    az_shop_admin($fresh);
    if (!in_array($action, ['uploadHeader', 'saveHeader', 'removeHeader'], true)) throw new AzHttpError(400, 'Unknown category action.', 'invalid_action');
    $slug = az_text($body['slug'] ?? '', 24, 'Category');
    $row = az_shop_category_details($slug, false);
    $revision = az_integer($body['revision'] ?? 0, 1, PHP_INT_MAX, 'Category revision');
    if ($revision !== (int)$row['revision']) throw new AzHttpError(409, 'This category changed. Reload before saving.', 'revision_conflict');
    $description = $action === 'removeHeader' ? $row['description'] : az_text($body['description'] ?? '', 600, 'Category description');
    $alt = $action === 'removeHeader' ? '' : az_text($body['altText'] ?? $row['name'], 180, 'Image description');
    $image = array_intersect_key($row, array_flip(['image_id', 'storage_name', 'mime_type', 'width', 'height']));
    $newPath = null;
    if ($action === 'uploadHeader') {
        if ($alt === '') throw new AzHttpError(400, 'Describe the category header image.', 'invalid_alt');
        $check = az_shop_image_input_check($file); $id = az_id(); $name = $id.'.'.$check['ext'];
        $newPath = az_shop_category_images_dir().'/'.$name;
        if (!move_uploaded_file($file['tmp_name'], $newPath)) throw new RuntimeException('Could not store category image.');
        chmod($newPath, 0600);
        $image = ['image_id' => $id, 'storage_name' => $name, 'mime_type' => $check['mime'], 'width' => $check['width'], 'height' => $check['height']];
    } elseif ($action === 'removeHeader') $image = array_fill_keys(array_keys($image), null);
    if ($image['image_id'] && $alt === '') throw new AzHttpError(400, 'Describe the category header image.', 'invalid_alt');
    try {
        az_creator_club_write(az_db(), static function () use ($slug, $revision, $description, $alt, $image): array {
            $db = az_db();
            $q = $db->prepare('UPDATE shop_categories SET revision=revision+1,updated_at=? WHERE slug=? AND revision=?');
            $q->execute([az_now(), $slug, $revision]);
            if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This category changed. Reload before saving.', 'revision_conflict');
            $q = $db->prepare('SELECT 1 FROM shop_category_headers WHERE category_slug=?'); $q->execute([$slug]);
            if (!$q->fetchColumn()) $db->prepare('INSERT INTO shop_category_headers(category_slug,updated_at) VALUES(?,?)')->execute([$slug, az_now()]);
            $db->prepare('UPDATE shop_category_headers SET description=?,image_id=?,storage_name=?,mime_type=?,alt_text=?,width=?,height=?,updated_at=? WHERE category_slug=?')
                ->execute([$description, $image['image_id'], $image['storage_name'], $image['mime_type'], $image['image_id'] ? $alt : '', $image['width'], $image['height'], az_now(), $slug]);
            return [];
        });
    } catch (Throwable $error) { if ($newPath) @unlink($newPath); throw $error; }
    if ($row['storage_name'] && $row['storage_name'] !== $image['storage_name']) @unlink(az_shop_category_images_dir().'/'.$row['storage_name']);
}

function az_shop_category_image_access(string $id, ?array $actor = null): array
{
    if (!az_is_installed() || !az_valid_id($id)) throw new AzHttpError(404, 'Image unavailable.', 'not_found');
    $q = az_db()->prepare('SELECT category_slug FROM shop_category_headers WHERE image_id=?'); $q->execute([$id]);
    $slug = $q->fetchColumn(); if (!$slug) throw new AzHttpError(404, 'Image unavailable.', 'not_found');
    $admin = $actor && ($actor['status'] ?? '') === 'active' && az_has_role($actor, 'admin');
    return az_shop_category_details($slug, !$admin);
}

function az_render_shop_category_header(array $category, array $layout): void
{
    $image = $category['image_id'] ? 'shop-category-media.php?id='.$category['image_id'] : az_shop_homepage_category_image_src($category['slug'], $layout['categoryCards'][$category['slug']]['image'] ?? 'default');
    ?>
    <section class="azh-shop-section azh-shop-category-hero" data-category-header="<?= az_h($category['slug']) ?>" aria-labelledby="azh-category-title">
      <div class="azh-shop-category-copy"><nav aria-label="Breadcrumb"><a href="<?= az_h(az_url('shop.php')) ?>">Shop</a><span aria-hidden="true">/</span><span aria-current="page"><?= az_h($category['name']) ?></span></nav><p class="azh-shop-kicker">THE AZHOTTIE COLLECTION</p><h1 id="azh-category-title"><?= az_h($category['name']) ?></h1><?php if ($category['description'] !== ''): ?><p class="azh-shop-category-description"><?= nl2br(az_h($category['description'])) ?></p><?php endif; ?></div>
      <?php if ($image !== ''): ?><div class="azh-shop-category-photo"><img src="<?= az_h(az_url($image)) ?>" alt="<?= az_h($category['image_id'] ? $category['alt_text'] : '') ?>" fetchpriority="high"></div><?php endif; ?>
    </section>
    <?php
}
