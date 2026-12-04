<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/creative-card-links.php';
require_once __DIR__ . '/includes/universal-header.php';
require_once __DIR__ . '/includes/member-layout.php';
require_once __DIR__ . '/includes/watch-views.php';

$user = az_require_auth();
$admin = az_has_role($user, 'admin');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$preview = isset($_GET['preview']);
$article = null;
$feed = null;
$error = '';
try {
    if (isset($_GET['post']) || $preview) {
        $article = az_news_read(az_text($_GET[$preview ? 'preview' : 'post'], 32, 'Post'), $user, $preview);
    } else {
        $feed = az_member_news_feed($user, $_GET);
    }
} catch (AzHttpError $exception) {
    http_response_code($exception->status);
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    az_log_exception($exception);
    http_response_code(503);
    $error = 'The news feed is temporarily unavailable. Please try again shortly.';
}
$olderUrl = $feed && $feed['nextCursor'] ? 'feed.php?' . http_build_query(['source' => $feed['source'], 'search' => $feed['search'], 'cursor' => $feed['nextCursor']]) : null;
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <meta name="theme-color" content="#ffffff">
  <title><?= az_h($article ? $article['title'] : 'News feed') ?> · AZHottie</title>
  <link rel="icon" href="assets/favicon.svg">
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="assets/universal-header.css?v=1.18.1">
  <link rel="stylesheet" href="assets/member-layout.css?v=1.57.1">
  <link rel="stylesheet" href="assets/news-feed.css?v=1.61.0">
  <link rel="stylesheet" href="assets/post-card.css?v=1.75.0">
  <link rel="stylesheet" href="assets/feed-engagement.css?v=1.62.0">
