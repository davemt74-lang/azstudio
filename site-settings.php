<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/shop-store-view.php';
$user = az_require_admin(); header('Cache-Control: private, no-store'); $error = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf(); az_site_footer_save($user, $_POST); az_redirect('site-settings.php?saved=1');
    }
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
catch (Throwable $exception) { az_log_exception($exception); $error = 'Site settings could not be saved. Please reload and try again.'; http_response_code(503); }
$settings = az_site_footer_settings();
// Preserve typed fields after validation errors without ever accepting a stale revision.
$values = $settings;
if ($error && $exception instanceof AzHttpError && $exception->status !== 409) {
    foreach (['about', 'publicEmail'] as $key) if (is_string($_POST[$key] ?? null)) $values[$key] = $_POST[$key];
    foreach (az_site_social_platforms() as $key => $_platform) if (is_string($_POST[$key] ?? null)) $values['socials'][$key] = $_POST[$key];
}
az_shop_page_start('Main page & footer', $user, 'site-settings', true);
?><h1>Main page &amp; footer.</h1><p>Set AZHottie’s public contact details and social profiles in one place. These details appear in the shared footer, Privacy Policy and Terms of Service.</p>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
<?php if (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Site settings saved.</p><?php endif; ?>
<?php if ($settings['publicEmail'] === ''): ?><p class="azh-store-note">Add a public email so visitors can contact you about privacy, account support and orders.</p><?php endif; ?>
<section class="azh-store-panel"><h2>Footer &amp; social links</h2><form method="post" class="azh-store-form">
<input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>"><input type="hidden" name="revision" value="<?= (int)$settings['revision'] ?>">
<label class="azh-store-wide">Short about text<textarea name="about" aria-label="Short about text" maxlength="400" rows="3" required><?= az_h($values['about']) ?></textarea></label>
<label class="azh-store-wide">Public email<input name="publicEmail" aria-label="Public email" type="email" maxlength="254" value="<?= az_h($values['publicEmail']) ?>" autocomplete="off"><small>This is a public contact address. It does not change the sender or delivery settings for shop emails.</small></label>
<?php foreach (az_site_social_platforms() as $key => [$label]): ?><label><?= az_h($label) ?> profile URL<input name="<?= az_h($key) ?>" aria-label="<?= az_h($label) ?> profile URL" type="url" maxlength="500" value="<?= az_h($values['socials'][$key]) ?>" placeholder="https://<?= az_h(az_site_social_platforms()[$key][1][0]) ?>/your-profile"><small>Leave blank to hide this icon.</small></label><?php endforeach; ?>
<button class="azh-store-button azh-store-button-primary" type="submit">Save site settings</button></form></section>
<p><a href="shop.php">View shop</a> · <a href="privacy.php">Privacy Policy</a> · <a href="terms.php">Terms of Service</a></p>
<?php az_shop_page_end(true); ?>
