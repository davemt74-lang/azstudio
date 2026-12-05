<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/universal-header.php';
require_once __DIR__ . '/includes/member-layout.php';
require_once __DIR__ . '/includes/news-feed-view.php';
require_once __DIR__ . '/includes/feed-composer-view.php';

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
$composerLink = $feed ? ($admin ? 'news-admin.php' : (az_has_role($user, 'model') ? 'creator-club.php#club-create' : null)) : null;
$notice = match ($_GET['posted'] ?? '') {
    'published' => 'Your post is published.',
    'draft' => 'Your draft is saved.',
    'review' => 'Your post was submitted for review.',
    'deleted' => 'Your post was deleted.',
    default => null,
};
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
  <link rel="stylesheet" href="assets/universal-header.css?v=1.77.0">
  <link rel="stylesheet" href="assets/news-feed.css?v=1.77.0">
  <link rel="stylesheet" href="assets/post-card.css?v=1.78.0">
  <link rel="stylesheet" href="assets/feed-engagement.css?v=1.62.0">
  <?php if ($composerLink && az_has_role($user, 'model')): ?><link rel="stylesheet" href="assets/creator-club.css?v=1.61.0"><?php endif; ?>
</head>
<body data-page="feed">
<?php az_render_universal_header('feed', $user, composeHref: $composerLink); az_render_member_layout_open('feed', $user, $feed === null); ?>
<main class="azh-news-page<?= $feed ? ' azh-news-stream' : '' ?>" id="main-content"<?= $feed ? ' data-post-stream="feed"' : '' ?>>
  <?php if ($error !== ''): ?>
    <section class="azh-feed-empty" role="alert"><h1>Feed unavailable</h1><p><?= az_h($error) ?></p><a class="azh-news-button" href="feed.php">Back to the feed</a></section>
  <?php elseif ($article): ?>
    <a class="azh-news-back" href="feed.php">Back to the news feed</a>
    <?php if ($preview): ?><div class="azh-news-preview-note" role="status">Post preview <a href="news-admin.php?edit=<?= az_h($article['id']) ?>">Continue editing</a></div><?php endif; ?>
    <article class="azh-news-article">
      <div class="azh-news-meta"><span class="azh-feed-source" data-module="news">News</span><span>AZHottie Studio</span><?php if ($article['published_at']): ?><time datetime="<?= az_h($article['published_at']) ?>"><?= az_h(az_watch_date($article['published_at'])) ?></time><?php endif; ?>
        <?php az_render_post_menu(['origin' => 'news', 'id' => $article['id'], 'ownerId' => $article['author_id'], 'revision' => $article['revision'],
            'url' => $preview ? null : az_url('feed-post.php?origin=news&id=' . $article['id']), 'linkLabel' => 'Open conversation'], $user); ?>
      </div>
      <?php if ($article['title'] !== ''): ?><h1><?= az_h($article['title']) ?></h1><?php else: ?><h1 class="sr-only">AZHottie Studio post</h1><?php endif; ?>
      <?php if ($article['summary'] !== ''): ?><p class="azh-news-summary"><?= az_h($article['summary']) ?></p><?php endif; ?>
      <?php if ($article['cover_storage_name']): ?><img class="azh-news-cover" src="news-media.php?id=<?= az_h($article['id']) ?>&amp;v=<?= (int)$article['revision'] ?><?= $preview ? '&amp;preview=1' : '' ?>" alt="<?= az_h($article['cover_alt'] ?: $article['title']) ?>"><?php endif; ?>
      <div class="azh-news-body"><?= nl2br(az_h($article['body'])) ?></div>
      <?php if ($article['kind'] === 'card') az_render_news_post_card($article['id'], $user, $preview); ?>
      <?php if ($article['kind'] === 'video' && $article['media_id']): ?><div class="azh-feed-player"><video controls playsinline preload="none" src="news-media.php?id=<?= az_h($article['id']) ?>&amp;type=video<?= $preview ? '&amp;preview=1' : '' ?>" aria-label="<?= az_h($article['title'] ?: 'Post video') ?>"></video></div><?php endif; ?>
      <?php if ($article['product_id']): $product = az_news_product($article['product_id']); ?>
        <?php if ($product): ?><div class="azh-feed-product"><strong><?= az_h($product['title']) ?></strong><span>$<?= number_format($product['priceCents'] / 100, 2) ?> USD</span><a href="shop-product.php?id=<?= az_h($product['id']) ?>">View product</a></div><?php endif; ?>
      <?php endif; ?>
      <?php if ($admin): ?><a class="azh-news-button azh-news-button-quiet" href="news-admin.php?edit=<?= az_h($article['id']) ?>">Edit post</a><?php endif; ?>
      <?php if (!$preview): az_render_feed_engagement('news', $article['id'], $user); endif; ?>
    </article>
  <?php else: ?>
    <h1 class="sr-only">Your news feed.</h1>
    <?php if (!$feed['posts']): ?>
      <section class="azh-feed-empty"><h2><?= $feed['search'] !== '' ? 'No posts found' : 'You’re all caught up' ?></h2><p><?= $feed['search'] !== '' ? 'Try another search or browse all posts.' : 'New studio posts and published videos will appear here.' ?></p><?php if ($feed['search'] !== '' || $feed['source'] !== 'all' || $feed['page'] > 1): ?><a class="azh-news-button azh-news-button-quiet" href="feed.php">See all posts</a><?php endif; ?></section>
    <?php else: ?>
      <div class="azh-feed-posts">
        <?php foreach ($feed['posts'] as $post) az_render_feed_post($post, $user); ?>
      </div>
    <?php endif; ?>
    <div class="azh-news-pagination" aria-label="More feed posts">
      <?php if ($olderUrl): ?><a class="azh-news-button azh-news-button-quiet" rel="next" data-feed-more href="<?= az_h($olderUrl) ?>">Load more</a><?php endif; ?>
      <p id="feed-load-status" role="status" aria-live="polite"></p>
    </div>
  <?php endif; ?>
</main>
<?php az_render_member_layout_close($feed === null); ?>
<?php if ($composerLink) az_render_feed_composer($user); ?>
<?php if ($feed && $notice): ?><p class="azh-feed-notice" data-feed-notice role="status"><?= az_h($notice) ?></p><?php endif; ?>
<script type="module" src="assets/news-feed.js?v=1.77.0"></script>
</body>
</html>
