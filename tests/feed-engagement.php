<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
$GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('engagement-test-', 5)];
az_create_schema($db);
$checks = 0;
function engagement_ok(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
function engagement_denied(callable $fn, int $status): void
{
    try { $fn(); }
    catch (AzHttpError $error) { engagement_ok($error->status === $status, 'Unexpected rejection ' . $error->status . ', expected ' . $status); return; }
    throw new RuntimeException('Expected a permission or revision rejection.');
}
function engagement_write(array $actor, string $action, array $target, array $values = [], ?string $token = null): array
{
    return az_feed_engagement_mutate($actor, $action, $target + $values + ['requestToken' => $token ?? az_id()]);
}
function engagement_scalar(string $sql, array $args = []): mixed
{
    $q = az_db()->prepare($sql); $q->execute($args); return $q->fetchColumn();
}
foreach ([1 => 'admin', 2 => 'fan', 3 => 'model', 4 => 'customer', 5 => 'professional'] as $id => $role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')
        ->execute([$id, 'PRIVATE_NAME_' . $id, 'private-' . $id . '@example.invalid', 'unused-test-hash', az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id, $role]);
}
$admin = az_account_user(1); $fan = az_account_user(2); $model = az_account_user(3);
$customer = az_account_user(4); $professional = az_account_user(5);
engagement_ok(az_schema_version($db) === 67, 'Fresh installation runs engagement migration.');
foreach (['feed_comment_moderation', 'feed_comment_reports', 'feed_engagement_requests', 'feed_post_likes', 'feed_comments'] as $table) $db->exec('DROP TABLE ' . $table);
$db->exec('UPDATE studio_schema SET version=58');
az_upgrade_feed_engagement_schema($db);
az_upgrade_feed_engagement_schema($db);
engagement_ok(az_schema_version($db) === 59, 'The 58-to-59 upgrade can be safely repeated.');
$news = az_news_save(['id' => az_id(), 'revision' => 0, 'body' => 'Studio news', 'action' => 'publish'], $admin);
$other = az_news_save(['id' => az_id(), 'revision' => 0, 'body' => 'Another post', 'action' => 'publish'], $admin);
$target = ['origin' => 'news', 'postId' => $news['id']];
$otherTarget = ['origin' => 'news', 'postId' => $other['id']];
$token = az_id();
engagement_write($fan, 'like', $target, ['liked' => true], $token);
engagement_write($fan, 'like', $target, ['liked' => true], $token);
engagement_write($fan, 'like', $target, ['liked' => true]);
engagement_write($customer, 'like', $target, ['liked' => true]);
$state = az_feed_engagement_read($fan, 'news', $news['id']);
engagement_ok($state['liked'] && $state['likeCount'] === 2, 'One like per member survives duplicate requests.');
engagement_write($fan, 'like', $target, ['liked' => false]);
engagement_write($fan, 'like', $target, ['liked' => true], $token);
$state = az_feed_engagement_read($fan, 'news', $news['id']);
engagement_ok(!$state['liked'] && $state['likeCount'] === 1, 'A replay of an earlier like cannot undo a later unlike.');
engagement_denied(fn() => engagement_write($fan, 'like', $target, ['liked' => false], $token), 409);

$token = az_id();
$root = engagement_write($fan, 'comment', $target, ['body' => '<script>private comment text</script>', 'replyToId' => ''], $token);
$again = engagement_write($fan, 'comment', $target, ['body' => '<script>private comment text</script>', 'replyToId' => ''], $token);
engagement_ok($root === $again, 'A retried comment returns the same comment.');
engagement_ok((int)engagement_scalar('SELECT COUNT(*) FROM feed_comments') === 1, 'A lost response cannot duplicate the comment.');
engagement_ok((int)engagement_scalar("SELECT COUNT(*) FROM agent_workspace_events WHERE kind='feed_comment' AND recipient_id=1") === 1, 'Author notifications commit once with the comment.');
$state = az_feed_engagement_read($customer, 'news', $news['id']);
engagement_ok($state['comments'][0]['author'] === 'AZHottie member' && !$state['comments'][0]['canEdit'], 'Private profile names and edit permissions remain scoped.');
engagement_ok(!str_contains(json_encode($state), 'PRIVATE_NAME_') && !str_contains(json_encode($state), '@example.invalid'), 'Discussion payloads exclude private account fields.');
engagement_denied(fn() => engagement_write($customer, 'edit', $target, ['commentId' => $root['commentId'], 'revision' => 1, 'body' => 'Forged edit']), 403);
engagement_denied(fn() => engagement_write($customer, 'comment', $otherTarget, ['body' => 'Wrong post', 'replyToId' => $root['commentId']]), 404);

$reply = engagement_write($customer, 'comment', $target, ['body' => 'A reply', 'replyToId' => $root['commentId']]);
engagement_ok(engagement_scalar('SELECT parent_id FROM feed_comments WHERE id=?', [$reply['commentId']]) === $root['commentId'], 'Replies remain attached to their original conversation.');
engagement_ok((int)engagement_scalar("SELECT COUNT(*) FROM agent_workspace_events WHERE kind='feed_reply' AND recipient_id=2") === 1
    && (int)engagement_scalar("SELECT COUNT(*) FROM agent_workspace_events WHERE kind='feed_comment' AND recipient_id=1") === 2,
    'A reply notifies the commenter and post owner with the correct recipient-specific wording.');
engagement_write($fan, 'edit', $target, ['commentId' => $root['commentId'], 'revision' => 1, 'body' => 'Edited comment']);
engagement_denied(fn() => engagement_write($fan, 'edit', $target, ['commentId' => $root['commentId'], 'revision' => 1, 'body' => 'Stale edit']), 409);
$state = az_feed_engagement_read($fan, 'news', $news['id']);
engagement_ok($state['comments'][0]['edited'] && $state['comments'][0]['body'] === 'Edited comment', 'Edited text and its edit marker are durable.');
engagement_write($fan, 'delete', $target, ['commentId' => $root['commentId'], 'revision' => 2]);
$state = az_feed_engagement_read($customer, 'news', $news['id']);
engagement_ok($state['commentCount'] === 1 && $state['comments'][0]['body'] === '' && $state['comments'][0]['state'] === 'removed', 'Deleting a parent removes its text while preserving replies.');
engagement_denied(fn() => engagement_write($customer, 'comment', $target, ['body' => 'Reply to deleted', 'replyToId' => $root['commentId']]), 409);

$report = engagement_write($fan, 'report', $target, ['commentId' => $reply['commentId'], 'revision' => 1, 'reason' => 'spam', 'detail' => 'Please review']);
$repeatedReport = engagement_write($fan, 'report', $target, ['commentId' => $reply['commentId'], 'revision' => 1, 'reason' => 'spam', 'detail' => 'Please review']);
engagement_ok($report === $repeatedReport && (int)engagement_scalar('SELECT COUNT(*) FROM feed_comment_reports') === 1, 'One reporter creates one report for the current comment version.');
engagement_ok((int)engagement_scalar("SELECT COUNT(*) FROM agent_workspace_events WHERE kind='feed_report'") === 1, 'Duplicate reports do not duplicate moderator alerts.');
engagement_denied(fn() => engagement_write($customer, 'report', $target, ['commentId' => $reply['commentId'], 'revision' => 1, 'reason' => 'spam']), 400);
engagement_denied(fn() => engagement_write($fan, 'moderate', $target, ['commentId' => $reply['commentId'], 'revision' => 1, 'decision' => 'hide']), 403);
engagement_write($admin, 'moderate', $target, ['commentId' => $reply['commentId'], 'revision' => 1, 'decision' => 'hide', 'note' => 'Review complete']);
engagement_ok(az_feed_engagement_read($fan, 'news', $news['id'])['commentCount'] === 0, 'Hidden comments are removed from visible counts.');
engagement_ok(engagement_scalar('SELECT state FROM feed_comment_reports WHERE id=?', [$report['reportId']]) === 'actioned', 'Hiding a reported comment resolves the report.');
engagement_write($customer, 'edit', $target, ['commentId' => $reply['commentId'], 'revision' => 2, 'body' => 'Corrected reply']);
engagement_ok(engagement_scalar('SELECT state FROM feed_comments WHERE id=?', [$reply['commentId']]) === 'hidden', 'Authors cannot bypass moderation by editing a hidden comment.');
engagement_denied(fn() => engagement_write($admin, 'moderate', $target, ['commentId' => $reply['commentId'], 'revision' => 2, 'decision' => 'restore']), 409);
engagement_write($admin, 'moderate', $target, ['commentId' => $reply['commentId'], 'revision' => 3, 'decision' => 'restore']);
engagement_ok(az_feed_engagement_read($fan, 'news', $news['id'])['commentCount'] === 1, 'Restoring a comment restores its visibility.');
engagement_ok((int)engagement_scalar('SELECT COUNT(*) FROM feed_comment_moderation') === 2, 'Moderation decisions preserve staff history.');
$root2 = engagement_write($customer, 'comment', $target, ['body' => 'Another comment']);
$report2 = engagement_write($fan, 'report', $target, ['commentId' => $root2['commentId'], 'revision' => 1, 'reason' => 'other', 'detail' => 'Review request']);
engagement_write($admin, 'dismiss', $target, ['reportId' => $report2['reportId'], 'revision' => 1]);
engagement_ok(engagement_scalar('SELECT state FROM feed_comments WHERE id=?', [$root2['commentId']]) === 'visible', 'Dismissing a report keeps the comment visible.');

for ($index = 0; $index < 24; $index++) engagement_write($professional, 'comment', $target, ['body' => 'Older thread ' . $index]);
$seen = []; $after = 0;
do {
    $page = az_feed_engagement_read($fan, 'news', $news['id'], ['after' => $after]);
    foreach ($page['comments'] as $comment) {
        engagement_ok(!isset($seen[$comment['id']]), 'Comment continuation must not repeat rows.');
        $seen[$comment['id']] = true;
    }
    $after = $page['nextAfter'];
} while ($after !== null);
engagement_ok(count($seen) >= 26, 'Load more comments can reach older threads and replies.');
$focused = az_feed_engagement_read($fan, 'news', $news['id'], ['focus' => $root2['commentId']]);
engagement_ok(in_array($root2['commentId'], array_column($focused['comments'], 'id'), true), 'Notification links can locate their comment.');
foreach ([$fan, $customer, $professional] as $member) engagement_ok(az_agent_activity_available($member), 'All active member roles can open their notifications.');
engagement_ok(!az_agent_activity_available([]), 'An anonymous visitor cannot open account activity.');
$events = az_agent_workspace_history(2, true);
engagement_ok(count(array_filter($events, static fn(array $event): bool => $event['kind'] === 'feed_reply')) === 1, 'Member notification history includes replies.');
engagement_ok(!str_contains(json_encode($events), 'private comment text') && !str_contains(json_encode($events), 'PRIVATE_NAME_'), 'Stored alerts expose neither comment text nor private actor names.');
az_agent_workspace_mark_read(2, ['all' => true], true);
engagement_ok(az_agent_workspace_unread_count($fan) === 0, 'Members can mark their feed notifications read.');
$inactiveComment = (string)engagement_scalar('SELECT id FROM feed_comments WHERE user_id=5 ORDER BY comment_seq LIMIT 1');
$db->exec("UPDATE users SET status='suspended' WHERE id=5");
$state = az_feed_engagement_read($fan, 'news', $news['id']);
engagement_ok($state['commentCount'] === 2 && !str_contains(json_encode($state['comments']), 'Older thread'),
    'Suspending a commenter removes their text and contributions from public comment counts.');
engagement_denied(fn() => engagement_write($fan, 'comment', $target, ['body' => 'Reply to inactive member', 'replyToId' => $inactiveComment]), 409);
engagement_denied(fn() => engagement_write($fan, 'report', $target, ['commentId' => $inactiveComment, 'revision' => 1, 'reason' => 'spam']), 409);

az_social_save(['revision' => 0, 'visibility' => 'members'], 3);
az_creator_club_follow($fan, 3, true);
$club = az_creator_club_save_post($model, ['title' => 'Follower update', 'body' => 'Club-only post', 'audience' => 'followers', 'rightsConfirmed' => true], true);
az_creator_club_review($admin, 'post', $club['id'], 1, 'approve');
$clubTarget = ['origin' => 'club', 'postId' => $club['id']];
engagement_write($fan, 'comment', $clubTarget, ['body' => 'Follower comment']);
engagement_denied(fn() => az_feed_engagement_read($customer, 'club', $club['id']), 404);
az_creator_club_follow($fan, 3, false);
engagement_denied(fn() => az_feed_engagement_read($fan, 'club', $club['id']), 404);
engagement_denied(fn() => engagement_write($fan, 'like', $clubTarget, ['liked' => true]), 404);
engagement_ok(az_feed_engagement_read($model, 'club', $club['id'])['commentCount'] === 1, 'Models retain access to their published Club discussion.');
$db->prepare("UPDATE news_posts SET state='draft',published_at=NULL WHERE id=?")->execute([$news['id']]);
engagement_denied(fn() => az_feed_engagement_read($fan, 'news', $news['id']), 404);
engagement_denied(fn() => engagement_write($fan, 'comment', $target, ['body' => 'After withdrawal']), 404);
$db->exec("UPDATE users SET status='suspended' WHERE id=2");
engagement_denied(fn() => engagement_write($fan, 'like', $otherTarget, ['liked' => true]), 403);
echo "Feed engagement: " . $checks . " permission, retry, conversation, pagination, notification and moderation checks passed.\n";
