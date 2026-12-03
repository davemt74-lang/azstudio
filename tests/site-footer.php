<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
if (is_file(AZ_CONFIG_FILE) || is_file(AZ_STORAGE.'/site-footer.php')) throw new RuntimeException('Run footer tests in an uninstalled source checkout without saved footer settings.');
session_id('azstudio-site-footer-tests'); session_start(); $_SESSION = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON'); $GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('site-footer-fixture-', 6)]; az_create_schema($db);
foreach ([1 => 'admin', 2 => 'customer', 3 => 'model'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id, 'Member '.$id, 'footer-'.$id.'@example.invalid', password_hash('fixture-password', PASSWORD_DEFAULT), az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$checks = 0;
function sf_ok(bool $ok, string $label): void { global $checks; if (!$ok) throw new RuntimeException($label); ++$checks; }
function sf_error(callable $fn, int $status): void { try { $fn(); } catch (AzHttpError $error) { sf_ok($error->status === $status, $error->getMessage()); return; } throw new RuntimeException('Expected rejection '.$status); }
$admin = az_account_user(1); $customer = az_account_user(2); $model = az_account_user(3);
$body = ['revision' => 0, 'about' => 'AZHottie <script>alert(1)</script>', 'publicEmail' => 'public@example.invalid',
    'instagram' => 'https://www.instagram.com/azhottie/', 'facebook' => '', 'youtube' => 'https://www.youtube.com/@azhottie', 'tiktok' => '', 'x' => 'https://x.com/azhottie'];
try {
    sf_ok(!array_filter(az_site_footer_settings()['socials']), 'No social profile is invented by default.');
    sf_error(fn() => az_site_footer_save($customer, $body), 403);
    sf_error(fn() => az_site_footer_save($model, $body), 403);
    sf_ok(!is_file(AZ_STORAGE.'/site-footer.php'), 'Unauthorized saves create no settings file.');
    foreach (['javascript:alert(1)', 'https://instagram.com.evil.invalid/azhottie', 'http://instagram.com/azhottie', 'https://instagram.com@evil.invalid/azhottie', 'https://instagram.com/', 'https://instagram.com:8443/azhottie'] as $url) {
        sf_error(fn() => az_site_footer_save($admin, array_replace($body, ['instagram' => $url])), 400);
    }
    sf_error(fn() => az_site_footer_save($admin, array_replace($body, ['instagram' => []])), 400);
    sf_error(fn() => az_site_footer_save($admin, array_replace($body, ['publicEmail' => "public@example.invalid\r\nBcc:bad@example.invalid"])), 400);
    az_site_footer_save($admin, $body); $saved = az_site_footer_settings();
    sf_ok($saved['revision'] === 1 && $saved['publicEmail'] === 'public@example.invalid' && $saved['socials']['instagram'] === $body['instagram'], 'A valid save persists contact details and the actual profile URLs.');
    sf_ok((fileperms(AZ_STORAGE.'/site-footer.php') & 0777) === 0600, 'Runtime settings are private on disk.');
    sf_error(fn() => az_site_footer_save($admin, array_replace($body, ['about' => 'Stale overwrite'])), 409);
    sf_ok(az_site_footer_settings()['about'] === $body['about'], 'A stale save cannot overwrite another administrator’s settings.');
    $_SERVER['SCRIPT_NAME'] = '/studio/privacy.php';
    ob_start(); az_render_universal_footer(); az_render_universal_footer(); $html = ob_get_clean();
    sf_ok(substr_count($html, 'id="azh-global-footer"') === 1 && substr_count($html, 'class="azh-footer-column"') === 3, 'One brand column and three link columns render only once.');
    sf_ok(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>alert'), 'Admin text cannot inject executable markup.');
    sf_ok(str_contains($html, 'href="mailto:public@example.invalid"') && str_contains($html, 'aria-label="AZHottie on Instagram"'), 'Only configured contact and social links render.');
    sf_ok(!str_contains($html, 'aria-label="AZHottie on Facebook"') && !str_contains($html, 'href="#"'), 'Blank social URLs produce no empty or fake links.');
    sf_ok(str_contains($html, 'href="/studio/privacy.php"') && str_contains($html, 'href="/studio/terms.php"'), 'Policy links work for a subdirectory install.');
    sf_ok(!str_contains($html, 'admin.php') && !str_contains($html, 'site-settings.php') && !str_contains($html, 'calendar.php'), 'Public footer does not reveal administration or event navigation.');
    require_once __DIR__.'/../includes/policy-view.php';
    ob_start(); az_policy_contact(); $contact = ob_get_clean();
    sf_ok(str_contains($contact, 'mailto:public@example.invalid'), 'Both policies use the current public email setting.');
    $db->exec("DELETE FROM user_roles WHERE user_id=1 AND role='admin'");
    sf_error(fn() => az_site_footer_save($admin, array_replace($body, ['revision' => 1])), 403);
    $db->exec("INSERT INTO user_roles(user_id,role) VALUES(1,'admin')");
    az_site_footer_save($admin, array_replace($body, ['revision' => 1, 'publicEmail' => '', 'instagram' => '', 'youtube' => '', 'x' => '']));
    unset($GLOBALS['az_universal_footer_rendered']);
    ob_start(); az_render_universal_footer(); $empty = ob_get_clean();
    sf_ok(!str_contains($empty, 'mailto:') && !str_contains($empty, 'azh-footer-socials'), 'Removing public contact details removes their rendered links.');
    $private = az_site_footer_settings();
    sf_ok(!isset($private['secretKey'], $private['password']), 'Public settings contain no payment or account credentials.');
} finally { if (is_file(AZ_STORAGE.'/site-footer.php')) unlink(AZ_STORAGE.'/site-footer.php'); }
echo 'Universal footer, private settings, safe URLs, contact policies and admin authorization: '.$checks." checks passed.\n";
