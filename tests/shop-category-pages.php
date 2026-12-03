<?php
declare(strict_types=1);
require __DIR__.'/header-cart.php';
require_once __DIR__.'/../includes/shop-homepage-view.php';
$checks = 0; $_SESSION = ['user_id' => 1, 'password_version' => 1];
function category_error(callable $fn, int $status): void {
    try { $fn(); } catch (AzHttpError $error) { hc_ok($error->status === $status, 'Expected '.$status.', received '.$error->status); return; }
    throw new RuntimeException('Expected category rejection '.$status);
}
$before = $db->query('SELECT id,price_cents FROM commerce_products ORDER BY id')->fetchAll();
$db->exec('DROP TABLE shop_category_headers'); $db->exec('UPDATE studio_schema SET version=66 WHERE id=1');
az_upgrade_shop_category_pages_schema($db);
hc_ok(az_schema_version($db) === 67 && $db->query('SELECT id,price_cents FROM commerce_products ORDER BY id')->fetchAll() === $before, 'Upgrade preserves product IDs and prices.');
az_upgrade_shop_category_pages_schema($db); hc_ok(az_schema_version($db) === 67, 'Category migration replays harmlessly.');
$category = az_shop_category_details('apparel');
hc_ok($category['description'] === '' && $category['image_id'] === null, 'Existing categories start without losing their names or visibility.');
category_error(fn() => az_shop_category_details('../storage'), 404);
category_error(fn() => az_shop_category_details('missing'), 404);
$body = ['slug' => 'apparel', 'revision' => $category['revision'], 'description' => 'Comfort & style <script>unsafe()</script>', 'altText' => 'Studio collection'];
category_error(fn() => az_shop_category_header_save(az_account_user(2), 'saveHeader', $body), 403);
category_error(fn() => az_shop_category_header_save(az_account_user(3), 'saveHeader', $body), 403);
category_error(fn() => az_shop_category_header_save($admin, 'uploadHeader', $body, ['error' => UPLOAD_ERR_NO_FILE]), 400);
az_shop_category_header_save($admin, 'saveHeader', $body);
$saved = az_shop_category_details('apparel');
hc_ok($saved['description'] === $body['description'] && (int)$saved['revision'] === (int)$category['revision'] + 1, 'Header text persists with the shared category revision.');
category_error(fn() => az_shop_category_header_save($admin, 'saveHeader', $body), 409);
category_error(fn() => az_shop_admin_mutate($admin, 'category', ['slug' => 'apparel', 'name' => 'Stale name', 'revision' => $category['revision'], 'active' => true, 'requestToken' => az_id()]), 409);
$newBody = array_replace($body, ['revision' => $saved['revision']]);
category_error(fn() => az_shop_category_header_save($admin, 'saveHeader', array_replace($newBody, ['description' => str_repeat('a', 601)])), 400);
ob_start(); az_render_shop_category_header($saved, az_shop_homepage_public()); $html = ob_get_clean();
hc_ok(str_contains($html, 'id="azh-category-title"') && str_contains($html, '>Clothing</h1>') && !str_contains($html, 'Breadcrumb') && !str_contains($html, 'unsafe()'), 'Category keeps an accessible name without a visible text or breadcrumb strip.');
$url = az_shop_category_url('apparel', ['q' => 'soft & cozy', 'sort' => 'price-low', 'page' => 2, 'preview' => 1, 'category' => 'fitness']);
parse_str(parse_url($url, PHP_URL_QUERY), $query);
hc_ok(parse_url($url, PHP_URL_PATH) === 'shop-category.php' && $query === ['category' => 'apparel', 'q' => 'soft & cozy', 'sort' => 'price-low', 'page' => '2'], 'Category URLs preserve supported filters and retain their own category.');
$rev = $saved['revision'];
az_shop_admin_mutate($admin, 'category', ['slug' => 'apparel', 'name' => 'Clothing', 'revision' => $rev, 'active' => false, 'requestToken' => az_id()]);
category_error(fn() => az_shop_category_details('apparel'), 404);
hc_ok(az_shop_category_details('apparel', false)['description'] === $body['description'], 'Staff can edit a hidden header without making it public.');
$row = az_shop_category_details('apparel', false);
category_error(fn() => az_shop_category_header_save($admin, 'saveHeader', $newBody), 409);
az_shop_admin_mutate($admin, 'category', ['slug' => 'apparel', 'name' => 'Studio clothing', 'revision' => $row['revision'], 'active' => true, 'requestToken' => az_id()]);
hc_ok(az_shop_category_details('apparel')['name'] === 'Studio clothing' && az_shop_category_details('apparel')['description'] === $body['description'], 'Category renaming and visibility preserve its header.');
az_shop_admin_mutate($admin, 'category', ['slug' => 'new-collection', 'name' => 'New collection', 'revision' => 0, 'active' => true, 'requestToken' => az_id()]);
hc_ok(az_shop_category_details('new-collection')['name'] === 'New collection', 'New custom categories have dedicated pages too.');
hc_ok(az_shop_store_page(az_shop_homepage_public(), ['category' => 'new-collection'])['products'] === [], 'An empty category never falls back to unrelated products.');
echo 'Category page migration, permissions, text, visibility and revisions: '.$checks." checks passed.\n";
