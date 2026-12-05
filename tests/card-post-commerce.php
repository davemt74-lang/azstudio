<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/creative-card-commerce.php';
if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Use an uninstalled, disposable test checkout.');
session_id('az-card-commerce-fixture-' . bin2hex(random_bytes(8)));
session_start();
$_SESSION = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
$GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('card-shop-fixture-', 5), 'commerce' => ['stripe_enabled' => false]];
az_create_schema($db);

$checks = 0;
function offer_ok(bool $condition, string $label): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    $checks++;
}
function offer_error(callable $action, int $status): void
{
    try { $action(); }
    catch (AzHttpError $error) {
        offer_ok($error->status === $status, 'Expected ' . $status . ', received ' . $error->status . ': ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection ' . $status);
}

foreach ([1=>'admin', 2=>'model', 3=>'customer'] as $id=>$role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')
        ->execute([$id, 'Fixture '.$role, 'card-commerce-'.$id.'@example.invalid', 'fixture-not-used', az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$admin = az_account_user(1);
$card = az_id();
$faces = [];
foreach (['front','left','right','back'] as $side) $faces[$side] = az_id();
$edition = az_id();
$insert = static function (string $id, int $revision, array $art, string $state) use ($db, $card): void {
    $db->prepare("INSERT INTO creative_print_editions(id,card_id,owner_id,card_revision,title,description,price_cents,
        print_size,images,request_hash,state,created_at) VALUES(?,?,2,?,'Fixture <card>','Fixture description',1600,'5x7',?,?,?,?)")
        ->execute([$id,$card,$revision,json_encode(['faces'=>$art],JSON_THROW_ON_ERROR),hash('sha256',$id),$state,az_now()]);
};
$offer = static fn(int $revision = 1, int $owner = 2, string $size = '5x7', ?array $art = null): ?array =>
    az_card_shop_offer($card, $revision, $owner, $size, $art ?? $faces);
$insert($edition, 1, $faces, 'pending');
offer_ok($offer() === null, 'Unreviewed designs are showcases.');
$approved = az_print_review($admin, ['id'=>$edition, 'decision'=>'approved']);
$product = $approved['productId'];
offer_ok($offer() === null, 'Review creates a draft; it is not a public purchase offer.');
$db->prepare("UPDATE commerce_products SET state='active',revision=revision+1 WHERE id=?")->execute([$product]);
offer_ok($offer()['availability'] === 'Sold out' && !$offer()['canBuy'], 'Unstocked print products cannot advertise a purchase.');
$db->prepare("UPDATE commerce_product_fulfillment SET stock_mode='made_to_order' WHERE product_id=?")->execute([$product]);
offer_ok($offer()['availability'] === 'Made to order · Checkout unavailable', 'Unconfigured checkout is visible, but never advertised as buyable.');
putenv('AZH_STRIPE_SECRET_KEY=sk_test_card_commerce_fixture_only');
putenv('AZH_STRIPE_WEBHOOK_SECRET=whsec_card_commerce_fixture_only');
putenv('AZH_PUBLIC_BASE_URL=https://store.example.invalid/studio');
$GLOBALS['az_config_cache']['commerce']['stripe_enabled'] = true;
$match = $offer();
offer_ok($match['editionId'] === $edition && $match['productId'] === $product && $match['canBuy'], 'Only the actual approved Shop record becomes a buyable card.');
offer_ok($match['priceCents'] === 1600 && $match['availability'] === 'Made to order', 'Shop price and fulfillment are authoritative.');
$db->prepare("UPDATE commerce_product_fulfillment SET stock_mode='tracked',on_hand=2,low_stock_threshold=3 WHERE product_id=?")->execute([$product]);
offer_ok($offer()['availability'] === 'Only 2 left' && $offer()['canBuy'], 'Tracked stock advertises the actual remaining quantity.');
$db->prepare("UPDATE commerce_product_fulfillment SET shipping_enabled=1,shipping_rate='carrier' WHERE product_id=?")->execute([$product]);
offer_ok(!$offer()['canBuy'] && str_contains($offer()['availability'],'Checkout unavailable'), 'A missing carrier-rate configuration must not advertise ready checkout.');
$db->prepare("UPDATE commerce_product_fulfillment SET stock_mode='made_to_order',shipping_enabled=0,shipping_rate='flat' WHERE product_id=?")->execute([$product]);
offer_ok(str_contains(az_card_shop_offer_path($match), 'printEdition='.$edition), 'Offer links retain the pictured edition.');
ob_start(); az_render_card_shop_offer($match); $html = ob_get_clean();
offer_ok(str_contains($html, 'Buy card') && str_contains($html, 'Fixture &lt;card&gt;') && !str_contains($html, $faces['front']), 'Offer contains escaped public details, not private storage IDs.');
offer_ok($offer(2) === null && $offer(1,3) === null && $offer(1,2,'4x6') === null, 'Revision, owner and size must match.');
offer_ok($offer(1,2,'5x7',array_replace($faces,['right'=>az_id()])) === null, 'All four rendered faces must match.');
$attachment = ['card_id'=>$card, 'card_revision'=>1, 'owner_id'=>2, 'print_size'=>'5x7'];
foreach ($faces as $face=>$id) $attachment[$face.'_asset']=$id;
offer_ok(az_card_shop_attachment_offer($attachment) === $match, 'Post snapshots use the same resolver.');
$category = az_shop_product_available($product)['category'];
$db->prepare('UPDATE shop_categories SET active=0 WHERE slug=?')->execute([$category]);
offer_ok($offer() === null, 'Hidden catalog categories cannot advertise cards.');
$db->prepare('UPDATE shop_categories SET active=1 WHERE slug=?')->execute([$category]);
$db->prepare("UPDATE commerce_products SET state='draft' WHERE id=?")->execute([$product]);
offer_ok($offer() === null, 'Unpublishing a product removes its offer.');
$db->prepare("UPDATE commerce_products SET state='active',price_cents=1800,revision=revision+1 WHERE id=?")->execute([$product]);
offer_ok($offer()['priceCents'] === 1800, 'The offer uses the current catalog price rather than the saved proposed price.');
$sale = az_id();
$db->prepare("INSERT INTO shop_sale_campaigns(id,title,kind,value_amount,scope,state,created_by,published_at,created_at,updated_at)
    VALUES(?,'Fixture sale','fixed',300,'products','published',1,?,?,?)")->execute([$sale,az_now(),az_now(),az_now()]);
$db->prepare('INSERT INTO shop_sale_products(campaign_id,product_id) VALUES(?,?)')->execute([$sale,$product]);
$GLOBALS['az_sale_generation'] = ($GLOBALS['az_sale_generation'] ?? 0) + 1;
offer_ok($offer()['priceCents'] === 1500, 'Offers match current Shop promotions.');
$db->prepare("UPDATE shop_sale_campaigns SET state='paused' WHERE id=?")->execute([$sale]);
$GLOBALS['az_sale_generation']++;
foreach ([['Small',1400],['Large',1900]] as [$label,$price]) {
    $id=az_id();
    $db->prepare("INSERT INTO shop_product_variants(id,product_id,option_key,size_label,sku,sku_key,price_cents,stock_mode,on_hand,active,created_at,updated_at)
        VALUES(?,?,?,?,?,?,?,'tracked',2,1,?,?)")->execute([$id,$product,hash('sha256',$label),$label,$label,$label,$price,az_now(),az_now()]);
}
$db->prepare('INSERT INTO shop_variant_settings(product_id,enabled) VALUES(?,1)')->execute([$product]);
$variantOffer = $offer();
offer_ok($variantOffer['hasVariants'] && $variantOffer['priceFrom'] && $variantOffer['priceCents'] === 1400, 'Option pricing uses the current Shop range.');
ob_start(); az_render_card_shop_offer($variantOffer); $variantHtml=ob_get_clean();
offer_ok(str_contains($variantHtml, 'From $14.00') && str_contains($variantHtml, 'Choose options'), 'Variant purchase never silently selects a SKU.');
$db->prepare('UPDATE shop_product_variants SET on_hand=0 WHERE product_id=?')->execute([$product]);
offer_ok($offer()['availability'] === 'Sold out' && !$offer()['canBuy'], 'Sold-out options cannot advertise Buy.');
$db->prepare('UPDATE shop_variant_settings SET enabled=0 WHERE product_id=?')->execute([$product]);
$db->prepare("UPDATE users SET status='disabled' WHERE id=2")->execute([]);
offer_ok($offer() === null, 'An inactive creator cannot advertise cards.');
$db->prepare("UPDATE users SET status='active' WHERE id=2")->execute([]);

$_SESSION = ['user_id'=>3,'password_version'=>1];
$request = ['productId'=>$product,'requestToken'=>az_id(),'quantity'=>1,'printEdition'=>$edition];
$added = az_cart_mutate('add',$request);
offer_ok(az_cart_mutate('add',$request) === $added && (int)$db->query('SELECT quantity FROM shop_cart_lines')->fetchColumn() === 1, 'Cart retries preserve the existing single addition.');
offer_error(fn()=>az_cart_mutate('add',array_replace($request,['printEdition'=>az_id()])),409);
offer_error(fn()=>az_cart_mutate('add',array_replace($request,['requestToken'=>az_id(),'printEdition'=>az_id()])),409);

$calls = 0;
$GLOBALS['az_stripe_test_transport'] = static function (array $body, string $id) use (&$calls): array {
    $calls++;
    offer_ok($body['line_items'][0]['price_data']['unit_amount'] === 1800, 'Stripe uses the current server-side item price.');
    return ['id'=>'cs_test_'.$id,'url'=>'https://checkout.stripe.com/c/pay/'.$id];
};
$checkoutRequest = ['productId'=>$product,'quantity'=>1,'clientToken'=>az_id(),'printEdition'=>$edition,'expectedUnitCents'=>1800];
$result = az_stripe_checkout_start($checkoutRequest);
$attempt = $db->query('SELECT id FROM commerce_checkout_attempts')->fetchColumn();
offer_ok($db->query('SELECT edition_id FROM creative_print_checkouts')->fetchColumn() === $edition, 'Native Stripe checkout pins the pictured edition.');
$revised = az_id();
$insert($revised,2,$faces,'approved');
$db->prepare('UPDATE creative_print_products SET edition_id=? WHERE product_id=?')->execute([$revised,$product]);
$db->prepare('UPDATE commerce_products SET revision=revision+1 WHERE id=?')->execute([$product]);
offer_ok($offer() === null && $offer(2)['editionId'] === $revised, 'Older posts stop advertising a revised edition.');
offer_ok(!az_print_product_matches_edition(az_shop_product_available($product), $edition), 'The old purchase link cannot match a replaced edition.');
offer_error(fn()=>az_print_public_edition($product,$edition),409);
offer_error(fn()=>az_cart_mutate('add',array_replace($request,['requestToken'=>az_id()])),409);
offer_error(fn()=>az_stripe_checkout_start(array_replace($checkoutRequest,['clientToken'=>az_id()])),409);
offer_error(fn()=>az_stripe_checkout_start(array_replace($checkoutRequest,['printEdition'=>$revised])),409);
offer_ok(az_stripe_checkout_start($checkoutRequest) === $result && $calls === 1, 'A retry of the already-pinned original checkout keeps its original provider session.');
offer_ok((int)$db->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn() === 1, 'Stale checkout requests roll back without starting payments.');
offer_ok($db->query('SELECT edition_id FROM creative_print_checkouts WHERE attempt_id='.$db->quote($attempt))->fetchColumn() === $edition, 'Later approvals never rewrite an existing payment edition.');
$cashSettings = az_local_prepare_settings([
    'enabled'=>true,'pickupEnabled'=>true,'pickupLocation'=>'Fixture studio',
    'pickupAddress'=>'123 Example Road, Phoenix, AZ','pickupHours'=>'10am–4pm',
]);
az_local_save_product_settings($db,$product,$cashSettings);
$cashRequest = ['productId'=>$product,'printEdition'=>$revised,'clientToken'=>az_id(),
    'method'=>'pickup','quantity'=>1,'name'=>'Fixture buyer','phone'=>'6025550100','channel'=>'shop'];
$cash = az_local_create_order($cashRequest);
offer_ok(!$cash['duplicate'] && $db->query('SELECT edition_id FROM creative_print_orders')->fetchColumn() === $revised, 'Local order requests pin the same reviewed edition.');
offer_ok(az_local_create_order($cashRequest)['duplicate'], 'Local payment retries keep their original order.');
offer_error(fn()=>az_local_create_order(array_replace($cashRequest,['clientToken'=>az_id(),'printEdition'=>$edition])),409);
offer_ok((int)$db->query('SELECT COUNT(*) FROM creative_print_orders')->fetchColumn() === 1, 'A stale cash request does not create an order.');
$path = az_shop_checkout_path(['productId'=>$product,'printEdition'=>$revised]);
offer_ok(az_shop_auth_return($path) === $path && str_contains($path,'printEdition='.$revised), 'Authentication returns preserve the exact requested edition.');
offer_error(fn()=>az_print_expected_edition(['invalid']),400);
offer_error(fn()=>az_print_expected_edition('invalid'),400);
$db->exec('DROP TABLE creative_print_products');
offer_ok($offer(2) === null, 'Unavailable print tables never take down the surrounding post.');
offer_ok(az_schema_version($db) === 73, 'Shoppable cards require no new schema migration.');
echo "Shoppable card offers, eligibility, pricing, stock, checkout and edition recovery: $checks checks passed.\n";
