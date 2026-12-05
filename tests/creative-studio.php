<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Use a disposable Creative Studio test checkout.');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
$GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('studio-fixture-', 6), 'features' => ['creator_club_test_grants' => true]];
az_create_schema($db);
$_SESSION = [];
$assetsForCleanup = [];
register_shutdown_function(static function () use (&$assetsForCleanup): void {
    foreach ($assetsForCleanup as $id) @unlink(az_creative_asset_path($id));
});

$checks = 0;
function cs_ok(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function cs_denied(callable $action, int $status): void
{
    try { $action(); }
    catch (AzHttpError $error) {
        cs_ok($error->status === $status, 'Expected status ' . $status . ', received ' . $error->status . ': ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection ' . $status);
}
function cs_chunk(string $id, int $offset, string $contents, int $owner): array
{
    $file = tempnam(sys_get_temp_dir(), 'az-creative-chunk-');
    try {
        file_put_contents($file, $contents);
        return az_creative_upload_chunk($id, $offset, $file, $owner);
    } finally {
        unlink($file);
    }
}
function cs_card_data(string $asset): array
{
    $face = ['$asset' => $asset];
    return [
        'design' => ['version' => 1, 'size' => '5x7', 'panels' => []],
        'faces' => array_fill_keys(['front', 'left', 'right', 'back'], $face),
        'defaultView' => 'front',
        'media' => ['clips' => [], 'hotspots' => []],
    ];
}

cs_ok(az_schema_version($db) === 73, 'Fresh installations include Creative Studio.');
foreach ([1 => 'admin', 2 => 'model', 3 => 'fan', 4 => 'model'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id, 'Studio ' . $id, 'studio-' . $id . '@example.invalid', 'fixture-hash-unused', az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$admin = az_account_user(1);
$model = az_account_user(2);
$fan = az_account_user(3);
$other = az_account_user(4);
az_social_save(['revision' => 0, 'visibility' => 'public', 'handle' => 'creative-model'], 2);
cs_ok(az_creative_can_author($model) && !az_creative_can_author($fan), 'Creator work uses the live account role.');

$image = file_get_contents(__DIR__ . '/../assets/shop-demo-bottle-v157.webp');
$body = ['checksum' => hash('sha256', $image), 'mime' => 'image/webp', 'size' => strlen($image)];
$upload = az_creative_begin_upload($body, 2);
$assetId = $upload['id'];
$assetsForCleanup[] = $assetId;
cs_ok($upload['offset'] === 0 && !$upload['ready'], 'Media starts private and incomplete.');
$split = intdiv(strlen($image), 2);
$first = substr($image, 0, $split);
$part = cs_chunk($assetId, 0, $first, 2);
cs_ok(!$part['ready'] && $part['offset'] === $split, 'Chunk boundary is durable.');
cs_ok(cs_chunk($assetId, 0, $first, 2) === $part && az_creative_begin_upload($body, 2) === $part, 'Retry and resume keep the exact received byte count.');
cs_denied(fn() => az_creative_asset($assetId, 2), 404);
cs_denied(fn() => cs_chunk($assetId, $split, substr($image, $split), 4), 404);
cs_ok(cs_chunk($assetId, $split, substr($image, $split), 2)['ready'], 'The asset becomes usable only after content validation.');
cs_ok(az_creative_begin_upload($body, 2)['id'] === $assetId, 'Repeated image uploads are deduplicated for the owner.');
cs_denied(fn() => az_creative_asset($assetId, 4), 404);

$invalid = 'The contents of this file are plain text.';
$bad = az_creative_begin_upload(['checksum' => hash('sha256', $invalid), 'mime' => 'image/png', 'size' => strlen($invalid)], 2);
$assetsForCleanup[] = $bad['id'];
cs_denied(fn() => cs_chunk($bad['id'], 0, $invalid, 2), 415);
cs_denied(fn() => az_creative_asset($bad['id'], 2), 404);
$photoId = az_id();
$marker = ['$asset' => $assetId];
$photo = ['id' => $photoId, 'kind' => 'photo', 'revision' => 0, 'name' => 'Studio sample',
    'data' => ['width' => 100, 'height' => 100, 'preview' => $marker, 'image' => $marker,
        'layers' => [['image' => $marker, 'opacity' => 0.75]]]];
cs_denied(fn() => az_creative_save($photo, 4), 404);
$created = az_creative_save($photo, 2);
cs_ok($created['revision'] === 1 && az_creative_save($photo, 2) === $created, 'Retrying a photo save leaves a single editable project.');
cs_denied(fn() => az_creative_save(array_replace($photo, ['name' => 'Stale edit']), 2), 409);
cs_denied(fn() => az_creative_project($photoId, 4), 404);
cs_ok(az_creative_project_list(2, 'photo', 1)['items'][0]['width'] === 100, 'Saved Photos lists owner images, sizes and previews.');

$cardId = az_id();
$clip = az_id();
$card = ['id' => $cardId, 'kind' => 'card', 'revision' => 0, 'name' => 'Print card', 'data' => cs_card_data($assetId)];
$card['data']['media'] = [
    'clips' => [['id' => $clip, 'url' => 'https://youtu.be/abcdefghijk']],
    'hotspots' => ['front' => [['clip' => $clip, 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]],
];
az_creative_save($card, 2);
cs_denied(fn() => az_creative_card($cardId, null), 404);
cs_denied(fn() => az_creative_publish($other, ['id' => $cardId, 'revision' => 1]), 404);
az_creative_publish($model, ['id' => $cardId, 'revision' => 1, 'protectVideos' => true, 'password' => 'test-card-password']);
$published = az_creative_card($cardId, null);
cs_ok($published['content']['clips'][$clip]['url'] === 'https://www.youtube-nocookie.com/embed/abcdefghijk', 'Published faces link to normalized video playback.');
cs_ok(!az_creative_card_is_unlocked($published) && !str_contains($published['password_hash'], 'test-card-password'), 'Public faces and password-locked videos share no plain-text password.');
cs_denied(fn() => az_creative_card_unlock($published, 'wrong'), 403);
az_creative_card_unlock($published, 'test-card-password');
cs_ok(az_creative_card_is_unlocked($published), 'A correct password grants playback in this session.');
az_creative_save(array_replace($card, ['revision' => 1, 'name' => 'Unreleased revision']), 2);
cs_ok(az_creative_card($cardId, null)['name'] === 'Print card', 'Draft changes do not change the released card.');
az_creative_publish($model, ['id' => $cardId, 'revision' => 2, 'protectVideos' => true]);
cs_ok(!az_creative_card_is_unlocked(az_creative_card($cardId, null)), 'Republishing invalidates the previous playback grant.');

$productBody = ['title' => 'Printed card', 'description' => 'Physical card fixture', 'state' => 'active',
    'priceCents' => 1200, 'checkoutMode' => 'stripe', 'category' => 'lifestyle', 'creativeCardId' => $cardId];
cs_denied(fn() => az_shop_admin_mutate($model, 'product', $productBody + ['requestToken' => az_id()]), 403);
$product = az_shop_admin_mutate($admin, 'product', $productBody + ['requestToken' => az_id()])['id'];
$shop = az_shop_product_available($product);
cs_ok($shop['creativeCard']['id'] === $cardId && $shop['priceCents'] === 1200 && $shop['images'][0]['id'] === $cardId,
    'The real shop product controls price and displays its linked card.');
cs_ok(az_creative_public_cards(2)['cards'][0]['id'] === $cardId, 'Public model discovery shows the released design.');

$clubCardId = az_id();
az_creative_save(array_replace($card, ['id' => $clubCardId, 'name' => 'Follower card']), 2);
$draft = az_creator_club_save_post($model, ['title' => 'Club card'], false, $db);
az_creative_publish($model, ['id' => $clubCardId, 'revision' => 1, 'postId' => $draft['id']]);
cs_denied(fn() => az_creative_card($clubCardId, null), 404);
cs_denied(fn() => az_creative_link_product($product, $clubCardId), 404);
az_creator_club_follow($fan, 2, true, $db);
cs_denied(fn() => az_creative_card($clubCardId, $fan), 404);
cs_ok(az_creative_club_card($draft['id'], $admin)['id'] === $clubCardId, 'Staff can review the same card that members will see.');
$post = az_creator_club_post_row($draft['id'], $model, $db);
$submitted = az_creator_club_save_post($model, ['id' => $post['id'], 'revision' => $post['revision'],
    'title' => $post['title'], 'rightsConfirmed' => true], true, $db);
az_creator_club_review($admin, 'post', $submitted['id'], $submitted['revision'], 'approve', $db);
cs_ok(az_creative_card($clubCardId, $fan)['post_id'] === $draft['id'], 'An approved card-only post is available to its follower audience.');
cs_denied(fn() => az_creative_publish($model, ['id' => $clubCardId, 'revision' => 1, 'postId' => $draft['id']]), 409);
az_creator_club_follow($fan, 2, false, $db);
cs_denied(fn() => az_creative_card($clubCardId, $fan), 404);
cs_ok(count(az_creative_public_cards(2)['cards']) === 1, 'Club cards stay out of public discovery.');
$db->exec("UPDATE users SET status='disabled' WHERE id=2");
cs_denied(fn() => az_creative_card($cardId, null), 404);
cs_ok(az_creative_public_cards(2)['cards'] === [] && !isset(az_shop_product_available($product)['creativeCard']),
    'Disabling the creator removes the card from direct viewing, profiles and commerce discovery.');
$db->exec("UPDATE users SET status='active' WHERE id=2");

$tier = az_creator_club_tier($model, 'Backstage', 'Tier card access', 600, $db);
az_creator_club_review($admin, 'tier', $tier['id'], 1, 'approve', $db);
$tierDraft = az_creator_club_save_post($model, ['title' => 'Tier card', 'audience' => 'tier', 'tierId' => $tier['id']], false, $db);
az_creative_publish($model, ['id' => $clubCardId, 'revision' => 1, 'postId' => $tierDraft['id']]);
$post = az_creator_club_post_row($tierDraft['id'], $model, $db);
$submitted = az_creator_club_save_post($model, ['id' => $post['id'], 'revision' => $post['revision'], 'title' => $post['title'],
    'audience' => 'tier', 'tierId' => $tier['id'], 'rightsConfirmed' => true], true, $db);
az_creator_club_review($admin, 'post', $submitted['id'], $submitted['revision'], 'approve', $db);
cs_denied(fn() => az_creative_card($clubCardId, $fan), 404);
$grant = az_creator_club_test_grant($admin, 3, 2, $tier['id'], 7, $db);
cs_ok(az_creative_card($clubCardId, $fan)['post_id'] === $tierDraft['id'], 'An exact tier grant unlocks the card through the existing Club rules.');
// A previously published Club card (before post snapshots were introduced)
// can advertise the same approved print artwork, without widening the audience.
require_once __DIR__ . '/../includes/creative-card-links.php';
$legacyEdition = az_id();
$legacyFaces = array_fill_keys(['front','left','right','back'],$assetId);
$db->prepare("INSERT INTO creative_print_editions(id,card_id,owner_id,card_revision,title,description,price_cents,
    print_size,images,request_hash,state,created_at) VALUES(?,?,2,1,'Legacy printed card','',1200,'5x7',?,?,'pending',?)")
    ->execute([$legacyEdition,$clubCardId,json_encode(['faces'=>$legacyFaces],JSON_THROW_ON_ERROR),hash('sha256',$legacyEdition),az_now()]);
$legacyListing = az_print_review($admin,['id'=>$legacyEdition,'decision'=>'approved'])['productId'];
$db->prepare("UPDATE commerce_products SET state='active' WHERE id=?")->execute([$legacyListing]);
$renderLegacy = static function (array $viewer, bool $showShop = true) use ($tierDraft): string {
    ob_start(); az_render_creative_club_card($tierDraft['id'],$viewer,$showShop); return ob_get_clean();
};
cs_ok(str_contains($renderLegacy($fan),'data-card-shop-offer') && str_contains($renderLegacy($fan),'printEdition='.$legacyEdition),
    'Legacy Club publications show their exact approved offer to authorized fans.');
cs_ok(!str_contains($renderLegacy($admin,false),'data-card-shop-offer'), 'Staff review previews never advertise checkout.');
az_creator_club_revoke_access($admin, $grant['id'], $db);
cs_denied(fn() => az_creative_card($clubCardId, $fan), 404);
cs_ok($renderLegacy($fan)==='', 'Legacy offers disappear when their Club access is revoked.');

$adminUpload = az_creative_begin_upload($body, 1);
$assetsForCleanup[] = $adminUpload['id'];
cs_chunk($adminUpload['id'], 0, $image, 1);
$adminCardId = az_id();
az_creative_save(['id' => $adminCardId, 'kind' => 'card', 'name' => 'Studio announcement',
    'revision' => 0, 'data' => cs_card_data($adminUpload['id'])], 1);
$newsCard = ['id' => az_id(), 'revision' => 0, 'kind' => 'card', 'card_revision' => 1, 'action' => 'save'];
cs_denied(fn() => az_news_save($newsCard + ['card_id' => $clubCardId], $admin), 404);
$newsCard['card_id'] = $adminCardId;
$attached = az_news_save($newsCard, $admin);
cs_denied(fn() => az_post_card_view('news', $attached['id'], $fan, false), 404);
cs_denied(fn() => az_post_card_view('news', $attached['id'], $fan, true), 403);
$postView = az_post_card_view('news', $attached['id'], $admin, true);
cs_ok($postView['front_asset'] === $adminUpload['id'], 'Private previews use the selected saved artwork.');
$newsCard['revision'] = 1;
$newsCard['action'] = 'publish';
az_news_save($newsCard, $admin);
cs_denied(fn() => az_post_card_view('news', $attached['id'], null, false), 404);
az_creative_remove_publication($adminCardId, 1, 1, true);
cs_ok(az_post_card_view('news', $attached['id'], $fan, false)['id'] === $postView['id'], 'The published post keeps its exact selected design after deletion of the source card.');
$newsCard['revision'] = 2;
$newsCard['action'] = 'unpublish';
az_news_save($newsCard, $admin);
cs_denied(fn() => az_post_card_view('news', $attached['id'], $fan, false), 404);

$tierAttachment = az_creator_club_save_post($model, ['title' => 'Choose a tier card', 'audience' => 'tier',
    'tierId' => $tier['id'], 'rightsConfirmed' => true, 'card_id' => $clubCardId, 'card_revision' => 1], true, $db);
cs_denied(fn() => az_post_card_view('club', $tierAttachment['id'], $fan, false), 404);
az_creator_club_review($admin, 'post', $tierAttachment['id'], $tierAttachment['revision'], 'approve', $db);
az_creator_club_follow($fan, 2, true, $db);
cs_denied(fn() => az_post_card_view('club', $tierAttachment['id'], $fan, false), 404);
$cardGrant = az_creator_club_test_grant($admin, 3, 2, $tier['id'], 7, $db);
cs_ok(az_post_card_view('club', $tierAttachment['id'], $fan, false)['front_asset'] === $assetId,
    'Tier access is checked before returning the attached artwork.');
az_creator_club_revoke_access($admin, $cardGrant['id'], $db);
cs_denied(fn() => az_post_card_view('club', $tierAttachment['id'], $fan, false), 404);

az_creative_remove_publication($cardId, 2, 2);
cs_denied(fn() => az_creative_card($cardId, null), 404);
cs_ok(!isset(az_shop_product_available($product)['creativeCard']), 'Unpublishing revokes the shop preview while keeping the product accessible.');
$db->exec('UPDATE studio_schema SET version=68');
az_upgrade_creative_studio_schema($db);
az_upgrade_creative_studio_schema($db);
cs_ok(az_schema_version($db) === 69 && az_creative_project($photoId, 2)['name'] === 'Studio sample', 'The additive upgrade is replay-safe.');
echo 'Creative Studio upload, ownership, revision, publishing, commerce and Club permissions: ' . $checks . " checks passed.\n";
