<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shop-homepage-view.php';

function require_recovery_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$port = filter_var(getenv('AZSTUDIO_CREATIVE_FIXTURE_PORT'), FILTER_VALIDATE_INT);
require_recovery_check(PHP_SAPI === 'cli' && !is_file(AZ_CONFIG_FILE) && $port > 0, 'Use an isolated MySQL recovery fixture.');
$configuration = [
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port,
    'name' => 'azstudio_recovery_fixture', 'user' => 'azstudio_recovery',
    'password' => 'fixture-only-mysql-password',
];
$db = az_connect_database($configuration);
$empty = $db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()');
require_recovery_check((int)$empty->fetchColumn() === 0, 'The MySQL test database must be empty.');
az_prepare_storage();
$fixtureConfig = [
    'installed' => true, 'database' => $configuration, 'app_secret' => str_repeat('fixture-only-', 6),
];
$file = fopen(AZ_CONFIG_FILE, 'x');
require_recovery_check(is_resource($file), 'Could not create the disposable test configuration.');
register_shutdown_function(static function (): void { unlink(AZ_CONFIG_FILE); });
$contents = '<?php return ' . var_export($fixtureConfig, true) . ';';
$written = fwrite($file, $contents);
fclose($file);
require_recovery_check($written === strlen($contents) && chmod(AZ_CONFIG_FILE, 0600), 'Could not install the test configuration.');
$GLOBALS['az_database'] = $db;
$_SESSION = [];
az_create_schema($db);
$now = az_now();
$db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(100,?,?,?,?)')->execute([
    'Recovery fixture', 'azstudio-recovery@example.invalid', password_hash('fixture-only-password', PASSWORD_DEFAULT), $now,
]);
$db->exec("INSERT INTO user_roles(user_id,role) VALUES(100,'admin')");
$product = az_shop_import_starters($db, 100)['mapping']['demo-hoodie'];
$asset = str_repeat('a', 32);
$card = str_repeat('b', 32);
$db->prepare("INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,received,ready,updated_at)
    VALUES(?,100,?,'image/jpeg',3,3,1,?)")->execute([$asset, str_repeat('c', 64), $now]);
$db->prepare("INSERT INTO creative_projects(id,owner_id,kind,name,payload,preview_asset,updated_at)
    VALUES(?,100,'card','Existing card design','{}',?,?)")->execute([$card, $asset, $now]);
$db->prepare('INSERT INTO creative_card_products(product_id,card_id) VALUES(?,?)')->execute([$product, $card]);

// Reproduce a database marked upgraded before the required publications table is present.
$db->exec('DROP TABLE creative_card_publications');
require_recovery_check(az_schema_version($db) === 70 && !az_creative_schema_ready($db), 'The fixture must match the live failure.');
$lock = AZ_STORAGE . '/schema-migration.lock';
$savedLock = $lock . '.mysql-fixture';
require_recovery_check(is_file($lock) && !file_exists($savedLock) && rename($lock, $savedLock), 'Could not preserve the test lock.');
try {
    require_recovery_check(mkdir($lock), 'Could not simulate an unavailable migration lock.');
    unset($GLOBALS['az_database']);
    $html = az_shop_homepage_render(az_shop_homepage_public(), false, false);
    require_recovery_check(str_contains($html, 'AZHottie Crop Hoodie'), 'The missing card table interrupted the existing storefront.');
    require_recovery_check(!az_creative_schema_ready(az_db()), 'The migration unexpectedly finished while its lock was unavailable.');
} finally {
    if (is_dir($lock)) rmdir($lock);
    rename($savedLock, $lock);
}

unset($GLOBALS['az_database']);
$db = az_db();
require_recovery_check(az_creative_schema_ready($db, 70) && az_schema_version($db) === 70, 'Startup did not restore the missing table.');
require_recovery_check(az_creative_project($card, 100)['name'] === 'Existing card design', 'The repair changed the saved design.');
require_recovery_check(az_creative_product_card_id($product) === $card, 'The repair changed the existing product link.');
$db->prepare("INSERT INTO creative_card_publications(card_id,name,snapshot,draft_revision,version_id,published_at)
    VALUES(?,'Recovered publication','{}',1,?,?)")->execute([$card, str_repeat('d', 32), $now]);
unset($GLOBALS['az_database']);
require_recovery_check((az_creative_product_cards([$product])[$product]['name'] ?? null) === 'Recovered publication', 'Card lookup failed after repeat startup.');
echo "MySQL storefront stays available while the missing Stillroom table is repaired. Existing cards and catalog links survive.\n";
