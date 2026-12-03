<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shop-store-view.php';
if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Run the standalone shop tests from an uninstalled source checkout.');
session_id('azstudio-shop-store-tests'); session_start(); $_SESSION = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON'); $GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('shop-fixture-', 8)];
az_create_schema($db); $checks = 0; $files = [];
function store_ok(bool $ok, string $label): void { global $checks; if (!$ok) throw new RuntimeException($label); $checks++; }
function store_error(callable $fn, int $status): void { try { $fn(); } catch (AzHttpError $error) { store_ok($error->status === $status, 'Expected status ' . $status . ', got ' . $error->status . ': ' . $error->getMessage()); return; } throw new RuntimeException('Expected rejection ' . $status); }
foreach ([1 => 'admin', 2 => 'customer', 3 => 'fan'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id, 'Account ' . $id, 'shop-' . $id . '@example.invalid', password_hash('fixture-pass', PASSWORD_DEFAULT), az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$admin = az_account_user(1); $buyer = az_account_user(2); $other = az_account_user(3);
try {
    store_ok(az_schema_version($db) === 72, 'Fresh schema includes account-owned shopping.');
    $home = az_shop_homepage_default(); $home['heading'] = 'Preserved shop design'; $home['sampleEnabled'] = true; $home['featuredProductIds'] = ['demo-hoodie'];
    $db->prepare('UPDATE shop_homepage_settings SET draft_json=?,published_json=? WHERE id=1')->execute([json_encode($home), json_encode($home)]);
    $db->exec('UPDATE studio_schema SET version=59'); az_upgrade_shop_store_schema($db); az_upgrade_shop_store_schema($db);
    $products = az_shop_store_page(az_shop_homepage_public(), []);
    store_ok($products['total'] === 8 && count($products['products']) === 8, 'Upgrade converts eight samples into real database products.');
    $hoodie = substr(hash('sha256', 'azstudio-starter-v1:demo-hoodie'), 0, 32);
    store_ok(az_shop_product_available($hoodie)['title'] === 'AZHottie Crop Hoodie', 'Imported products have normal product identities.');
    store_ok(!az_shop_product_available($hoodie)['fulfillment']['inStock'], 'Starting stock is not invented.');
    store_ok(az_shop_homepage_state()['published_json']['heading'] === 'Preserved shop design' && !az_shop_homepage_state()['published_json']['sampleEnabled'], 'The design survives and public sample mode is removed.');
    store_ok(az_shop_homepage_state()['published_json']['featuredProductIds'] === [$hoodie], 'Curated sample references move to real products.');
    $image = az_shop_image_rows($hoodie)[0]; store_ok(az_shop_image_access($image['id'])['product_id'] === $hoodie, 'Imported image delivery uses product permissions.');
    $db->prepare('UPDATE commerce_products SET title=? WHERE id=?')->execute(['My edited hoodie', $hoodie]);
    store_ok(az_shop_import_starters($db, 1)['created'] === 0 && az_commerce_row($hoodie)['title'] === 'My edited hoodie', 'Import retries preserve edited products.');
    foreach ($db->query('SELECT storage_name FROM commerce_product_images')->fetchAll(PDO::FETCH_COLUMN) as $name) $files[] = az_shop_images_dir() . '/' . $name;
    store_ok(az_shop_store_page(az_shop_homepage_public(), ['category' => 'apparel'])['total'] === 2, 'Category filtering uses assigned product data.');
    for ($index = 0; $index < 55; $index++) {
        $id = az_id();
        $db->prepare("INSERT INTO commerce_products(id,owner_id,title,description,price_cents,checkout_mode,state,created_at,updated_at) VALUES(?,1,?,'Searchable catalog',?,'stripe','active',?,?)")->execute([$id, sprintf('Beyond catalog %02d', $index), 1000 + $index, az_now(), az_now()]);
        $db->prepare("INSERT INTO commerce_product_catalog(product_id,category,updated_at) VALUES(?,'fitness',?)")->execute([$id, az_now()]);
    }
    $ids = [];
    for ($page = 1; $page <= 3; $page++) {
        $result = az_shop_store_page(az_shop_homepage_public(), ['category' => 'fitness', 'q' => 'Beyond', 'sort' => 'price-low', 'page' => $page]);
        store_ok($result['total'] === 55 && count($result['products']) === ($page < 3 ? 24 : 7), 'Filtering and pagination reach products beyond the old catalog cap.');
        $ids = [...$ids, ...array_column($result['products'], 'id')];
    }
    store_ok(count(array_unique($ids)) === 55, 'Load more does not repeat product identities.');
    store_ok(az_shop_store_page(az_shop_homepage_public(), ['q' => '%'])['total'] === 0, 'Search treats wildcard characters literally.');
    store_error(fn() => az_shop_store_page(az_shop_homepage_public(), ['category' => 'unknown']), 404);
    $token = az_id();
    $payload = ['title' => 'Account purchase product', 'description' => 'A real catalog item', 'priceCents' => 1299, 'checkoutMode' => 'stripe', 'state' => 'active',
        'category' => 'apparel', 'tagline' => 'An original', 'catalogRevision' => 0, 'featured' => true, 'requestToken' => $token,
        'fulfillmentSettings' => ['stockMode' => 'tracked', 'stockOnHand' => 2, 'stockRevision' => 0, 'shippingEnabled' => false]];
    $created = az_shop_admin_mutate($admin, 'product', $payload);
    store_ok(az_shop_admin_mutate($admin, 'product', $payload) === $created, 'A retried product creation returns its original product.');
    store_error(fn() => az_shop_admin_mutate($admin, 'product', array_replace($payload, ['title' => 'Different request'])), 409);
    store_error(fn() => az_shop_admin_mutate($buyer, 'product', $payload), 403);
    $bad = array_replace($payload, ['id' => $created['id'], 'revision' => 1, 'priceCents' => 9999, 'catalogRevision' => 0, 'requestToken' => az_id()]);
    store_error(fn() => az_shop_admin_mutate($admin, 'product', $bad), 409);
    store_ok((int)az_commerce_row($created['id'])['price_cents'] === 1299, 'A stale merchandising save rolls back price and inventory changes too.');
    $categoryToken = az_id();
    az_shop_admin_mutate($admin, 'category', ['slug' => 'wellness', 'name' => 'Wellness', 'active' => true, 'sortOrder' => 0, 'revision' => 0, 'requestToken' => $categoryToken]);
    store_ok(az_shop_categories()['wellness'] === 'Wellness', 'Administrators can create real categories.');
    store_ok(az_shop_auth_return('//evil.invalid') === '' && az_shop_auth_return('https://evil.invalid') === '' && az_shop_auth_return('shop-checkout.php?id[]=x') === '', 'Authentication return paths reject redirects and forged arrays.');
    store_ok(az_shop_auth_return('shop-checkout.php?id=' . $created['id'] . '&quantity=2') === 'shop-checkout.php?id=' . $created['id'] . '&quantity=2', 'Sign-in and signup preserve a valid checkout and quantity.');
    store_ok(az_shop_auth_return('live.php') === 'live.php' && az_shop_auth_return('live.php?return=https://evil.invalid') === '' && az_shop_auth_return('//evil.invalid/live.php') === '' && az_shop_auth_return('live.php#anything') === '', 'Live viewing has one explicit local sign-in destination without arbitrary redirects.');
    store_ok(az_shop_price_input('12.99') === 1299 && az_shop_price_input('0.05') === 5, 'Admin amounts use exact integer cents.');
    store_error(fn() => az_shop_price_input('12.999'), 400);
    store_error(fn() => az_stripe_checkout_start(['productId' => $created['id'], 'clientToken' => az_id()]), 401);
    store_ok((int)$db->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn() === 0, 'Guest checkout creates no provider attempt or stock hold.');
    putenv('AZH_STRIPE_SECRET_KEY=sk_test_shop_fixture_long_secret'); putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_shop_fixture_long_secret'); putenv('AZH_PUBLIC_BASE_URL=https://shop.example.invalid/studio');
    $calls = 0;
    $GLOBALS['az_stripe_test_transport'] = function (array $data, string $id) use (&$calls): array {
        $calls++; store_ok($data['line_items'][0]['price_data']['unit_amount'] === 1299, 'The server supplies the Stripe amount.');
        store_ok(str_contains($data['success_url'], '/studio/shop-orders.php?checkout=' . $id), 'Stripe returns to the owned order page under a subdirectory.');
        return ['id' => 'cs_test_' . $id, 'url' => 'https://checkout.stripe.com/c/pay/' . $id];
    };
    $_SESSION = ['user_id' => 2, 'password_version' => 1]; $checkoutToken = az_id();
    $request = ['productId' => $created['id'], 'quantity' => 2, 'clientToken' => $checkoutToken, 'priceCents' => 1];
    $checkout = az_stripe_checkout_start($request);
    store_ok(!az_fulfillment_public(['id' => $created['id']])['inStock'], 'The first checkout holds the final available units.');
    az_stripe_checkout_start($request);
    store_ok($calls === 1, 'Retrying the final held stock returns the same hosted session.');
    $attempt = $db->query('SELECT * FROM commerce_checkout_attempts')->fetch();
    store_ok((int)$attempt['buyer_id'] === 2 && (int)$attempt['amount_cents'] === 2598, 'Buyer identity and authoritative totals are saved on the attempt.');
    store_ok(count(az_shop_buyer_orders($buyer)['orders']) === 1 && !az_shop_buyer_orders($other)['orders'], 'Customers see only their own checkout records.');
    store_error(fn() => az_shop_buyer_orders($other, $attempt['id']), 404);
    $session = ['id' => $attempt['session_id'], 'object' => 'checkout.session', 'livemode' => false, 'mode' => 'payment',
        'client_reference_id' => $attempt['id'], 'metadata' => ['azh_attempt_id' => $attempt['id']],
        'amount_subtotal' => 2598, 'amount_total' => 2598, 'total_details' => ['amount_tax' => 0, 'amount_shipping' => 0, 'amount_discount' => 0],
        'currency' => 'usd', 'payment_status' => 'paid', 'payment_intent' => 'pi_shop_fixture123456'];
    $raw = json_encode(['id' => 'evt_shop_fixture123456', 'object' => 'event', 'livemode' => false, 'type' => 'checkout.session.completed', 'data' => ['object' => $session]]);
    store_error(fn() => az_stripe_webhook_receive($raw, 'bad-signature'), 400);
    store_ok((int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn() === 0, 'A browser return or invalid signature does not confirm payment.');
    $stamp = time(); $signature = 't=' . $stamp . ',v1=' . hash_hmac('sha256', $stamp . '.' . $raw, 'whsec_shop_fixture_long_secret');
    az_stripe_webhook_receive($raw, $signature); az_stripe_webhook_receive($raw, $signature);
    $order = az_shop_buyer_orders($buyer, $attempt['id'])['orders'][0];
    store_ok($order['order_state'] === 'paid' && (int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn() === 1, 'The signed webhook confirms one account-owned order.');
    store_ok((int)$db->query('SELECT buyer_id FROM commerce_orders')->fetchColumn() === 2, 'Payment and order ownership commit together.');
    $GLOBALS['az_config_cache']['commerce']['stripe_enabled'] = false;
    store_ok(az_stripe_webhook_receive($raw, $signature)['duplicate'], 'Pausing new checkouts still acknowledges valid provider events.');
    store_error(fn() => az_stripe_checkout_start(['productId' => $created['id'], 'clientToken' => az_id()]), 503);
    $GLOBALS['az_config_cache']['commerce']['stripe_enabled'] = true;
    $db->exec('UPDATE users SET password_version=2 WHERE id=2'); store_error(fn() => az_stripe_checkout_start($request), 401);
    $_SESSION = ['user_id' => 3, 'password_version' => 1];
    az_shop_admin_mutate($admin, 'category', ['slug' => 'apparel', 'name' => 'Clothing', 'active' => false, 'sortOrder' => 0, 'revision' => 1, 'requestToken' => az_id()]);
    store_error(fn() => az_shop_product_available($created['id']), 404); store_error(fn() => az_shop_image_access($image['id']), 404);
    store_error(fn() => az_stripe_checkout_start(['productId' => $created['id'], 'clientToken' => az_id()]), 404);
    store_error(fn() => az_shop_payment_settings_save($admin, ['publicBaseUrl' => 'https://bad.invalid/?redirect=1']), 400);
    $public = az_shop_payment_status(); store_ok(!str_contains(json_encode($public), 'sk_test_') && !str_contains(json_encode($public), 'whsec_'), 'Payment diagnostics never return saved keys.');
    echo 'Shop catalog, admin, account checkout and signed payments: ' . $checks . " checks passed.\n";
} finally { foreach ($files as $file) if (is_file($file)) unlink($file); }
