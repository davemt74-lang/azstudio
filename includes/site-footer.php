<?php
declare(strict_types=1);

function az_site_social_platforms(): array
{
    return [
        'instagram' => ['Instagram', ['instagram.com', 'www.instagram.com']],
        'facebook' => ['Facebook', ['facebook.com', 'www.facebook.com']],
        'tiktok' => ['TikTok', ['tiktok.com', 'www.tiktok.com']],
        'youtube' => ['YouTube', ['youtube.com', 'www.youtube.com', 'youtu.be']],
        'x' => ['X', ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com']],
    ];
}

function az_site_footer_defaults(): array
{
    return ['revision' => 0, 'about' => 'Original stories, inspiring creators and a curated shop. Discover the people and style of AZHottie, from Arizona and beyond.',
        'publicEmail' => '', 'socials' => array_fill_keys(array_keys(az_site_social_platforms()), '')];
}

function az_site_footer_settings(): array
{
    $path = AZ_STORAGE.'/site-footer.php';
    $stored = is_file($path) ? require $path : [];
    if (!is_array($stored)) throw new RuntimeException('Site settings are unavailable.');
    $settings = array_replace(az_site_footer_defaults(), array_intersect_key($stored, az_site_footer_defaults()));
    $settings['socials'] = array_replace(az_site_footer_defaults()['socials'], is_array($stored['socials'] ?? null) ? array_intersect_key($stored['socials'], az_site_social_platforms()) : []);
    return $settings;
}

function az_site_social_url(mixed $value, string $platform): string
{
    $value = az_text($value, 500, az_site_social_platforms()[$platform][0].' URL');
    if ($value === '') return '';
    $url = parse_url($value);
    if (!filter_var($value, FILTER_VALIDATE_URL) || !is_array($url) || ($url['scheme'] ?? '') !== 'https'
        || !in_array(strtolower($url['host'] ?? ''), az_site_social_platforms()[$platform][1], true)
        || isset($url['user']) || isset($url['pass']) || isset($url['port'])
        || trim($url['path'] ?? '', '/') === '' || preg_match('/[\x00-\x20\x7f]/', $value)) {
        throw new AzHttpError(400, 'Enter the full HTTPS profile URL for '.az_site_social_platforms()[$platform][0].', or leave it blank.', 'invalid_social_url');
    }
    return $value;
}

function az_site_footer_save(array $actor, array $body): void
{
    // Refresh authorization so revoked admin roles cannot save stale forms.
    az_shop_admin(az_feed_engagement_actor($actor));
    $about = az_text($body['about'] ?? '', 400, 'About text');
    if ($about === '') throw new AzHttpError(400, 'Add a short introduction for the footer.', 'about_required');
    $email = az_text($body['publicEmail'] ?? '', 254, 'Public email');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new AzHttpError(400, 'Enter a valid public email address, or leave it blank.', 'invalid_email');
    $socials = [];
    foreach (az_site_social_platforms() as $key => $_platform) $socials[$key] = az_site_social_url($body[$key] ?? '', $key);
    $revision = az_integer($body['revision'] ?? null, 0, PHP_INT_MAX, 'Settings revision');
    $lock = az_community_lock(); $temporary = false;
    try {
        $stored = az_site_footer_settings();
        if ($revision !== (int)$stored['revision']) throw new AzHttpError(409, 'These settings changed in another window. Reload before saving.', 'revision_conflict');
        $settings = ['revision' => $revision + 1, 'about' => $about, 'publicEmail' => $email, 'socials' => $socials];
        $temporary = tempnam(AZ_STORAGE, '.site-footer-');
        if (!$temporary || !chmod($temporary, 0600)) throw new RuntimeException('Site settings storage is unavailable.');
        if (file_put_contents($temporary, '<?php return '.var_export($settings, true).";\n", LOCK_EX) === false
            || !rename($temporary, AZ_STORAGE.'/site-footer.php')) throw new RuntimeException('Site settings could not be saved.');
        if (function_exists('opcache_invalidate')) opcache_invalidate(AZ_STORAGE.'/site-footer.php', true);
    } finally {
        if ($temporary && is_file($temporary)) unlink($temporary);
        flock($lock, LOCK_UN); fclose($lock);
    }
}

function az_site_social_icon(string $platform): string
{
    $paths = [
        'instagram' => '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r=".6" fill="currentColor"/>',
        'facebook' => '<path d="M14 21v-8h3l.5-4H14V7c0-1 .4-2 2-2h2V1.5A22 22 0 0 0 15 1c-3 0-5 2-5 5v3H7v4h3v8"/>',
        'tiktok' => '<path d="M15 3v12a5 5 0 1 1-4-4.9V14a2 2 0 1 0 1 1.7V3h3c.4 3 2 4.7 5 5v3c-2-.2-3.5-.9-5-2"/>',
        'youtube' => '<rect x="2" y="5" width="20" height="14" rx="4"/><path d="m10 9 6 3-6 3z"/>',
        'x' => '<path d="M4 3h5l11 18h-5L4 3Zm16 0L4 21"/>',
    ];
    return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$paths[$platform].'</svg>';
}

function az_render_universal_footer(?array $user = null): void
{
    if (!empty($GLOBALS['az_universal_footer_rendered'])) return;
    $GLOBALS['az_universal_footer_rendered'] = true;
    $installed = az_is_installed();
    if ($user === null && $installed) $user = az_current_user();
    $settings = az_site_footer_settings();
    $categories = $installed ? az_shop_primary_categories(az_shop_homepage_public()) : [];
    $accounts = $user ? ['account-settings.php' => 'Account settings', 'user.php' => 'My profile', 'shop-orders.php' => 'My orders', 'shop-notifications.php' => 'Order updates', 'cart.php' => 'View cart']
        : ['login.php' => 'Sign in', 'signup.php' => 'Create an account', 'shop-orders.php' => 'My orders', 'cart.php' => 'View cart'];
    $accounts += ['wishlist.php' => 'My wishlist', 'gift-orders.php' => 'My gifts'];
    if (!$installed) $accounts = ['install.php' => 'Set up AZHottie'];
    $features = ['watch.php' => 'Interviews & videos', 'apply.php' => 'Model casting', 'live-shows.php' => 'Live shows', 'about.php' => 'About AZHottie'];
    if (!$installed) $features = ['about.php' => 'About AZHottie'];
    elseif ($user) $features = ['feed.php' => 'News feed'] + $features + ['creator-clubs.php' => 'Creator Clubs'];
    $links = static function(array $items): void {
        foreach ($items as $href => $label) echo '<li><a href="'.az_h(az_url($href)).'">'.az_h($label).'</a></li>';
    };
    ?>
<link rel="stylesheet" href="<?= az_h(az_url('assets/universal-footer.css?v=1.75.0')) ?>">
<footer id="azh-global-footer" aria-label="AZHottie footer">
  <div class="azh-footer-columns">
    <div class="azh-footer-brand-column">
      <a class="azh-footer-logo" href="<?= az_h(az_url('index.php')) ?>" aria-label="AZHottie home">AZHOTTIE<span aria-hidden="true">.</span></a>
      <p class="azh-footer-about"><?= az_h($settings['about']) ?></p>
      <?php if ($settings['publicEmail'] !== ''): ?><a class="azh-footer-email" href="mailto:<?= az_h($settings['publicEmail']) ?>"><?= az_h($settings['publicEmail']) ?></a><?php endif; ?>
      <?php if (array_filter($settings['socials'])): ?><nav class="azh-footer-socials" aria-label="AZHottie social media"><?php foreach (az_site_social_platforms() as $key => [$label]): if ($settings['socials'][$key] === '') continue; ?><a href="<?= az_h($settings['socials'][$key]) ?>" aria-label="AZHottie on <?= az_h($label) ?>" target="_blank" rel="noopener noreferrer"><?= az_site_social_icon($key) ?></a><?php endforeach; ?></nav><?php endif; ?>
    </div>
    <nav class="azh-footer-column" aria-labelledby="azh-footer-account"><h2 id="azh-footer-account">Your account</h2><ul><?php $links($accounts); ?></ul></nav>
    <nav class="azh-footer-column" aria-labelledby="azh-footer-shop"><h2 id="azh-footer-shop">Shop categories</h2><ul><?php $links(['shop.php' => 'Shop all']); foreach ($categories as $slug => $name) $links(['shop-category.php?category='.rawurlencode($slug) => $name]); ?></ul></nav>
    <nav class="azh-footer-column" aria-labelledby="azh-footer-features"><h2 id="azh-footer-features">Explore AZHottie</h2><ul><?php $links($features); ?></ul></nav>
  </div>
  <div class="azh-footer-bottom"><p>© <?= date('Y') ?> AZHottie Studio. All rights reserved. <span>Adults 18+.</span></p><nav aria-label="Policies"><a href="<?= az_h(az_url('privacy.php')) ?>">Privacy Policy</a><a href="<?= az_h(az_url('terms.php')) ?>">Terms of Service</a></nav></div>
</footer>
<?php
}