</head>
<body data-page="feed">
<?php az_render_universal_header('feed', $user); az_render_member_layout_open('feed', $user); ?>
<main class="azh-news-page" id="main-content">
  <?php if ($error !== ''): ?>
    <section class="azh-feed-empty" role="alert"><h1>Feed unavailable</h1><p><?= az_h($error) ?></p><a class="azh-news-button" href="feed.php">Back to the feed</a></section>
  <?php elseif ($article): ?>
    <a class="azh-news-back" href="feed.php">Back to the news feed</a>
    <?php if ($preview): ?><div class="azh-news-preview-note" role="status">Post preview <a href="news-admin.php?edit=<?= az_h($article['id']) ?>">Continue editing</a></div><?php endif; ?>
    <article class="azh-news-article">
      <div class="azh-news-meta"><span class="azh-feed-source" data-module="news">News</span><span>AZHottie Studio</span><?php if ($article['published_at']): ?><time datetime="<?= az_h($article['published_at']) ?>"><?= az_h(az_watch_date($article['published_at'])) ?></time><?php endif; ?></div>
      <?php if ($article['title'] !== ''): ?><h1><?= az_h($article['title']) ?></h1><?php else: ?><h1 class="sr-only">AZHottie Studio post</h1><?php endif; ?>
      <?php if ($article['summary'] !== ''): ?><p class="azh-news-summary"><?= az_h($article['summary']) ?></p><?php endif; ?>
      <?php if ($article['cover_storage_name']): ?><img class="azh-news-cover" src="news-media.php?id=<?= az_h($article['id']) ?>&amp;v=<?= (int)$article['revision'] ?><?= $preview ? '&amp;preview=1' : '' ?>" alt="<?= az_h($article['cover_alt'] ?: $article['title']) ?>"><?php endif; ?>
      <div class="azh-news-body"><?= nl2br(az_h($article['body'])) ?></div>
      <?php if ($article['kind'] === 'card') az_render_news_post_card($article['id'], $preview); ?>
      <?php if ($article['kind'] === 'video' && $article['media_id']): ?><div class="azh-feed-player"><video controls playsinline preload="none" src="news-media.php?id=<?= az_h($article['id']) ?>&amp;type=video<?= $preview ? '&amp;preview=1' : '' ?>" aria-label="<?= az_h($article['title'] ?: 'Post video') ?>"></video></div><?php endif; ?>
      <?php if ($article['product_id']): $product = az_news_product($article['product_id']); ?>
        <?php if ($product): ?><div class="azh-feed-product"><strong><?= az_h($product['title']) ?></strong><span>$<?= number_format($product['priceCents'] / 100, 2) ?> USD</span><a href="shop-product.php?id=<?= az_h($product['id']) ?>">View product</a></div><?php endif; ?>
      <?php endif; ?>
      <?php if ($admin): ?><a class="azh-news-button azh-news-button-quiet" href="news-admin.php?edit=<?= az_h($article['id']) ?>">Edit post</a><?php endif; ?>
      <?php if (!$preview): az_render_feed_engagement('news', $article['id'], $user); endif; ?>
    </article>
  <?php else: ?>
    <header class="azh-news-heading">
      <div><p class="azh-news-eyebrow">AZHOTTIE COMMUNITY</p><h1>Your news feed<span>.</span></h1><p>Studio updates, creator posts, interviews, and videos.</p></div>
      <?php if ($admin): ?><a class="azh-news-button" href="news-admin.php">Create post</a><?php elseif (az_has_role($user, 'model')): ?><a class="azh-news-button" href="creator-club.php#club-create">Create post</a><?php endif; ?>
    </header>
    <div class="azh-feed-toolbar">
      <nav class="azh-feed-filters" aria-label="Feed sources">
        <?php foreach (['all' => 'All posts', 'news' => 'Studio posts', 'club' => 'Creator Clubs', 'production' => 'Interviews & edits', 'creator' => 'Model videos', 'products' => 'Products','promotions'=>'Shop offers'] as $key => $label): ?>
          <a href="feed.php?<?= az_h(http_build_query(['source' => $key, 'search' => $feed['search']])) ?>"<?= $feed['source'] === $key ? ' aria-current="page"' : '' ?>><?= az_h($label) ?></a>
        <?php endforeach; ?>
      </nav>
      <form class="azh-feed-search" method="get" action="feed.php" role="search">
        <label class="sr-only" for="feed-search">Search the news feed</label>
        <input type="hidden" name="source" value="<?= az_h($feed['source']) ?>">
        <input type="search" id="feed-search" name="search" value="<?= az_h($feed['search']) ?>" maxlength="120" placeholder="Search the feed">
        <button type="submit">Search</button>
      </form>
    </div>
    <?php if (!$feed['posts']): ?>
      <section class="azh-feed-empty"><h2><?= $feed['search'] !== '' ? 'No posts found' : 'You’re all caught up' ?></h2><p><?= $feed['search'] !== '' ? 'Try another search or browse all posts.' : 'New studio posts and published videos will appear here.' ?></p><?php if ($feed['search'] !== '' || $feed['source'] !== 'all' || $feed['page'] > 1): ?><a class="azh-news-button azh-news-button-quiet" href="feed.php">See all posts</a><?php endif; ?></section>
    <?php else: ?>
      <div class="azh-feed-layout">
        <div class="azh-feed-posts">
          <?php foreach ($feed['posts'] as $post): ?>
            <article class="azh-feed-card" data-post-id="<?= az_h($post['id']) ?>" data-post-key="<?= az_h($post['origin'] . '/' . $post['id']) ?>">
              <div class="azh-news-meta"><span class="azh-feed-source" data-module="<?= az_h($post['module']) ?>"><?= az_h($post['moduleLabel']) ?></span><span><?= az_h($post['credit']) ?></span><time datetime="<?= az_h($post['publishedAt']) ?>"><?= az_h(az_watch_date($post['publishedAt'])) ?></time></div>
              <?php if ($post['title'] !== ''): ?><h2><a href="<?= az_h($post['url']) ?>"><?= az_h($post['title']) ?></a></h2><?php endif; ?>
              <?php if ($post['origin'] === 'club'): ?><p class="azh-feed-audience"><?= az_h($post['audienceLabel']) ?></p><?php endif; ?>
              <?php if ($post['excerpt'] !== ''): ?><p class="azh-feed-excerpt"><?= az_h($post['excerpt']) ?></p><?php endif; ?>
              <?php if ($post['origin'] === 'news' && $post['kind'] === 'card') az_render_news_post_card($post['id']); ?>
              <?php if ($post['mediaUrl']): ?>
                <div class="watch-player azh-feed-player"><video controls playsinline preload="none" src="<?= az_h($post['mediaUrl']) ?>"<?= $post['coverUrl'] ? ' poster="' . az_h($post['coverUrl']) . '"' : '' ?><?php if (in_array($post['origin'], ['production', 'creator'], true)): ?> data-engagement-kind="<?= az_h($post['origin']) ?>" data-engagement-id="<?= az_h($post['id']) ?>" data-engagement-csrf="<?= az_h(az_csrf_token()) ?>"<?php endif; ?> aria-label="<?= az_h($post['title'] ?: 'Post video') ?>"></video></div>
              <?php elseif ($post['coverUrl']): ?>
                <a class="azh-feed-cover-link" href="<?= az_h($post['url']) ?>"><img class="azh-news-cover" src="<?= az_h($post['coverUrl']) ?>" alt="<?= az_h($post['coverAlt'] ?: $post['title']) ?>" loading="lazy"></a>
              <?php endif; ?>
              <?php if ($post['product']): ?><div class="azh-feed-product"><strong><?= az_h($post['product']['title']) ?></strong><span>$<?= number_format($post['product']['priceCents'] / 100, 2) ?> USD</span></div><?php endif; ?>
              <div class="azh-feed-card-foot"><a href="<?= az_h($post['url']) ?>"><?= $post['product'] ? 'View product' : ($post['origin'] === 'club' ? 'Visit club' : ($post['origin'] === 'news' ? 'Open post' : ($post['origin']==='promotion'?'Shop offer':'Open video'))) ?></a><?php if ($post['mediaUrl'] && $post['durationMs'] > 0): ?><span><?= az_h(az_watch_duration($post['durationMs'])) ?></span><?php endif; ?></div>
              <?php if ($post['origin'] === 'club') az_render_creative_club_card($post['id'], $user); ?>
              <?php az_render_feed_engagement($post['origin'], $post['id'], $user); ?>
            </article>
          <?php endforeach; ?>
        </div>
        <aside class="azh-feed-aside" aria-label="Your AZHottie workspace"><h2>Your AZHottie</h2><a href="dashboard.php">My dashboard</a><a href="shop.php">Shop the collection</a><?php if (az_has_role($user, 'model')): ?><a href="my-videos.php">My Videos</a><?php endif; ?><?php if ($admin): ?><a href="news-admin.php">Manage news posts</a><a href="admin-studio.php">Admin Studio</a><?php endif; ?></aside>
      </div>
    <?php endif; ?>
    <div class="azh-news-pagination" aria-label="More feed posts">
      <?php if ($olderUrl): ?><a class="azh-news-button azh-news-button-quiet" rel="next" data-feed-more href="<?= az_h($olderUrl) ?>">Load more</a><?php endif; ?>
      <p id="feed-load-status" role="status" aria-live="polite"></p>
    </div>
  <?php endif; ?>
</main>
<?php az_render_member_layout_close(); ?>
<script type="module" src="assets/news-feed.js?v=1.62.0"></script>
</body>
</html>
