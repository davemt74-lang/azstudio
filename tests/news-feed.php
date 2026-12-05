<?php
declare(strict_types=1);
/** Uses an in-memory database, or a marked disposable browser fixture. */
$fixture = $argv[1] ?? '';
if ($fixture !== '') {
    $fixture = realpath($fixture);
    if (!$fixture || !is_file($fixture . '/.shop-hero-test-copy')) throw new RuntimeException('A marked test copy is required.');
    require $fixture . '/includes/bootstrap.php';
    $db = az_db();
} else {
    require __DIR__ . '/../includes/bootstrap.php';
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys=ON');
    $GLOBALS['az_database'] = $db;
    $GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('test-only-', 8)];
    az_create_schema($db);
}
require AZ_ROOT . '/includes/post-deletion.php';
$GLOBALS['az_config_cache']['features']['creator_club_test_grants'] = true;
if ($fixture !== '') file_put_contents(AZ_CONFIG_FILE, '<?php return ' . var_export($GLOBALS['az_config_cache'], true) . ';');

function feed_test_insert(PDO $db, string $table, array $row): void
{
    $q = $db->prepare('INSERT INTO ' . $table . '(' . implode(',', array_keys($row)) . ') VALUES(' . implode(',', array_fill(0, count($row), '?')) . ')');
    $q->execute(array_values($row));
}
function feed_test_ok(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function feed_test_denied(callable $action, int $status): void
{
    try { $action(); }
    catch (AzHttpError $error) {
        feed_test_ok($error->status === $status, 'Unexpected rejection status.');
        return;
    }
    throw new RuntimeException('Expected access or revision rejection.');
}

$now = az_now();
foreach ([100 => ['Staff', 'admin'], 101 => ['Desert Model', 'model'], 102 => ['Follower', 'fan'], 103 => ['Other member', 'customer']] as $id => [$name, $role]) {
    feed_test_insert($db, 'users', ['id' => $id, 'name' => $name, 'email' => 'feed-' . $id . '@example.invalid',
        'password_hash' => password_hash('fixture-only-password', PASSWORD_DEFAULT), 'created_at' => $now]);
    feed_test_insert($db, 'user_roles', ['user_id' => $id, 'role' => $role]);
}
$admin = az_account_user(100);
$model = az_account_user(101);
$fan = az_account_user(102);
$other = az_account_user(103);
az_social_save(['revision' => 0, 'visibility' => 'members'], 101);
if ($fixture === '') {
    $legacy = az_creator_club_save_post($model, ['title' => 'PRIVATE_LEGACY_DRAFT', 'body' => 'Existing Club draft'], false);
    $db->exec('DROP TABLE news_posts');
    foreach (['photo_storage_name', 'photo_mime_type', 'photo_alt'] as $column) $db->exec('ALTER TABLE creator_club_posts DROP COLUMN ' . $column);
    $db->exec('UPDATE studio_schema SET version=57 WHERE id=1');
    az_upgrade_news_schema($db);
    az_upgrade_feed_engagement_schema($db);
    az_upgrade_shop_store_schema($db);
    az_upgrade_shop_cart_schema($db);
    az_upgrade_cart_checkout_schema($db);
    az_upgrade_shop_variants_schema($db);
    az_upgrade_shop_notifications_schema($db);az_upgrade_shop_coupons_schema($db);az_upgrade_shop_promotions_schema($db);
    az_upgrade_shop_option_style_schema($db);
    az_upgrade_shop_wishlists_schema($db);
    az_upgrade_creative_studio_schema($db);
    az_upgrade_creative_print_schema($db);
    az_upgrade_creative_print_jobs_schema($db);
    az_upgrade_creative_post_cards_schema($db);
    az_upgrade_creator_club_billing_schema($db);
    $q = $db->prepare('SELECT title FROM creator_club_posts WHERE id=?');
    $q->execute([$legacy['id']]);
    feed_test_ok($q->fetchColumn() === 'PRIVATE_LEGACY_DRAFT', 'An existing Club draft must survive the 57-to-58 migration.');
}
az_creator_club_follow($fan, 101, true);
$tier = az_creator_club_tier($model, 'Studio circle', 'Fixture membership', 1000);
az_creator_club_review($admin, 'tier', $tier['id'], 1, 'approve');
$grant = az_creator_club_test_grant($admin, 102, 101, $tier['id'], 2);
$clubIds = [];
foreach (['followers', 'tier'] as $audience) {
    $post = az_creator_club_save_post($model, ['title' => 'Club ' . $audience, 'body' => 'Exclusive ' . $audience . ' update',
        'audience' => $audience, 'tierId' => $audience === 'tier' ? $tier['id'] : '', 'rightsConfirmed' => true], true);
    az_creator_club_review($admin, 'post', $post['id'], $post['revision'], 'approve');
    $clubIds[$audience] = $post['id'];
}
az_creator_club_save_post($model, ['title' => 'PRIVATE_CLUB_DRAFT', 'body' => 'PRIVATE_CLUB_DRAFT'], false);
$news = az_news_save(['id' => az_id(), 'revision' => 0, 'title' => 'Studio update', 'body' => 'Studio social post', 'action' => 'publish'], $admin);
$draft = az_news_save(['id' => az_id(), 'revision' => 0, 'title' => 'PRIVATE_NEWS_DRAFT', 'body' => 'PRIVATE_NEWS_DRAFT', 'action' => 'save'], $admin);
$interviewId = az_id();
feed_test_insert($db, 'interviews', ['id' => $interviewId, 'owner_id' => 100, 'title' => 'Interview',
    'participant_name' => 'Desert Model', 'notes' => 'PRIVATE_SOURCE_NOTES', 'state_json' => '{}', 'created_at' => $now, 'updated_at' => $now]);
$videoId = az_id();
$videoStorage = az_id() . '.bin';
file_put_contents(az_media_path(['storage_name' => $videoStorage]), hex2bin('1a45dfa3') . str_repeat('fixture-video', 50));
$files = [$videoStorage];
feed_test_insert($db, 'finished_videos', ['id' => $videoId, 'interview_id' => $interviewId, 'owner_id' => 100,
    'participant_name' => 'Desert Model', 'title' => 'Private editable title', 'description' => 'Private notes',
    'published_url' => '', 'version' => 1, 'source_edit_json' => '{"private":"PRIVATE_SOURCE_NOTES"}',
    'mime_type' => 'video/webm', 'file_name' => 'fixture.webm', 'storage_name' => $videoStorage,
    'size_bytes' => 654, 'duration_ms' => 5000, 'created_at' => $now, 'updated_at' => $now,
    'fan_published_at' => $now, 'fan_title' => 'Model interview', 'fan_description' => 'Published interview description', 'fan_credit' => 'Desert Model']);
$projectId = az_id();
$aiInterview = az_id();
feed_test_insert($db, 'interviews', ['id' => $aiInterview, 'owner_id' => 100, 'title' => 'AI production',
    'participant_name' => 'Desert Model', 'notes' => '', 'state_json' => '{}', 'created_at' => $now, 'updated_at' => $now]);
feed_test_insert($db, 'production_projects', ['id' => $projectId, 'owner_id' => 100, 'interview_id' => $aiInterview,
    'title' => 'Assisted production', 'brief' => '', 'product_line' => '', 'created_at' => $now, 'updated_at' => $now]);
$timelineId = az_id();
feed_test_insert($db, 'production_edits', ['id' => $timelineId, 'project_id' => $projectId, 'owner_id' => 100, 'title' => 'Assisted cut',
    'edit_json' => '{}', 'created_at' => $now, 'updated_at' => $now]);
feed_test_insert($db, 'edit_ai_proposals', ['id' => az_id(), 'project_id' => $projectId, 'owner_id' => 100, 'request_token' => az_id(),
    'state' => 'applied', 'model_id' => 'fixture', 'fingerprint' => str_repeat('0', 64), 'snapshot_json' => '{}', 'proposal_json' => '{}',
    'applied_timeline_id' => $timelineId, 'applied_timeline_revision' => 1, 'created_sequence' => 1, 'created_at' => $now, 'updated_at' => $now]);
$aiVideoId = az_id();
$aiStorage = az_id() . '.bin';
copy(az_media_path(['storage_name' => $videoStorage]), az_media_path(['storage_name' => $aiStorage]));
$files[] = $aiStorage;
$q = $db->prepare('SELECT * FROM finished_videos WHERE id=?'); $q->execute([$videoId]); $copy = $q->fetch();
$copy['id'] = $aiVideoId; $copy['interview_id'] = $aiInterview; $copy['storage_name'] = $aiStorage; $copy['fan_title'] = 'Assisted studio cut';
$copy['source_edit_json'] = json_encode(['timelineId' => $timelineId, 'timelineRevision' => 1]);
feed_test_insert($db, 'finished_videos', $copy);
$mediaId = az_id();
$mediaStorage = az_id() . '.bin';
copy(az_media_path(['storage_name' => $videoStorage]), az_media_path(['storage_name' => $mediaStorage]));
$files[] = $mediaStorage;
feed_test_insert($db, 'personal_media', ['id' => $mediaId, 'user_id' => 101, 'title' => 'Model clip', 'description' => '',
    'mime_type' => 'video/webm', 'file_name' => 'model.webm', 'storage_name' => $mediaStorage, 'size_bytes' => 654, 'duration_ms' => 5000,
    'created_at' => $now, 'updated_at' => $now]);
$modelVideo = az_id();
feed_test_insert($db, 'model_videos', ['id' => $modelVideo, 'user_id' => 101, 'media_id' => $mediaId, 'title' => 'Published model video',
    'description' => 'Approved description', 'status' => 'published', 'review_note' => 'PRIVATE_REVIEW_NOTE', 'rights_confirmed' => 1,
    'public_credit' => 'Desert Model', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
for ($index = 0; $index < 18; $index++) {
    $saved = az_news_save(['id' => az_id(), 'revision' => 0, 'title' => 'Studio post ' . $index, 'body' => 'More from the studio', 'action' => 'publish'], $admin);
    $db->prepare('UPDATE news_posts SET published_at=? WHERE id=?')->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 60 - $index), $saved['id']]);
}
if ($fixture !== '') {
    file_put_contents($fixture . '/_feed-fixture-login.php', <<<'PHP'
<?php
if (!is_file(__DIR__ . '/.shop-hero-test-copy') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(404); exit; }
require __DIR__ . '/includes/bootstrap.php';
$id = (int)($_GET['id'] ?? 0);
if (!in_array($id, [100,101,102,103], true)) { http_response_code(404); exit; }
az_login_user(az_account_user($id));
http_response_code(204);
PHP);
    echo json_encode(['news' => $news['id'], 'draft' => $draft['id'], 'clubs' => $clubIds, 'grant' => $grant['id'],
        'interview' => $videoId, 'ai' => $aiVideoId, 'modelVideo' => $modelVideo, 'media' => $mediaId], JSON_THROW_ON_ERROR);
    exit;
}
try {
    feed_test_ok(az_schema_version($db) === 73, 'Fresh schema must include the main feed and engagement.');
    az_upgrade_news_schema($db);
    foreach ([$admin, $model, $fan, $other] as $actor) {
        feed_test_ok(az_account_home($actor) === 'feed.php', 'Every signed-in role lands on the feed.');
        $seen = []; $cursor = null;
        do {
            $data = az_member_news_feed($actor, $cursor ? ['cursor' => $cursor] : []);
            foreach ($data['posts'] as $post) {
                $key = $post['origin'] . '/' . $post['id'];
                feed_test_ok(!isset($seen[$key]), 'A source must appear once per feed traversal.');
                $seen[$key] = $post;
                feed_test_ok(!str_contains(json_encode($post), 'PRIVATE_'), 'Private source fields or drafts leaked.');
            }
            $cursor = $data['nextCursor'];
        } while ($cursor);
        $hasClub = isset($seen['club/' . $clubIds['followers']]);
        feed_test_ok($hasClub === ((int)$actor['id'] !== 103), 'Club audience differs from current viewer access for account ' . $actor['id'] . '.');
        feed_test_ok(isset($seen['production/' . $videoId]) && isset($seen['creator/' . $modelVideo]), 'Published videos must reach every role.');
        feed_test_ok($seen['production/' . $videoId]['module'] === 'interviews', 'Interview module tag missing.');
        feed_test_ok($seen['production/' . $aiVideoId]['module'] === 'ai-edits', 'Saved AI provenance must label the cut.');
    }
    feed_test_denied(fn() => az_news_save(['id' => az_id(), 'revision' => 0, 'action' => 'publish', 'body' => 'Forged'], $model), 403);
    feed_test_denied(fn() => az_news_read($draft['id'], $fan), 404);
    feed_test_denied(fn() => az_news_read($draft['id'], $model, true), 403);
    feed_test_denied(fn() => az_news_save(['id' => $news['id'], 'revision' => 0, 'action' => 'save'], $admin), 409);
    $initial = az_member_news_feed($fan, []);
    az_news_save(['id' => az_id(), 'revision' => 0, 'body' => 'New arrival', 'action' => 'publish'], $admin);
    $next = az_member_news_feed($fan, ['cursor' => $initial['nextCursor']]);
    feed_test_ok(!array_intersect(array_column($initial['posts'], 'id'), array_column($next['posts'], 'id')), 'New arrivals must not repeat the earlier page.');
    feed_test_denied(fn() => az_member_news_feed($fan, ['source' => 'club', 'cursor' => $initial['nextCursor']]), 400);
    az_creator_club_revoke_access($admin, $grant['id']);
    $club = az_member_news_feed($fan, ['source' => 'club']);
    feed_test_ok(count($club['posts']) === 1 && $club['posts'][0]['id'] === $clubIds['followers'], 'Revoked tier access must remove the tier post.');
    az_creator_club_follow($fan, 101, false);
    feed_test_ok(az_member_news_feed($fan, ['source' => 'club'])['total'] === 0, 'Unfollow must remove follower posts from rows and counts.');
    az_model_video_update(['id' => $modelVideo, 'revision' => 1, 'title' => 'Changed model video', 'description' => 'Changed'], 101);
    feed_test_ok(az_member_news_feed($fan, ['source' => 'creator'])['total'] === 0, 'Editing a published model video must remove it until approval.');
    $db->prepare('UPDATE finished_videos SET fan_published_at=NULL WHERE id=?')->execute([$videoId]);
    $videos = az_member_news_feed($fan, ['source' => 'production']);
    feed_test_ok($videos['total'] === 1 && $videos['posts'][0]['id'] === $aiVideoId, 'Interview withdrawal must reach the main feed.');
    $profile = az_member_news_feed($fan, [], 100);
    feed_test_ok($profile['total'] === 20 && $profile['nextCursor'] !== null, 'An author profile should show only published authored posts.');
    feed_test_ok(array_unique(array_column($profile['posts'], 'origin')) === ['news'], 'Finished studio videos do not become profile posts.');
    feed_test_denied(fn() => az_member_news_feed($fan, ['cursor' => $profile['nextCursor']], 101), 400);
    $olderProfile = az_member_news_feed($fan, ['cursor' => $profile['nextCursor']], 100);
    feed_test_ok($olderProfile['posts'] && !array_intersect(array_column($profile['posts'], 'id'), array_column($olderProfile['posts'], 'id')), 'Profile posts must page without repeats.');
    feed_test_ok(!az_member_news_feed($fan, [], 101)['posts'], 'Profile feeds must enforce revoked Club access.');
    feed_test_ok(count(az_member_news_feed($model, [], 101)['posts']) === 2, 'The creator sees their published posts and never sees drafts in the profile stream.');

    feed_test_denied(fn() => az_delete_authored_post($model, 'news', $news['id'], (int)$news['revision']), 403);
    feed_test_denied(fn() => az_delete_authored_post($admin, 'news', $news['id'], (int)$news['revision'] + 1), 409);
    az_delete_authored_post($admin, 'news', $news['id'], (int)$news['revision']);
    feed_test_denied(fn() => az_news_read($news['id'], $admin, true), 404);
    feed_test_denied(fn() => az_news_save(['id' => $news['id'], 'revision' => $news['revision'] + 1, 'action' => 'publish', 'body' => 'Stale edit'], $admin), 404);
    feed_test_ok(az_member_news_feed($fan, [], 100)['total'] === 19, 'Deleted news leaves the profile count.');
    $clubPost = az_creator_club_post_row($clubIds['followers'], $model);
    az_delete_authored_post($model, 'club', $clubPost['id'], (int)$clubPost['revision']);
    feed_test_denied(fn() => az_creator_club_post_row($clubPost['id'], $model), 404);
    feed_test_denied(fn() => az_feed_engagement_source($admin, 'club', $clubPost['id']), 404);
    feed_test_ok(!in_array($clubPost['id'], array_column(az_creator_club_posts_page(101, $model)['posts'], 'id'), true), 'Deleted Club posts leave the creator workspace.');
    echo "Feed and profile scope, draft isolation, Club access, pagination and authorized deletion: PASS\n";
} finally {
    foreach ($files as $storage) @unlink(az_media_path(['storage_name' => $storage]));
}
