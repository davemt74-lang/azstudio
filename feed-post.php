<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/universal-header.php';
require_once __DIR__ . '/includes/member-layout.php';
require_once __DIR__ . '/includes/news-feed-view.php';
$user = az_require_auth();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex,nofollow');
$post = null;
$error = '';
try {
    [$origin, $id] = az_feed_engagement_identity(['origin' => $_GET['origin'] ?? '', 'postId' => $_GET['id'] ?? '']);
    $post = az_feed_engagement_source($user, $origin, $id);
} catch (AzHttpError $exception) {
    http_response_code($exception->status);
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    az_log_exception($exception);
    http_response_code(503);
    $error = 'This post is temporarily unavailable. Please try again shortly.';
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow"><title>Conversation · AZHottie</title>
  <link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/universal-header.css?v=1.18.1">
  <link rel="stylesheet" href="assets/news-feed.css?v=1.77.0">
  <link rel="stylesheet" href="assets/feed-engagement.css?v=1.62.0">
  <link rel="stylesheet" href="assets/post-card.css?v=1.78.0">
</head>
<body data-page="feed-post">
<?php az_render_universal_header('feed', $user); az_render_member_layout_open('feed', $user); ?>
<main class="azh-news-page" id="main-content"><a class="azh-news-back" href="feed.php">Back to the feed</a>
  <?php if ($error !== ''): ?><section class="azh-feed-empty" role="alert"><h1>Post unavailable</h1><p><?= az_h($error) ?></p></section>
  <?php else: ?>
    <article class="azh-feed-card">
      <div class="azh-news-meta"><span class="azh-feed-source"><?= az_h($post['moduleLabel']) ?></span><span><?= az_h($post['credit']) ?></span><time datetime="<?= az_h($post['publishedAt']) ?>"><?= az_h(az_watch_date($post['publishedAt'])) ?></time>
        <?php az_render_post_menu($post + ['url' => $post['originalUrl'], 'linkLabel' => 'Open original post'], $user); ?>
      </div>
      <?php if ($post['title'] !== ''): ?><h1><?= az_h($post['title']) ?></h1><?php else: ?><h1 class="sr-only">Post conversation</h1><?php endif; ?>
      <p class="azh-feed-excerpt"><?= az_h($post['body']) ?></p>
      <?php if ($post['origin'] === 'news' && ($post['kind'] ?? '') === 'card') az_render_news_post_card($post['id'], $user); ?>
      <?php if ($post['origin'] === 'club') az_render_creative_club_card($post['id'], $user); ?>
      <?php if ($post['mediaUrl']): ?><div class="azh-feed-player"><video controls playsinline preload="none" src="<?= az_h($post['mediaUrl']) ?>"<?= $post['coverUrl'] ? ' poster="' . az_h($post['coverUrl']) . '"' : '' ?> aria-label="<?= az_h($post['title'] ?: 'Post video') ?>"></video></div>
      <?php elseif ($post['coverUrl']): ?><img class="azh-news-cover" src="<?= az_h($post['coverUrl']) ?>" alt="" loading="lazy"><?php endif; ?>
      <?php if ($post['product']): ?><div class="azh-feed-product"><strong><?= az_h($post['product']['title']) ?></strong><span>$<?= number_format($post['product']['priceCents'] / 100, 2) ?> USD</span><a href="shop-product.php?id=<?= az_h($post['product']['id']) ?>">View product</a></div><?php endif; ?>
      <div class="azh-feed-card-foot"><a href="<?= az_h($post['originalUrl']) ?>">Open original post</a></div>
      <?php az_render_feed_engagement($post['origin'], $post['id'], $user); ?>
    </article>
  <?php endif; ?>
</main>
<?php az_render_member_layout_close(); ?>
<script type="module" src="assets/feed-engagement.js?v=1.62.0"></script>
</body>
</html>
