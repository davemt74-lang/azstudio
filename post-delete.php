<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/post-deletion.php';

$user = az_require_auth();
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$error = '';
$post = null;
$back = 'feed.php';
try {
    if (!in_array($method, ['GET', 'POST'], true)) throw new AzHttpError(405, 'Use GET or POST.', 'method_not_allowed');
    if ($method === 'POST') az_require_csrf();
    $input = $method === 'POST' ? $_POST : $_GET;
    $origin = az_enum($input['origin'] ?? '', ['news', 'club'], 'Post type');
    $id = az_text($input['id'] ?? '', 32, 'Post');
    if (!az_valid_id($id)) throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    $revision = az_integer($input['revision'] ?? null, 1, PHP_INT_MAX, 'Revision');
    $return = az_enum($input['returnTo'] ?? 'feed', ['feed', 'profile', 'club', 'admin'], 'Return location');
    $post = $method === 'POST'
        ? az_delete_authored_post($user, $origin, $id, $revision)
        : az_deletable_post(az_db(), $user, $origin, $id);
    $back = match ($return) {
        'profile' => 'user.php?id=' . $post['owner_id'] . '#profile-posts',
        'club' => 'creator-club.php?creator=' . $post['owner_id'] . '#club-posts',
        'admin' => 'news-admin.php',
        default => 'feed.php',
    };
    if ($method === 'POST') az_redirect($back === 'feed.php' ? 'feed.php?posted=deleted' : $back);
    if ((int)$post['revision'] !== $revision) {
        throw new AzHttpError(409, 'This post changed. Reopen the latest version before deleting it.', 'stale_post');
    }
} catch (AzHttpError $exception) {
    http_response_code($exception->status);
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    az_log_exception($exception);
    http_response_code(503);
    $error = 'This post could not be deleted. Try again later.';
}
?><!doctype html>
<html lang="en"><head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Delete post · AZHottie</title><link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/news-feed.css?v=1.77.0">
</head><body>
<main class="azh-news-page">
  <section class="azh-news-article">
    <?php if ($error !== ''): ?>
      <h1>Post unavailable</h1><p role="alert"><?= az_h($error) ?></p><a href="<?= az_h($back) ?>">Go back</a>
    <?php else: ?>
      <h1>Delete post?</h1>
      <?php if ($post['title'] !== ''): ?><p><strong><?= az_h($post['title']) ?></strong></p><?php endif; ?>
      <p>This removes the post from AZHottie. You can’t undo this.</p>
      <form class="azh-post-actions" action="post-delete.php" method="post">
        <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
        <input type="hidden" name="origin" value="<?= az_h($origin) ?>">
        <input type="hidden" name="id" value="<?= az_h($id) ?>">
        <input type="hidden" name="revision" value="<?= $revision ?>">
        <input type="hidden" name="returnTo" value="<?= az_h($return) ?>">
        <button type="submit" class="azh-news-button azh-post-delete-button">Delete post</button>
        <a class="azh-news-button azh-news-button-quiet" href="<?= az_h($back) ?>">Cancel</a>
      </form>
    <?php endif; ?>
  </section>
</main></body></html>
