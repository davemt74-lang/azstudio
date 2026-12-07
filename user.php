<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
require_once __DIR__.'/includes/universal-header.php';
require_once __DIR__.'/includes/shop-wishlist-view.php';
require_once __DIR__.'/includes/creative-card-links.php';
require_once __DIR__.'/includes/news-feed-view.php';
require_once __DIR__.'/includes/creative-campaign-view.php';
if (!az_is_installed()) az_redirect('install.php');
$viewer=az_current_user();
$handle=isset($_GET['handle'])&&is_string($_GET['handle'])?strtolower($_GET['handle']):null;
$id=isset($_GET['id'])&&ctype_digit((string)$_GET['id'])?(int)$_GET['id']:($viewer?(int)$viewer['id']:0);
if ($id===0 && $handle===null) az_redirect('login.php');
$target=az_social_target($handle,$id);
$profile=$target?az_social_row((int)$target['id']):null;
if (!$target || !$profile || !az_social_visible($profile,$viewer,$target)) {
    http_response_code(404);
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><base href="<?= az_h(az_url('')) ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Profile unavailable · AZHottie</title><link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/social.css?v=1.77.0"></head><body><main class="social-missing"><h1>Profile unavailable</h1><p>This member hasn't shared a profile with you.</p><a href="<?= $viewer?'dashboard.php':'index.php' ?>">Back to AZHottie</a></main></body></html><?php exit;
}
az_member_profile_record_view($target,$profile,$viewer);
$owner=$viewer && (int)$viewer['id']===(int)$target['id'];
$wishlist = null;
if (az_has_role($target, 'model')) {
    try {
        $listing = az_wishlist_model_page((int)$target['id'], $viewer, 1, 6);
        if ($listing['items'] || $owner) $wishlist = $listing;
    } catch (AzHttpError $error) {
        if ($error->status !== 404) throw $error;
    }
}
$cards = az_has_role($target, 'model') ? az_creative_public_cards((int)$target['id']) : ['cards' => []];
$cardShop=[];$cardCampaigns=[];
if(az_has_role($target,'model'))try{
    $cardShop=az_card_campaign_store_products(az_db(),(int)$target['id'],6,$viewer);
    $cardCampaigns=az_card_campaign_public_rows((int)$target['id'],$viewer,true,3);
}catch(Throwable $e){az_log_exception($e);}

