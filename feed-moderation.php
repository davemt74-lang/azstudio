<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/universal-header.php';
require_once __DIR__ . '/includes/member-layout.php';
require_once __DIR__ . '/includes/watch-views.php';
$user = az_require_admin();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex,nofollow');
$error = '';
$state = 'open';
$report = '';
$nextCursor = '';
$rows = [];
try {
    $state = az_enum($_GET['state'] ?? 'open', ['open', 'hidden', 'history'], 'Moderation filter');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf();
        $lock = az_community_lock();
        try {
            $fresh = az_current_user();
            if (!$fresh) throw new AzHttpError(401, 'Sign in again to continue.', 'authentication_required');
            $action = az_enum($_POST['action'] ?? '', ['moderate', 'dismiss'], 'Moderation action');
            az_feed_engagement_mutate($fresh, $action, $_POST);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        az_redirect('feed-moderation.php?state=' . $state . '&saved=1');
    }
    $report = az_text($_GET['report'] ?? '', 32, 'Report');
    if ($report !== '' && !az_valid_id($report)) throw new AzHttpError(404, 'This report is unavailable.', 'not_found');
    if ($state === 'hidden' && $report === '') {
        $select = "SELECT c.*,u.name AS author_name,NULL AS report_id,NULL AS report_revision,
            NULL AS reported_revision,'' AS reason,'' AS detail,'hidden' AS report_state,c.updated_at AS reported_at";
        $from = " FROM feed_comments c JOIN users u ON u.id=c.user_id WHERE c.state='hidden'";
        $args = [];
        $orderDate = 'c.updated_at';
        $orderId = 'c.id';
    } else {
        $select = 'SELECT c.*,u.name AS author_name,r.id AS report_id,r.revision AS report_revision,
            r.comment_revision AS reported_revision,r.reason,r.detail,r.state AS report_state,r.created_at AS reported_at';
        $from = ' FROM feed_comment_reports r JOIN feed_comments c ON c.id=r.comment_id JOIN users u ON u.id=c.user_id WHERE ';
        $args = [];
        if ($report !== '') { $from .= 'r.id=?'; $args[] = $report; }
        else $from .= $state === 'history' ? "r.state<>'open'" : "r.state='open'";
        $orderDate = 'r.created_at';
        $orderId = 'r.id';
    }
    $scope = hash('sha256', json_encode([(int)$user['id'], $state]));
    $cursor = az_text($_GET['cursor'] ?? '', 1024, 'Moderation position');
    if ($cursor !== '') {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);
        $after = $decoded === false ? null : json_decode($decoded, true);
        if ($report !== '' || !is_array($after) || ($after['scope'] ?? '') !== $scope
            || !is_string($after['id'] ?? null) || !az_valid_id($after['id'])
            || !is_string($after['date'] ?? null) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $after['date'])) {
            throw new AzHttpError(400, 'This position no longer matches the moderation view. Return to the latest items.', 'invalid_cursor');
        }
        $from .= " AND ($orderDate<? OR ($orderDate=? AND $orderId<?))";
        array_push($args, $after['date'], $after['date'], $after['id']);
    }
    $q = az_creator_club_query(az_db(), $select . $from . " ORDER BY $orderDate DESC,$orderId DESC LIMIT 21", $args);
    $rows = $q->fetchAll();
    if ($report !== '' && !$rows) throw new AzHttpError(404, 'This report is unavailable.', 'not_found');
    if (count($rows) > 20) {
        array_pop($rows);
        $last = end($rows);
        $nextCursor = rtrim(strtr(base64_encode(json_encode(['scope' => $scope, 'date' => $last['reported_at'],
            'id' => $last['report_id'] ?: $last['id']])), '+/', '-_'), '=');
    }
} catch (AzHttpError $exception) {
    http_response_code($exception->status);
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    az_log_exception($exception);
    http_response_code(503);
    $error = 'The moderation queue is temporarily unavailable. Please try again shortly.';
}
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="robots" content="noindex,nofollow"><title>Community moderation · AZHottie</title>
  <link rel="stylesheet" href="assets/style.css"><link rel="stylesheet" href="assets/universal-header.css?v=1.18.1">
  <link rel="stylesheet" href="assets/member-layout.css?v=1.57.1"><link rel="stylesheet" href="assets/news-feed.css?v=1.61.0">
  <link rel="stylesheet" href="assets/feed-engagement.css?v=1.62.0">
