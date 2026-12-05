<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/universal-header.php';
require_once __DIR__ . '/includes/member-layout.php';
require_once __DIR__ . '/includes/watch-views.php';
require_once __DIR__ . '/includes/news-composer-view.php';
require_once __DIR__ . '/includes/news-feed-view.php';

$user = az_require_admin();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$form = az_news_composer_default();
$fromFeed = ($_POST['returnTo'] ?? '') === 'feed';
$json = $fromFeed && str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
$error = '';
$cardFields = [];
$filter = 'all';
$page = 1;
try {
    $edit = az_text($_GET['edit'] ?? '', 32, 'Post');
    if ($edit !== '') $form = az_news_row($edit);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new AzHttpError(413, 'This upload exceeds the server limit. Choose a smaller photo or upload your video to the media library.', 'upload_too_large');
        }
        az_require_csrf();
        $lock = az_community_lock();
        try {
            $fresh = az_current_user();
            if (!$fresh || !az_has_role($fresh, 'admin')) throw new AzHttpError(403, 'Your admin access changed. Sign in again.', 'role_required');
            $saved = az_news_save($_POST, $fresh, $_FILES['cover'] ?? null);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $destination = $fromFeed ? 'feed.php?posted=' . $saved['state'] : 'news-admin.php?edit=' . $saved['id'] . '&saved=' . $saved['state'];
        if ($json) az_json(['ok' => true, 'redirect' => az_url($destination)]);
        az_redirect($destination);
    }
    $filter = az_enum($_GET['state'] ?? 'all', ['all', 'draft', 'published'], 'Post filter');
    $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
} catch (AzHttpError $exception) {
    if ($json) az_json(['ok' => false, 'error' => ['message' => $exception->getMessage()]], $exception->status);
    http_response_code($exception->status);
    $error = $exception->getMessage();
    foreach (['id', 'revision', 'title', 'body', 'kind', 'media_id', 'product_id', 'cover_alt'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) $form[$field] = $_POST[$field];
    }
    $cardFields = array_intersect_key($_POST, ['card_id' => true, 'card_revision' => true]);
} catch (Throwable $exception) {
    az_log_exception($exception);
    if ($json) az_json(['ok' => false, 'error' => ['message' => 'The post could not be saved. Your entered text is still here.']], 503);
    http_response_code(503);
    $error = 'The post could not be saved. Your entered text is retained below.';
    foreach (['title', 'body', 'cover_alt'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) $form[$field] = $_POST[$field];
    }
}
$where = $filter === 'all' ? " WHERE state<>'deleted'" : ' WHERE state=?';
$params = $filter === 'all' ? [] : [$filter];
$count = az_db()->prepare('SELECT COUNT(*) FROM news_posts' . $where);
$count->execute($params);
$total = (int)$count->fetchColumn();
$query = az_db()->prepare('SELECT id,title,body,kind,state,updated_at FROM news_posts' . $where . ' ORDER BY updated_at DESC,id DESC LIMIT 12 OFFSET ' . (($page - 1) * 12));
$query->execute($params);
$posts = $query->fetchAll();
$cardsReady = az_post_cards_ready(az_db());
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow">
  <meta name="theme-color" content="#ffffff">
  <title>Posts · AZHottie Admin</title>
  <link rel="icon" href="assets/favicon.svg">
  <link rel="stylesheet" href="assets/style.css">
  <link rel="stylesheet" href="assets/universal-header.css?v=1.18.1">
  <link rel="stylesheet" href="assets/member-layout.css?v=1.57.1">
  <link rel="stylesheet" href="assets/news-feed.css?v=1.77.0">
  <link rel="stylesheet" href="assets/post-card.css?v=1.75.0">
</head>
<body data-page="news-admin">
<?php az_render_universal_header('news-admin', $user); az_render_member_layout_open('news-admin', $user); ?>
<main class="azh-news-page" id="main-content">
  <header class="azh-news-heading"><div><p class="azh-news-eyebrow">ADMIN STUDIO</p><h1>Posts<span>.</span></h1><p>Share an update, photo, video, product, or card with your members.</p></div><a class="azh-news-button azh-news-button-quiet" href="feed.php">Open news feed</a></header>
  <?php if ($error !== ''): ?><div class="azh-news-error" role="alert"><?= az_h($error) ?></div><?php endif; ?>
  <?php if (($_GET['saved'] ?? '') === 'published'): ?><p class="azh-news-success" role="status">Your post is published in the main feed.</p><?php elseif (($_GET['saved'] ?? '') === 'draft'): ?><p class="azh-news-success" role="status">Your draft is saved.</p><?php endif; ?>
  <div class="azh-post-admin-layout">
    <section class="azh-post-editor" aria-labelledby="post-editor-title">
      <div class="azh-post-editor-heading"><h2 id="post-editor-title"><?= (int)$form['revision'] > 0 ? 'Edit post' : 'Create a post' ?></h2><span class="azh-post-state"><?= $form['state'] === 'published' ? 'Published' : 'Draft' ?></span>
        <?php if (!empty($form['author_id']) && (int)$form['revision'] > 0) az_render_post_menu([
            'origin' => 'news', 'id' => $form['id'], 'ownerId' => $form['author_id'], 'revision' => $form['revision'],
        ], $user, 'admin'); ?>
      </div>
      <?php az_render_news_composer((int)$user['id'], $form, $cardFields, $fromFeed); ?>
    </section>
    <aside class="azh-post-history" aria-labelledby="post-history-title">
      <div class="azh-post-editor-heading"><h2 id="post-history-title">Your posts</h2><a href="news-admin.php">New post</a></div>
      <nav class="azh-feed-filters" aria-label="Post status"><?php foreach (['all' => 'All', 'published' => 'Published', 'draft' => 'Drafts'] as $value => $label): ?><a href="news-admin.php?state=<?= $value ?>"<?= $filter === $value ? ' aria-current="page"' : '' ?>><?= $label ?></a><?php endforeach; ?></nav>
      <?php if (!$posts): ?><p class="azh-news-muted">Your saved posts will appear here.</p><?php endif; ?>
      <?php foreach ($posts as $post): ?><a class="azh-post-history-item" href="news-admin.php?edit=<?= az_h($post['id']) ?>"<?= $post['id'] === $form['id'] ? ' aria-current="page"' : '' ?>><span><?= az_h(ucfirst($post['kind'])) ?> · <?= az_h(ucfirst($post['state'])) ?></span><strong><?= az_h($post['title'] ?: az_news_excerpt($post['body'], 80) ?: ucfirst($post['kind']) . ' post') ?></strong><time datetime="<?= az_h($post['updated_at']) ?>"><?= az_h(az_watch_date($post['updated_at'])) ?></time></a><?php endforeach; ?>
      <?php if ($page > 1 || $page * 12 < $total): ?><nav class="azh-news-pagination" aria-label="Admin post pages"><?php if ($page > 1): ?><a href="news-admin.php?state=<?= $filter ?>&amp;page=<?= $page - 1 ?>">Previous</a><?php endif; ?><?php if ($page * 12 < $total): ?><a href="news-admin.php?state=<?= $filter ?>&amp;page=<?= $page + 1 ?>">Next</a><?php endif; ?></nav><?php endif; ?>
    </aside>
  </div>
</main>
<?php az_render_member_layout_close(); ?>
<?php if ($cardsReady) az_render_post_card_picker(); ?>
<script type="module" src="assets/post-composer.js?v=1.77.0"></script>
</body>
</html>
