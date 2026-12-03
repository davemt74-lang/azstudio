<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Run in an uninstalled checkout.');
session_id('azstudio-header-cart-tests'); session_start(); $_SESSION = []; $_COOKIE = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON'); $GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('header-cart-fixture-', 6)]; az_create_schema($db);
$checks = 0;
function hc_ok(bool $value, string $message): void { global $checks; if (!$value) throw new RuntimeException($message); ++$checks; }
foreach ([1 => 'admin', 2 => 'customer', 3 => 'model'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id, 'Member '.$id, 'header-'.$id.'@example.invalid', password_hash('fixture-password', PASSWORD_DEFAULT), az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$admin = az_account_user(1);
function hc_product(int $price = 1299): string {
    global $admin;
    return az_shop_admin_mutate($admin, 'product', ['title' => 'Header <script> item', 'description' => 'Cart preview acceptance', 'priceCents' => $price, 'checkoutMode' => 'stripe', 'state' => 'active', 'category' => 'apparel', 'catalogRevision' => 0, 'requestToken' => az_id(), 'fulfillmentSettings' => ['stockMode' => 'tracked', 'stockOnHand' => 100, 'stockRevision' => 0, 'shippingEnabled' => false]])['id'];
}
function hc_add(string $id, int $quantity = 1): void { az_cart_mutate('add', ['productId' => $id, 'quantity' => $quantity, 'requestToken' => az_id()]); }

$empty = az_header_cart_summary();
hc_ok($empty['quantity'] === 0 && $empty['items'] === [] && $empty['subtotalCents'] === 0, 'Empty cart summary is usable.');
hc_ok((int)$db->query('SELECT COUNT(*) FROM shop_carts')->fetchColumn() === 0 && $_COOKIE === [], 'Summary reads create no carts or guest cookies.');
$first = hc_product(); $second = hc_product(2500); hc_add($first, 2); hc_add($second);
$guest = az_cart_current(false); $cookie = $_COOKIE['azh_cart']; $revision = $guest['revision'];
$summary = az_header_cart_summary();
hc_ok($summary['quantity'] === 3 && $summary['lines'] === 2 && $summary['subtotalCents'] === 5098, 'Badge counts quantities and subtotal includes all lines.');
hc_ok(count($summary['items']) === 2 && array_sum(array_column($summary['items'], 'quantity')) === 3, 'Preview includes real cart quantities.');
hc_ok(!isset($summary['id'], $summary['cartId'], $summary['guest_hash']), 'Summary discloses no cart tokens or ownership data.');
hc_ok(az_cart_current(false)['revision'] === $revision && (int)$db->query('SELECT COALESCE(SUM(reserved),0) FROM commerce_product_fulfillment')->fetchColumn() === 0, 'Preview does not modify the cart or reserve inventory.');
$_COOKIE['azh_cart'] = str_repeat('f', 64);
hc_ok(az_header_cart_summary()['quantity'] === 0, 'Forged cookies cannot read a saved guest cart.'); $_COOKIE['azh_cart'] = $cookie;
$_SESSION = ['user_id' => 2, 'password_version' => 1];
hc_ok(az_header_cart_summary()['quantity'] === 0, 'Signed-in summary does not expose the independent guest cart before merge.');
az_cart_merge_after_login(); $owned = az_cart_current(false);
hc_ok(az_header_cart_summary()['quantity'] === 3, 'The normal sign-in merge supplies the same account cart to the preview.');
$_SESSION = ['user_id' => 3, 'password_version' => 1];
hc_ok(az_header_cart_summary()['items'] === [], 'Another account cannot read the buyer cart.');
$_SESSION = ['user_id' => 2, 'password_version' => 1];
$db->prepare('UPDATE commerce_products SET price_cents=1500,revision=revision+1 WHERE id=?')->execute([$first]);
hc_ok(az_header_cart_summary()['subtotalCents'] === 5500, 'Current catalog prices replace historical add-to-cart prices.');
$sale = az_shop_admin_mutate($admin, 'sale', ['title' => 'Header offer', 'description' => 'Current price acceptance', 'kind' => 'percent', 'valueAmount' => 1000, 'scope' => 'store', 'state' => 'published', 'showBanner' => false, 'showFeed' => false, 'requestToken' => az_id()]);
hc_ok(az_header_cart_summary()['subtotalCents'] === 4950, 'Preview uses current promotion prices from the normal cart view.');
$db->prepare("UPDATE commerce_products SET state='archived',revision=revision+1 WHERE id=?")->execute([$first]);
$unavailable = az_header_cart_summary();
hc_ok($unavailable['needsReview'] && $unavailable['subtotalCents'] === null && in_array(null, array_column($unavailable['items'], 'unitCents'), true), 'Unavailable products never display an old price as a current total.');
$db->prepare("UPDATE commerce_products SET state='active',revision=revision+1 WHERE id=?")->execute([$first]);
// A real guest/account merge can exceed the normal 50-line add limit.
for ($i = 0; $i < 49; ++$i) {
    $product = hc_product(1000);
    $db->prepare('INSERT INTO shop_cart_lines(id,cart_id,product_id,variant_key,quantity,title_seen,unit_seen,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([az_id(), $owned['id'], $product, '', 2, 'Merged item', 1000, az_now(), az_now()]);
}
$large = az_header_cart_summary();
hc_ok($large['lines'] === 51 && $large['quantity'] === 101 && count($large['items']) === 3, 'Preview stays bounded while badge includes every merged line.');
hc_ok($large['needsReview'] && $large['subtotalCents'] === null, 'A paginated cart cannot present the first page total as the whole subtotal.');
$_SESSION['password_version'] = 999;
try { az_header_cart_summary(); throw new RuntimeException('Revoked sessions must fail.'); }
catch (AzHttpError $e) { hc_ok($e->status === 401, 'Password changes invalidate access to the saved account cart.'); }
echo 'Header cart ownership, prices, promotions and bounded previews: '.$checks." checks passed.\n";
