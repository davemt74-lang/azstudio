<?php
declare(strict_types=1);
$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root . '/.shop-hero-test-copy')) throw new RuntimeException('A marked disposable application is required.');
require $root . '/includes/bootstrap.php';
$db = az_db();
foreach ([100 => 'admin', 101 => 'model', 102 => 'customer', 103 => 'fan'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id, 'Store ' . $role, 'store-' . $id . '@example.invalid', password_hash('fixture-only-password', PASSWORD_DEFAULT), az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$home = az_shop_homepage_default(); $home['sampleEnabled'] = true;
$db->prepare('UPDATE shop_homepage_settings SET draft_json=?,published_json=? WHERE id=1')->execute([json_encode($home), json_encode($home)]);
$db->exec('UPDATE studio_schema SET version=59'); az_upgrade_shop_store_schema($db);
for ($index = 0; $index < 55; $index++) {
    $id = az_id();
    $db->prepare("INSERT INTO commerce_products(id,owner_id,title,description,price_cents,checkout_mode,state,created_at,updated_at) VALUES(?,100,?,'Catalog acceptance product',?,'stripe','active',?,?)")->execute([$id, sprintf('Catalog item %02d', $index), 1000 + $index, az_now(), az_now()]);
    $db->prepare("INSERT INTO commerce_product_catalog(product_id,category,updated_at) VALUES(?,'fitness',?)")->execute([$id, az_now()]);
}
file_put_contents($root . '/_store-fixture-login.php', <<<'PHP'
<?php
if (!is_file(__DIR__ . '/.shop-hero-test-copy') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(404); exit; }
require __DIR__ . '/includes/bootstrap.php';
$id = (int)($_GET['id'] ?? 0);
if (!in_array($id, [100,101,102,103], true)) { http_response_code(404); exit; }
az_login_user(az_account_user($id)); http_response_code(204);
PHP);
// A provider transport exists only in this marked test copy; production never
// accepts a browser-supplied transport or a fake payment event.
$stripePath = $root . '/includes/commerce-stripe.php';
$source = file_get_contents($stripePath);
$source = str_replace("if(PHP_SAPI==='cli' && isset(\$GLOBALS['az_stripe_test_transport'])", "if(in_array(PHP_SAPI,['cli','cli-server'],true) && isset(\$GLOBALS['az_stripe_test_transport'])", $source);
file_put_contents($stripePath, $source);
file_put_contents($root . '/includes/bootstrap.php', <<<'PHP'

if (is_file(AZ_ROOT . '/.shop-hero-test-copy')) {
    $GLOBALS['az_stripe_test_transport'] = static fn(array $data, string $id): array => [
        'id' => 'cs_test_' . $id, 'url' => 'https://checkout.stripe.com/c/pay/' . $id];
}
PHP, FILE_APPEND);
echo json_encode(['hoodie' => substr(hash('sha256', 'azstudio-starter-v1:demo-hoodie'), 0, 32)]);
