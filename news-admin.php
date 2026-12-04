<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/universal-header.php';
require_once __DIR__ . '/includes/member-layout.php';
require_once __DIR__ . '/includes/watch-views.php';
require_once __DIR__ . '/includes/creative-card-links.php';

$user = az_require_admin();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$form = ['id' => az_id(), 'revision' => 0, 'title' => '', 'body' => '', 'summary' => '',
    'state' => 'draft', 'kind' => 'post', 'media_id' => '', 'product_id' => '',
    'cover_storage_name' => null, 'cover_alt' => ''];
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
        az_redirect('news-admin.php?edit=' . $saved['id'] . '&saved=' . $saved['state']);
    }
    $filter = az_enum($_GET['state'] ?? 'all', ['all', 'draft', 'published'], 'Post filter');
    $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
} catch (AzHttpError $exception) {
    http_response_code($exception->status);
    $error = $exception->getMessage();
    foreach (['id', 'revision', 'title', 'body', 'kind', 'media_id', 'product_id', 'cover_alt'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) $form[$field] = $_POST[$field];
    }
    $cardFields = array_intersect_key($_POST, ['card_id' => true, 'card_revision' => true]);
} catch (Throwable $exception) {
    az_log_exception($exception);
    http_response_code(503);
    $error = 'The post could not be saved. Your entered text is retained below.';
    foreach (['title', 'body', 'cover_alt'] as $field) {
        if (isset($_POST[$field]) && is_string($_POST[$field])) $form[$field] = $_POST[$field];
    }
}
$where = $filter === 'all' ? '' : ' WHERE state=?';
$params = $filter === 'all' ? [] : [$filter];
$count = az_db()->prepare('SELECT COUNT(*) FROM news_posts' . $where);
$count->execute($params);
$total = (int)$count->fetchColumn();
$query = az_db()->prepare('SELECT id,title,body,kind,state,updated_at FROM news_posts' . $where . ' ORDER BY updated_at DESC,id DESC LIMIT 12 OFFSET ' . (($page - 1) * 12));
$query->execute($params);
$posts = $query->fetchAll();
$media = az_personal_media_list((int)$user['id']);
if (!empty($form['media_id']) && !in_array($form['media_id'], array_column($media, 'id'), true)) {
    try { $media[] = az_personal_media_data(az_personal_media_row($form['media_id'], (int)$form['media_owner_id'])); }
    catch (AzHttpError $exception) { /* The saved selection remains visible as unavailable below. */ }
}
$choices = array_filter(az_shop_homepage_product_choices(az_db()), static fn(array $product): bool => !$product['demo']);
$products = array_values(az_news_products(array_column($choices, 'id')));
if (!empty($form['product_id']) && !in_array($form['product_id'], array_column($products, 'id'), true)) {
    $selected = az_news_product($form['product_id']);
    if ($selected) $products[] = $selected;
}
$published = $form['state'] === 'published';
$cardsReady = az_post_cards_ready(az_db());
$selection = $form['kind'] === 'card' && (int)$form['revision'] > 0 ? az_post_card_attachment(az_db(), 'news', $form['id']) : null;
if (is_string($cardFields['card_id'] ?? null) && ($selection['card_id'] ?? '') !== $cardFields['card_id']) {
    $selection = $cardFields['card_id'] === '' ? null : ['card_id' => $cardFields['card_id'],
        'card_revision' => is_string($cardFields['card_revision'] ?? null) ? $cardFields['card_revision'] : 0, 'name' => 'Card selected'];
}
$postTypes = ['post' => 'Text', 'photo' => 'Photo', 'video' => 'Video', 'product' => 'Product'];
if ($cardsReady || $form['kind'] === 'card') $postTypes['card'] = 'Card';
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
  <link rel="stylesheet" href="assets/news-feed.css?v=1.75.0">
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
      <div class="azh-post-editor-heading"><h2 id="post-editor-title"><?= (int)$form['revision'] > 0 ? 'Edit post' : 'Create a post' ?></h2><span class="azh-post-state"><?= $published ? 'Published' : 'Draft' ?></span></div>
      <form class="azh-post-composer" id="azh-post-composer" method="post" action="news-admin.php<?= (int)$form['revision'] > 0 ? '?edit=' . az_h($form['id']) : '' ?>" enctype="multipart/form-data" data-csrf="<?= az_h(az_csrf_token()) ?>">
        <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= az_h($form['id']) ?>">
        <input type="hidden" name="revision" value="<?= az_h((string)$form['revision']) ?>">
        <fieldset class="azh-post-type"><legend>Post type</legend>
          <?php foreach ($postTypes as $kind => $label): ?>
            <label><input type="radio" name="kind" value="<?= $kind ?>"<?= $form['kind'] === $kind ? ' checked' : '' ?>><span><?= $label ?></span></label>
          <?php endforeach; ?>
        </fieldset>
        <label class="azh-composer-field">Your post<textarea name="body" id="post-body" maxlength="6000" rows="6" placeholder="What’s happening at AZHottie?"><?= az_h($form['body']) ?></textarea></label>
        <label class="azh-composer-field">Headline (optional)<input name="title" maxlength="200" value="<?= az_h($form['title']) ?>"></label>
        <section class="azh-composer-attachment" data-post-kind="photo" aria-label="Post photo">
          <label class="azh-composer-field">Add a photo<input type="file" name="cover" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG, or WebP up to 5 MB.</small></label>
          <label class="azh-composer-field">Photo description<input name="cover_alt" maxlength="240" value="<?= az_h($form['cover_alt']) ?>"></label>
          <?php if ($form['cover_storage_name']): ?><img class="azh-composer-photo" src="news-media.php?id=<?= az_h($form['id']) ?>&amp;preview=1&amp;v=<?= (int)$form['revision'] ?>" alt="<?= az_h($form['cover_alt']) ?>"><label class="azh-composer-check"><input type="checkbox" name="remove_cover" value="1"> Remove photo</label><?php endif; ?>
        </section>
        <section class="azh-composer-attachment" data-post-kind="video" aria-label="Post video">
          <label class="azh-composer-field">Choose a video<select name="media_id" id="post-media"><option value="">Choose from your media library</option><?php foreach ($media as $item): ?><option value="<?= az_h($item['id']) ?>"<?= $form['media_id'] === $item['id'] ? ' selected' : '' ?>><?= az_h($item['title']) ?></option><?php endforeach; ?><?php if ($form['media_id'] && !in_array($form['media_id'], array_column($media, 'id'), true)): ?><option value="<?= az_h($form['media_id']) ?>" selected>Saved video is unavailable</option><?php endif; ?></select></label>
          <label class="azh-composer-field">Or upload a video<input type="file" id="post-video-upload" accept="video/mp4,video/webm,video/quicktime,video/ogg"></label>
          <p id="post-upload-status" role="status" aria-live="polite"></p><button class="azh-news-button azh-news-button-quiet" type="button" id="post-upload-retry" hidden>Retry upload</button>
          <a class="azh-news-text-link" href="my-media.php" target="_blank" rel="noopener">Open media library</a>
        </section>
        <section class="azh-composer-attachment" data-post-kind="product" aria-label="Post product">
          <label class="azh-composer-field">Feature a product<select name="product_id"><option value="">Choose a shop product</option><?php foreach ($products as $product): ?><option value="<?= az_h($product['id']) ?>"<?= $form['product_id'] === $product['id'] ? ' selected' : '' ?>><?= az_h($product['title']) ?></option><?php endforeach; ?></select><small>Published product posts link to the current shop listing.</small></label>
        </section>
        <?php if (isset($postTypes['card'])): ?><section class="azh-composer-attachment" data-post-kind="card" aria-label="Post card">
          <?php if ($cardsReady): az_render_post_card_selection($selection); else: ?><p>Card attachments are temporarily unavailable.</p><?php endif; ?>
        </section><?php endif; ?>
        <div class="azh-composer-audience"><span class="azh-feed-source" data-module="news">Studio posts</span><span>Audience · All signed-in members</span></div>
        <div class="azh-post-actions">
          <?php if ($published): ?><button class="azh-news-button" type="submit" name="action" value="save">Update post</button><button class="azh-news-button azh-news-button-quiet" type="submit" name="action" value="unpublish">Unpublish</button><?php else: ?><button class="azh-news-button" type="submit" name="action" value="publish">Post</button><button class="azh-news-button azh-news-button-quiet" type="submit" name="action" value="save">Save draft</button><?php endif; ?>
          <?php if ((int)$form['revision'] > 0): ?><a class="azh-news-text-link" href="feed.php?preview=<?= az_h($form['id']) ?>" target="_blank" rel="noopener">Preview saved post</a><?php endif; ?>
        </div>
      </form>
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
<script type="module" src="assets/post-composer.js?v=1.61.0"></script>
</body>
</html>