</head>
<body data-page="feed-moderation">
<?php az_render_universal_header('feed-moderation', $user); az_render_member_layout_open('feed-moderation', $user); ?>
<main class="azh-news-page" id="main-content">
  <header class="azh-news-heading"><div><p class="azh-news-eyebrow">ADMIN STUDIO</p><h1>Community moderation<span>.</span></h1><p>Review reported comments and manage hidden comments.</p></div><a class="azh-news-button azh-news-button-quiet" href="feed.php">Open news feed</a></header>
  <nav class="azh-feed-filters" aria-label="Moderation views"><?php foreach (['open' => 'Reported comments', 'hidden' => 'Hidden comments', 'history' => 'Review history'] as $value => $label): ?><a href="feed-moderation.php?state=<?= $value ?>"<?= $state === $value ? ' aria-current="page"' : '' ?>><?= $label ?></a><?php endforeach; ?></nav>
  <?php if ($error !== ''): ?><p class="azh-news-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
  <?php if (($_GET['saved'] ?? '') === '1'): ?><p class="azh-news-success" role="status">Moderation updated.</p><?php endif; ?>
  <?php if (!$rows && $error === ''): ?><section class="azh-feed-empty"><h2><?= $state === 'open' ? 'No reports waiting' : 'No comments in this view' ?></h2></section><?php endif; ?>
  <div class="azh-moderation-list" data-moderation-list>
    <?php foreach ($rows as $row): ?>
      <article class="azh-moderation-card" data-moderation-comment="<?= az_h($row['id']) ?>" data-moderation-key="<?= az_h($row['report_id'] ?: 'hidden-' . $row['id']) ?>">
        <div class="azh-moderation-meta"><span><?= az_h(ucfirst($row['source_type'])) ?></span><span><?= az_h(ucfirst($row['report_state'])) ?></span><time datetime="<?= az_h($row['reported_at']) ?>"><?= az_h(az_watch_date($row['reported_at'])) ?></time></div>
        <h2>Comment by <?= az_h($row['author_name']) ?></h2>
        <blockquote><?= az_h($row['state'] === 'deleted' ? 'Comment deleted by its author.' : $row['body']) ?></blockquote>
        <?php if ($row['reason'] !== ''): ?><p><strong>Report reason</strong> <?= az_h(ucfirst($row['reason'])) ?></p><?php endif; ?>
        <?php if ($row['detail'] !== ''): ?><p><?= nl2br(az_h($row['detail'])) ?></p><?php endif; ?>
        <?php if ($row['reported_revision'] && (int)$row['reported_revision'] !== (int)$row['revision']): ?><p class="azh-moderation-status">The comment has changed since this report was submitted. Review the current text above.</p><?php endif; ?>
        <p><a href="feed-post.php?origin=<?= az_h($row['source_type']) ?>&amp;id=<?= az_h($row['source_id']) ?>&amp;comment=<?= az_h($row['id']) ?>">Open conversation</a></p>
        <?php if ($row['state'] !== 'deleted'): ?>
          <form class="azh-moderation-actions" method="post" action="feed-moderation.php?state=<?= $state ?>">
            <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
            <input type="hidden" name="requestToken" value="<?= az_h(az_id()) ?>">
            <input type="hidden" name="origin" value="<?= az_h($row['source_type']) ?>">
            <input type="hidden" name="postId" value="<?= az_h($row['source_id']) ?>">
            <input type="hidden" name="commentId" value="<?= az_h($row['id']) ?>">
            <input type="hidden" name="revision" value="<?= (int)$row['revision'] ?>">
            <input type="hidden" name="action" value="moderate">
            <input type="hidden" name="decision" value="<?= $row['state'] === 'hidden' ? 'restore' : 'hide' ?>">
            <label>Staff note (optional)<input name="note" maxlength="600"></label>
            <button class="azh-news-button" type="submit"><?= $row['state'] === 'hidden' ? 'Restore comment' : 'Hide comment' ?></button>
          </form>
        <?php endif; ?>
        <?php if ($row['report_state'] === 'open'): ?>
          <form method="post" action="feed-moderation.php?state=<?= $state ?>" class="azh-post-actions">
            <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>"><input type="hidden" name="requestToken" value="<?= az_h(az_id()) ?>">
            <input type="hidden" name="origin" value="<?= az_h($row['source_type']) ?>"><input type="hidden" name="postId" value="<?= az_h($row['source_id']) ?>">
            <input type="hidden" name="reportId" value="<?= az_h($row['report_id']) ?>"><input type="hidden" name="revision" value="<?= (int)$row['report_revision'] ?>">
            <button class="azh-news-button azh-news-button-quiet" type="submit" name="action" value="dismiss">Dismiss report</button>
          </form>
        <?php endif; ?>
        <?php
        $audit = az_db()->prepare('SELECT m.action,m.note,m.created_at,u.name FROM feed_comment_moderation m JOIN users u ON u.id=m.actor_id WHERE m.comment_id=? ORDER BY m.created_at DESC,m.id DESC LIMIT 5');
        $audit->execute([$row['id']]); $events = $audit->fetchAll();
        ?>
        <?php if ($events): ?><details class="azh-discussion"><summary>Recent moderation</summary><?php foreach ($events as $event): ?><p class="azh-moderation-status"><?= az_h(ucfirst($event['action']) . ' · ' . $event['name'] . ' · ' . az_watch_date($event['created_at'])) ?><?php if ($event['note'] !== ''): ?><br><?= az_h($event['note']) ?><?php endif; ?></p><?php endforeach; ?></details><?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
  <?php if ($nextCursor !== ''): ?><nav class="azh-news-pagination" aria-label="More moderation items"><a href="feed-moderation.php?state=<?= $state ?>&amp;cursor=<?= az_h($nextCursor) ?>" data-moderation-more>Load more</a></nav><?php endif; ?>
  <p class="azh-engagement-status" data-moderation-status role="status" aria-live="polite"></p>
</main>
<?php az_render_member_layout_close(); ?>
<script type="module" src="assets/feed-moderation.js?v=1.62.0"></script>
</body>
</html>