$posts = [];
$postsError = '';
$olderPosts = null;
$profileRoute = 'user.php?id=' . (int)$target['id'];
if ($viewer) {
    try {
        $profileFeed = az_member_news_feed($viewer, ['cursor' => $_GET['postsCursor'] ?? ''], (int)$target['id']);
        $posts = $profileFeed['posts'];
        if ($profileFeed['nextCursor']) $olderPosts = $profileRoute . '&postsCursor=' . rawurlencode($profileFeed['nextCursor']) . '#profile-posts';
    } catch (AzHttpError $error) {
        $postsError = $error->errorCode === 'invalid_feed_cursor' ? 'This page of posts has expired.' : 'Posts are temporarily unavailable.';
    } catch (Throwable $error) {
        az_log_exception($error);
        $postsError = 'Posts are temporarily unavailable.';
    }
}
$display=az_social_name($target);
$videos=az_social_videos((int)$target['id']);
$tagline=trim((string)$profile['tagline']);
$bio=trim((string)$profile['bio']);
$specialties=trim((string)$profile['specialties']);
if ($bio==='') {
    $model=az_member_profile((int)$target['id']);
    // A linked casting biography can be shown to the owner; it is not public
    // merely because this social page is viewable. Explicit social bio only.
    if ($owner && $model && !empty($model['publicBio'])) $bio=(string)$model['publicBio'];
}
$avatar=empty($profile['avatar_storage_name'])?'':az_url('user-media.php?u='.(int)$target['id'].'&type=avatar');
$cover=empty($profile['cover_storage_name'])?'':az_url('user-media.php?u='.(int)$target['id'].'&type=cover');
$share=empty($profile['handle'])?'user.php?id='.(int)$target['id']:'user/'.rawurlencode((string)$profile['handle']);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if ($profile['visibility']!=='public') header('X-Robots-Tag: noindex, nofollow');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><base href="<?= az_h(az_url('')) ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#ffffff"><title><?= az_h($display) ?> · AZHottie</title><link rel="icon" href="assets/favicon.svg"><link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/universal-header.css?v=1.77.0"><link rel="stylesheet" href="assets/social.css?v=1.77.0"><link rel="stylesheet" href="assets/news-feed.css?v=1.77.0"><?php if ($viewer): ?><link rel="stylesheet" href="assets/post-card.css?v=1.78.0"><link rel="stylesheet" href="assets/feed-engagement.css?v=1.62.0"><?php endif; ?><?php if ($wishlist): ?><link rel="stylesheet" href="assets/shop-wishlists.css?v=1.70.0"><?php endif; ?><?php if ($cards['cards']): ?><link rel="stylesheet" href="assets/stillroom/cards.css?v=1.71.0"><?php endif; ?><link rel="stylesheet" href="assets/creative-campaigns.css?v=1.82.0"></head><body class="azh-social-profile-body" data-page="user">
<?php az_render_universal_header('user',$viewer); ?>
<main class="social-profile-page" id="social-profile" <?= $owner?'data-owner="true" data-csrf="'.az_h(az_csrf_token()).'"':'' ?>>
  <section class="social-profile-card" aria-label="AZHottie member profile">
    <div class="social-cover" <?= $cover?'style="background-image:url(\''.az_h($cover).'\')"':'' ?>>
      <?php if($owner): ?><label class="social-edit-cover"> <input type="file" data-image-kind="cover" accept="image/jpeg,image/png,image/webp" aria-label="Change cover photo"><span> <span aria-hidden="true">▧</span> Edit cover photo</span></label><?php endif; ?>
    </div>
    <div class="social-profile-head"><div class="social-avatar-wrap"><div class="social-avatar" aria-label="<?= az_h($display) ?> profile picture"><?php if($avatar):?><img src="<?= az_h($avatar) ?>" alt=""><?php else: ?><span aria-hidden="true"><?= az_h(strtoupper(substr($display,0,1))) ?></span><?php endif; ?></div><?php if($owner):?><label class="social-edit-avatar" title="Change profile picture"><input type="file" data-image-kind="avatar" accept="image/jpeg,image/png,image/webp" aria-label="Change profile picture"><span aria-hidden="true">✎</span></label><?php endif;?></div>
      <div class="social-identity"><p class="social-kicker">AZHOTTIE MEMBER</p><h1><?= az_h($display) ?></h1><p class="social-handle"><?= $profile['handle']?'@'.az_h((string)$profile['handle']):'AZHottie member #'.(int)$target['id'] ?></p><?php if($tagline):?><p class="social-tagline"><?= az_h($tagline) ?></p><?php endif; ?><div class="social-role-badges"><?php foreach($target['roles'] as $role):?><span><?= az_h(ucfirst($role)) ?></span><?php endforeach;?></div></div>
      <div class="social-profile-actions"><?php if($owner):?><a class="social-primary" href="account-settings.php#social-profile-settings">Edit profile</a><a class="social-outline" href="<?= az_h($share) ?>">View profile link</a><?php elseif(in_array('model',$target['roles'],true)):?><a class="social-primary" href="creator-club.php?creator=<?= (int)$target['id'] ?>">Creator Club</a><?php elseif(in_array('professional',$target['roles'],true)):?><a class="social-primary" href="<?= $viewer?'appointments.php':'signup.php' ?>">Explore appointments</a><?php else: ?><a class="social-outline" href="watch.php">Watch AZHottie</a><?php endif; ?></div>
    </div>
  </section>
  <?php if($owner):?><p class="social-upload-feedback" id="social-upload-feedback" role="status" aria-live="polite"></p><?php endif; ?>
  <div class="social-profile-grid"><div class="social-main-column">
    <nav class="social-tabs" aria-label="Profile sections"><a href="<?= az_h($share) ?>#profile-posts">Posts</a><a href="<?= az_h($share) ?>#social-posts">Videos <span><?= count($videos) ?></span></a><?php if ($wishlist): ?><a href="<?= az_h($share) ?>#model-wishlist">Wishlist</a><?php endif; ?><?php if ($cards['cards']): ?><a href="<?= az_h($share) ?>#profile-cards">Cards</a><?php endif; ?><?php if($cardShop||$cardCampaigns): ?><a href="<?= az_h($share) ?>#profile-card-shop">Card shop</a><?php endif; ?><a href="<?= az_h($share) ?>#social-about">About</a></nav>
    <section class="social-posts-section" id="profile-posts" aria-labelledby="profile-posts-title" data-post-stream="profile-<?= (int)$target['id'] ?>">
      <div class="social-section-heading"><h2 id="profile-posts-title">Posts</h2></div>
      <?php if (!$viewer): ?>
        <p class="azh-feed-empty"><a href="login.php?return=<?= rawurlencode($profileRoute) ?>">Sign in to view posts</a></p>
      <?php elseif ($postsError !== ''): ?>
        <p class="azh-feed-empty" role="alert"><?= az_h($postsError) ?> <a href="<?= az_h($profileRoute) ?>#profile-posts">Reload posts</a></p>
      <?php elseif (!$posts): ?>
        <p class="azh-feed-empty">No posts to show.</p>
      <?php else: ?>
        <div class="azh-feed-posts"><?php foreach ($posts as $post) az_render_feed_post($post, $viewer, true); ?></div>
        <?php if ($olderPosts): ?><div class="azh-news-pagination"><a class="azh-news-button azh-news-button-quiet" rel="next" data-feed-more href="<?= az_h($olderPosts) ?>">Load more</a><p id="feed-load-status" role="status" aria-live="polite"></p></div><?php endif; ?>
      <?php endif; ?>
    </section>
    <section id="social-posts" class="social-posts-section"><div class="social-section-heading"><div><p class="social-eyebrow">FROM THE STUDIO</p><h2>Published videos</h2></div><a href="watch.php">Explore Watch</a></div>
      <?php if($videos):?><div class="social-video-grid"><?php foreach($videos as $v):?><a class="social-video-tile" href="watch.php?id=<?= az_h($v['id']) ?>"><?php if(!empty($v['cover_storage_name'])):?><img loading="lazy" src="public-media.php?id=<?= az_h($v['id']) ?>&amp;type=cover" alt=""><?php else:?><div class="social-video-fallback"><span>▶</span></div><?php endif; ?><div><strong><?= az_h((string)($v['fan_title']?:'AZHottie video')) ?></strong><span><?= az_h(substr((string)($v['fan_description']??''),0,110)) ?></span></div></a><?php endforeach; ?></div><?php else:?><div class="social-empty-feed"><span aria-hidden="true">▣</span><h3>No public videos yet</h3><p><?= $owner?'Published AZHottie videos associated with your model profile will appear here. Your private uploads will not appear automatically.':'Check back for new AZHottie productions.' ?></p><?php if($owner && (in_array('model',$target['roles'],true)||in_array('professional',$target['roles'],true))):?><a href="my-media.php">Open my private gallery</a><?php endif; ?></div><?php endif; ?>
    </section>
    <?php if($cardShop||$cardCampaigns): ?><section class="social-posts-section" id="profile-card-shop">
      <div class="social-section-heading"><h2>Card shop</h2><a href="card-storefront.php?user=<?= (int)$target['id'] ?>">View storefront</a></div>
      <?php az_render_card_campaign_teasers($cardCampaigns,'profile'); ?>
      <div class="az-card-campaign-products"><?php foreach(array_slice(array_values($cardShop),0,6) as $p)az_render_card_campaign_product($p,'profile',!empty($p['cardCampaign']['available'])?$p['cardCampaign']['id']:null); ?></div>
    </section><?php endif; ?>
    <?php if ($wishlist) az_render_model_wishlist_profile($wishlist, (int)$target['id'], $owner); ?>
    <?php if ($cards['cards']): ?>
      <section class="social-posts-section" id="profile-cards">
        <?php $galleryPath = az_creative_gallery_ready(az_db()) && az_creative_gallery_profile(az_db(),(int)$target['id'])['enabled']
            ? 'card-gallery.php?user=' : 'creator-cards.php?user='; ?>
        <div class="social-section-heading"><h2>Cards</h2><a href="<?= az_h(az_url($galleryPath . (int)$target['id'])) ?>">View all cards</a></div>
        <?php az_render_creative_card_grid(array_slice($cards['cards'], 0, 6)); ?>
      </section>
    <?php endif; ?>
  </div><aside class="social-side-column" id="social-about"><section class="social-about-card"><p class="social-eyebrow">GET TO KNOW ME</p><h2>About</h2><p class="social-about-text"><?= $bio?nl2br(az_h($bio)):($owner?'Tell your story in Account Settings.':'This member has not added a bio yet.') ?></p></section>
  <?php if($specialties):?><section class="social-about-card"><p class="social-eyebrow">WHAT I DO</p><h2>Specialties &amp; interests</h2><p class="social-about-text"><?= nl2br(az_h($specialties)) ?></p></section><?php endif; ?>
  <?php if($owner):?><section class="social-about-card social-private-note"><p class="social-eyebrow">PROFILE VISIBILITY</p><h2><?= az_h(ucfirst((string)$profile['visibility'])) ?></h2><p>Choose who sees your profile in Account Settings. Personal footage, appointments, private shoots and casting records are never displayed here.</p><a href="account-settings.php#social-profile-settings">Manage visibility</a></section><?php endif; ?>
  </aside></div>
</main>
<script type="module" src="assets/social-profile.js"></script><?php if ($viewer && $posts): ?><script type="module" src="assets/news-feed.js?v=1.77.0"></script><?php endif; ?></body></html>
