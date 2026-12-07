<?php
declare(strict_types=1);

function az_upgrade_feed_engagement_schema(PDO $db): void
{
    if (az_schema_version($db) < 58 || az_schema_version($db) >= 59) return;
    az_prepare_storage();
    $lock = fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Feed engagement migration lock unavailable.');
    try {
        if (az_schema_version($db) >= 59) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $sequence = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS feed_post_likes (
            source_type VARCHAR(16) NOT NULL, source_id CHAR(32) NOT NULL, user_id $uid NOT NULL,
            created_at VARCHAR(32) NOT NULL, PRIMARY KEY(source_type,source_id,user_id),
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS feed_comments (
            comment_seq $sequence, id CHAR(32) NOT NULL UNIQUE, source_type VARCHAR(16) NOT NULL,
            source_id CHAR(32) NOT NULL, user_id $uid NOT NULL, parent_id CHAR(32) NULL,
            reply_to_id CHAR(32) NULL, body TEXT NOT NULL, state VARCHAR(16) NOT NULL DEFAULT 'visible',
            revision INTEGER NOT NULL DEFAULT 1, created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL,
            edited_at VARCHAR(32) NULL,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(parent_id) REFERENCES feed_comments(id) ON DELETE SET NULL,
            FOREIGN KEY(reply_to_id) REFERENCES feed_comments(id) ON DELETE SET NULL)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS feed_comment_reports (
            id CHAR(32) PRIMARY KEY, comment_id CHAR(32) NOT NULL, reporter_id $uid NOT NULL,
            comment_revision INTEGER NOT NULL, reason VARCHAR(20) NOT NULL, detail VARCHAR(600) NOT NULL,
            state VARCHAR(16) NOT NULL DEFAULT 'open', revision INTEGER NOT NULL DEFAULT 1,
            reviewed_by $uid NULL, reviewed_at VARCHAR(32) NULL, created_at VARCHAR(32) NOT NULL,
            UNIQUE(comment_id,comment_revision,reporter_id),
            FOREIGN KEY(comment_id) REFERENCES feed_comments(id) ON DELETE CASCADE,
            FOREIGN KEY(reporter_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS feed_engagement_requests (
            actor_id $uid NOT NULL, request_token CHAR(32) NOT NULL, fingerprint CHAR(64) NOT NULL,
            result_json TEXT NOT NULL, created_at VARCHAR(32) NOT NULL, PRIMARY KEY(actor_id,request_token),
            FOREIGN KEY(actor_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS feed_comment_moderation (
            id CHAR(32) PRIMARY KEY, comment_id CHAR(32) NOT NULL, actor_id $uid NOT NULL,
            action VARCHAR(16) NOT NULL, note VARCHAR(600) NOT NULL, created_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(comment_id) REFERENCES feed_comments(id) ON DELETE CASCADE,
            FOREIGN KEY(actor_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        foreach ([
            ['feed_comments', 'feed_comment_source', 'source_type,source_id,comment_seq'],
            ['feed_comments', 'feed_comment_parent', 'parent_id,state'],
            ['feed_comment_reports', 'feed_reports_state', 'state,created_at'],
        ] as [$table, $name, $columns]) {
            if ($mysql) {
                $q = $db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
                $q->execute([$table, $name]);
                if (!(int)$q->fetchColumn()) $db->exec("CREATE INDEX $name ON $table($columns)");
            } else $db->exec("CREATE INDEX IF NOT EXISTS $name ON $table($columns)");
        }
        $db->exec('UPDATE studio_schema SET version=59 WHERE id=1');
        if (!$mysql) $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_feed_engagement_actor(array $actor): array
{
    $fresh = az_account_user((int)($actor['id'] ?? 0));
    if (!$fresh || $fresh['status'] !== 'active') throw new AzHttpError(403, 'Your account is not active.', 'account_inactive');
    return $fresh;
}

function az_feed_engagement_identity(array $body): array
{
    $origin = az_enum($body['origin'] ?? '', ['news', 'production', 'creator', 'club','promotion','card_campaign'], 'Post source');
    $id = az_text($body['postId'] ?? '', 32, 'Post');
    if (!az_valid_id($id)) throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    return [$origin, $id];
}

/** Every count, comment read and mutation resolves the current source audience. */
function az_feed_engagement_source(array $viewer, string $origin, string $id): array
{
    [$origin, $id] = az_feed_engagement_identity(['origin' => $origin, 'postId' => $id]);
    if($origin==='card_campaign'){
        $c=az_card_campaign_public_row($id,$viewer);
        if(!$c['available']||!(int)$c['show_feed'])az_card_campaign_missing();
        return ['origin'=>$origin,'id'=>$id,'ownerId'=>(int)$c['owner_id'],'title'=>$c['title'],'body'=>$c['description'],
            'credit'=>az_social_name(az_account_user((int)$c['owner_id'])),'revision'=>(int)$c['revision'],
            'publishedAt'=>gmdate('Y-m-d\TH:i:s\Z',(int)$c['starts_epoch']),'moduleLabel'=>'Card campaigns',
            'originalUrl'=>az_url('card-campaign.php?id='.$id.'&from=feed'),'product'=>null,'coverUrl'=>null,'mediaUrl'=>null];
    }
    if($origin==='promotion'){
        $s=az_sale_public_row($id);if(!$s['show_feed'])throw new AzHttpError(404,'This post is unavailable.','not_found');
        return ['origin'=>'promotion','id'=>$id,'ownerId'=>(int)$s['created_by'],'title'=>$s['title'],'body'=>$s['description'],'credit'=>'AZHottie Shop','publishedAt'=>$s['published_at'],
            'moduleLabel'=>'Shop promotions','originalUrl'=>az_url('shop.php?sale='.$id.'#shop-browse'),'product'=>null,'coverUrl'=>null,'mediaUrl'=>null];
    }
    if ($origin === 'news') {
        $row = az_news_read($id, $viewer);
        $product = $row['product_id'] ? az_news_product($row['product_id']) : null;
        return ['origin' => $origin, 'id' => $id, 'ownerId' => (int)$row['author_id'],
            'title' => $row['title'], 'body' => $row['body'], 'credit' => 'AZHottie Studio', 'revision' => (int)$row['revision'],
            'publishedAt' => $row['published_at'], 'moduleLabel' => $product ? 'Products' : 'Studio posts',
            'originalUrl' => az_url('feed.php?post=' . $id), 'product' => $product,
            'kind' => $row['kind'],
            'coverUrl' => $row['cover_storage_name'] ? az_url('news-media.php?id=' . $id . '&v=' . $row['revision']) : null,
            'mediaUrl' => $row['media_id'] ? az_url('news-media.php?id=' . $id . '&type=video') : null];
    }
    if ($origin === 'club') {
        [$where, $args] = az_creator_club_feed_predicate($viewer, az_now(), true);
        $q = az_creator_club_query(az_db(), 'SELECT p.*,' . az_creator_club_name_sql() . ' AS creator_name
            FROM creator_club_posts p JOIN users u ON u.id=p.creator_id
            LEFT JOIN user_social_profiles s ON s.user_id=p.creator_id WHERE p.id=? AND ' . $where, [$id, ...$args]);
        $row = $q->fetch();
        if (!$row) throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
        return ['origin' => $origin, 'id' => $id, 'ownerId' => (int)$row['creator_id'],
            'title' => $row['title'], 'body' => $row['body'], 'credit' => $row['creator_name'], 'revision' => (int)$row['revision'],
            'publishedAt' => $row['published_at'], 'moduleLabel' => 'Creator Club', 'product' => null,
            'originalUrl' => az_url('creator-club.php?creator=' . $row['creator_id'] . '#club-posts'),
            'coverUrl' => $row['photo_storage_name'] ? az_url('creator-club-media.php?post=' . $id . '&type=photo&v=' . $row['revision']) : null,
            'mediaUrl' => $row['media_id'] ? az_url('creator-club-media.php?post=' . $id) : null];
    }
    if ($origin === 'creator') {
        $row = az_model_video_public_row($id);
        $video = az_model_video_public_data($row);
        $owner = (int)$row['user_id'];
        $module = 'Model videos';
    } else {
        $row = az_public_video_row($id);
        $video = az_public_video_data($row);
        $owner = (int)$row['owner_id'];
        $q = az_db()->prepare('SELECT id FROM production_projects WHERE interview_id=? AND owner_id=?');
        $q->execute([$row['interview_id'], $owner]);
        [, $module] = az_news_source_module($row + ['origin' => 'production', 'project_id' => $q->fetchColumn() ?: null]);
    }
    if ($video['publishedAt'] > az_now()) throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    return ['origin' => $origin, 'id' => $id, 'ownerId' => $owner, 'title' => $video['title'],
        'body' => $video['description'], 'credit' => $video['modelName'], 'publishedAt' => $video['publishedAt'],
        'moduleLabel' => $module, 'originalUrl' => $video['watchUrl'], 'product' => null,
        'coverUrl' => $video['coverUrl'], 'mediaUrl' => $video['mediaUrl']];
}

function az_feed_engagement_summary(array $viewer, string $origin, string $id): array
{
    $q = az_db()->prepare("SELECT COUNT(*) FROM feed_post_likes l JOIN users u ON u.id=l.user_id
        WHERE l.source_type=? AND l.source_id=? AND u.status='active'");
    $q->execute([$origin, $id]);
    $likes = (int)$q->fetchColumn();
    $q = az_db()->prepare('SELECT 1 FROM feed_post_likes WHERE source_type=? AND source_id=? AND user_id=?');
    $q->execute([$origin, $id, (int)$viewer['id']]);
    $liked = (bool)$q->fetchColumn();
    $q = az_db()->prepare("SELECT COUNT(*) FROM feed_comments c JOIN users u ON u.id=c.user_id
        WHERE c.source_type=? AND c.source_id=? AND c.state='visible' AND u.status='active'");
    $q->execute([$origin, $id]);
    return ['key' => $origin . '/' . $id, 'liked' => $liked, 'likeCount' => $likes, 'commentCount' => (int)$q->fetchColumn()];
}

function az_feed_comment_row(string $id, string $origin, string $postId, bool $lock = false): array
{
    if (!az_valid_id($id)) throw new AzHttpError(404, 'This comment is unavailable.', 'not_found');
    $suffix = $lock && az_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $q = az_db()->prepare('SELECT * FROM feed_comments WHERE id=? AND source_type=? AND source_id=?' . $suffix);
    $q->execute([$id, $origin, $postId]);
    $row = $q->fetch();
    if (!$row) throw new AzHttpError(404, 'This comment is unavailable.', 'not_found');
    return $row;
}

/** Private profile names remain private when their owners participate in a discussion. */
function az_feed_comment_data(array $row, array $viewer): array
{
    $author = az_account_user((int)$row['user_id']);
    $own = (int)$row['user_id'] === (int)$viewer['id'];
    $admin = az_has_role($viewer, 'admin');
    $active = ($author['status'] ?? '') === 'active';
    $visible = $row['state'] === 'visible' && $active;
    $canRead = $visible || ($row['state'] === 'hidden' && ($own || $admin));
    $name = 'AZHottie member';
    if ($author && in_array(az_social_row((int)$author['id'])['visibility'], ['public', 'members'], true)) $name = az_social_name($author);
    if ($own) $name = 'You';
    if (!$canRead) $name = '';
    return ['id' => $row['id'], 'sequence' => (int)$row['comment_seq'], 'parentId' => $row['parent_id'],
        'replyToId' => $row['reply_to_id'], 'body' => $canRead ? $row['body'] : '',
        'author' => $name, 'state' => $canRead ? $row['state'] : 'removed', 'revision' => (int)$row['revision'],
        'createdAt' => $row['created_at'], 'edited' => $row['edited_at'] !== null,
        'canEdit' => $own && $row['state'] !== 'deleted', 'canDelete' => $own && $row['state'] !== 'deleted',
        'canReply' => $visible, 'canReport' => !$own && $visible,
        'canModerate' => $admin && $row['state'] !== 'deleted'];
}

function az_feed_engagement_comments(array $viewer, string $origin, string $id, array $options = []): array
{
    $after = az_integer($options['after'] ?? 0, 0, PHP_INT_MAX, 'Comment position');
    $where = "((c.state='visible' AND u.status='active')
        OR (c.state='hidden' AND (c.user_id=? OR ?=1))
        OR EXISTS(SELECT 1 FROM feed_comments child JOIN users cu ON cu.id=child.user_id
            WHERE child.parent_id=c.id AND child.state='visible' AND cu.status='active'))";
    $q = az_creator_club_query(az_db(), 'SELECT c.* FROM feed_comments c JOIN users u ON u.id=c.user_id
        WHERE c.source_type=? AND c.source_id=? AND c.comment_seq>? AND ' . $where . ' ORDER BY c.comment_seq LIMIT 21',
        [$origin, $id, $after, (int)$viewer['id'], az_has_role($viewer, 'admin') ? 1 : 0]);
    $rows = $q->fetchAll();
    $more = count($rows) > 20;
    if ($more) array_pop($rows);
    $last = $rows ? end($rows) : null;
    $focus = az_text($options['focus'] ?? '', 32, 'Comment');
    if ($focus !== '') {
        $target = az_feed_comment_row($focus, $origin, $id);
        $targets = [$target];
        if ($target['parent_id']) $targets[] = az_feed_comment_row($target['parent_id'], $origin, $id);
        $rows = array_values(array_column([...$rows, ...$targets], null, 'id'));
    }
    return ['comments' => array_map(static fn(array $row): array => az_feed_comment_data($row, $viewer), $rows),
        'nextAfter' => $more && $last ? (int)$last['comment_seq'] : null];
}

function az_feed_engagement_read(array $viewer, string $origin, string $id, array $options = []): array
{
    $viewer = az_feed_engagement_actor($viewer);
    az_feed_engagement_source($viewer, $origin, $id);
    return az_feed_engagement_summary($viewer, $origin, $id) + az_feed_engagement_comments($viewer, $origin, $id, $options);
}

function az_feed_engagement_notify(array $actor, array $source, array $recipients, string $commentId, ?int $replyRecipient = null): void
{
    foreach (array_unique($recipients) as $recipient) {
        if ((int)$recipient === (int)$actor['id']) continue;
        $viewer = az_account_user((int)$recipient);
        if (!$viewer || $viewer['status'] !== 'active') continue;
        try { az_feed_engagement_source($viewer, $source['origin'], $source['id']); }
        catch (AzHttpError $error) { if ($error->status === 404) continue; throw $error; }
        $kind = (int)$recipient === $replyRecipient ? 'reply' : 'comment';
        $title = $kind === 'reply' ? 'New reply to your comment' : 'New comment on your post';
        $href = 'feed-post.php?' . http_build_query(['origin' => $source['origin'], 'id' => $source['id'], 'comment' => $commentId]);
        az_agent_workspace_emit((int)$actor['id'], (int)$recipient, 'feed_' . $kind, $title,
            'Open the conversation to view the current post and comments.', $href, true);
    }
}

function az_feed_engagement_payload(string $action, array $body): array
{
    if ($action === 'like') return ['liked' => az_bool($body['liked'] ?? null, 'Like')];
    if ($action === 'comment') {
        $text = az_text($body['body'] ?? '', 2000, 'Comment');
        if ($text === '') throw new AzHttpError(400, 'Write a comment first.', 'comment_required');
        $reply = az_text($body['replyToId'] ?? '', 32, 'Reply');
        if ($reply !== '' && !az_valid_id($reply)) throw new AzHttpError(400, 'Choose a valid comment to reply to.', 'invalid_reply');
        return ['body' => $text, 'replyToId' => $reply];
    }
    if ($action === 'dismiss') return [
        'reportId' => az_text($body['reportId'] ?? '', 32, 'Report'),
        'revision' => az_integer($body['revision'] ?? null, 1, PHP_INT_MAX, 'Report revision'),
    ];
    $payload = ['commentId' => az_text($body['commentId'] ?? '', 32, 'Comment'),
        'revision' => az_integer($body['revision'] ?? null, 1, PHP_INT_MAX, 'Comment revision')];
    if ($action === 'edit') {
        $payload['body'] = az_text($body['body'] ?? '', 2000, 'Comment');
        if ($payload['body'] === '') throw new AzHttpError(400, 'Write a comment first.', 'comment_required');
    }
    if ($action === 'report') {
        $payload['reason'] = az_enum($body['reason'] ?? '', ['spam', 'harassment', 'inappropriate', 'other'], 'Report reason');
        $payload['detail'] = az_text($body['detail'] ?? '', 600, 'Report details');
    }
    if ($action === 'moderate') {
        $payload['decision'] = az_enum($body['decision'] ?? '', ['hide', 'restore'], 'Moderation action');
        $payload['note'] = az_text($body['note'] ?? '', 600, 'Moderation note');
    }
    return $payload;
}

/** The request receipt, comment mutation and notification records commit together. */
function az_feed_engagement_mutate(array $actor, string $action, array $body): array
{
    $action = az_enum($action, ['like', 'comment', 'edit', 'delete', 'report', 'moderate', 'dismiss'], 'Engagement action');
    [$origin, $id] = az_feed_engagement_identity($body);
    $token = az_text($body['requestToken'] ?? '', 32, 'Request token');
    if (!az_valid_id($token)) throw new AzHttpError(400, 'Reload the conversation before trying again.', 'invalid_request_token');
    $payload = az_feed_engagement_payload($action, $body);
    $fingerprint = hash('sha256', json_encode([$action, $origin, $id, $payload], JSON_THROW_ON_ERROR));
    $db = az_db();
    return az_creator_club_write($db, function () use ($db, $actor, $action, $origin, $id, $token, $payload, $fingerprint): array {
        $db->prepare('UPDATE users SET status=status WHERE id=?')->execute([(int)$actor['id']]);
        $actor = az_feed_engagement_actor($actor);
        $moderating = in_array($action, ['moderate', 'dismiss'], true);
        if ($moderating && !az_has_role($actor, 'admin')) throw new AzHttpError(403, 'Administrator access is required.', 'role_required');
        $source = $moderating ? null : az_feed_engagement_source($actor, $origin, $id);
        $q = $db->prepare('SELECT fingerprint,result_json FROM feed_engagement_requests WHERE actor_id=? AND request_token=?');
        $q->execute([(int)$actor['id'], $token]);
        if ($receipt = $q->fetch()) {
            if (!hash_equals($receipt['fingerprint'], $fingerprint)) throw new AzHttpError(409, 'This request was already used for a different change.', 'request_conflict');
            return json_decode($receipt['result_json'], true, 16, JSON_THROW_ON_ERROR);
        }
        $result = match ($action) {
            'like' => az_feed_like_save($actor, $origin, $id, $payload['liked']),
            'comment' => az_feed_comment_create($actor, $source, $payload),
            'edit', 'delete' => az_feed_comment_change($actor, $origin, $id, $action, $payload),
            'report' => az_feed_comment_report($actor, $origin, $id, $payload),
            'moderate' => az_feed_comment_moderate($actor, $origin, $id, $payload),
            'dismiss' => az_feed_comment_dismiss($actor, $origin, $id, $payload),
        };
        $db->prepare('INSERT INTO feed_engagement_requests(actor_id,request_token,fingerprint,result_json,created_at) VALUES(?,?,?,?,?)')
            ->execute([(int)$actor['id'], $token, $fingerprint, json_encode($result, JSON_THROW_ON_ERROR), az_now()]);
        return $result;
    });
}

function az_feed_like_save(array $actor, string $origin, string $id, bool $liked): array
{
    if ($liked) {
        $sql = 'INSERT INTO feed_post_likes(source_type,source_id,user_id,created_at) VALUES(?,?,?,?)';
        $sql .= az_db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)'
            : ' ON CONFLICT(source_type,source_id,user_id) DO NOTHING';
        az_db()->prepare($sql)->execute([$origin, $id, (int)$actor['id'], az_now()]);
    } else az_db()->prepare('DELETE FROM feed_post_likes WHERE source_type=? AND source_id=? AND user_id=?')->execute([$origin, $id, (int)$actor['id']]);
    return ['liked' => $liked];
}

function az_feed_comment_create(array $actor, array $source, array $payload): array
{
    az_account_throttle('feed-comment-' . $actor['id'], 60, 60);
    $target = $payload['replyToId'] !== '' ? az_feed_comment_row($payload['replyToId'], $source['origin'], $source['id'], true) : null;
    $recipients = [$source['ownerId']];
    if ($target) {
        $author = az_account_user((int)$target['user_id']);
        if ($target['state'] !== 'visible' || ($author['status'] ?? '') !== 'active') {
            throw new AzHttpError(409, 'This comment is no longer available for replies.', 'comment_changed');
        }
        $recipients[] = (int)$target['user_id'];
    }
    $id = az_id();
    $now = az_now();
    az_db()->prepare('INSERT INTO feed_comments(id,source_type,source_id,user_id,parent_id,reply_to_id,body,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')
        ->execute([$id, $source['origin'], $source['id'], (int)$actor['id'], $target ? ($target['parent_id'] ?: $target['id']) : null,
            $target['id'] ?? null, $payload['body'], $now, $now]);
    az_feed_engagement_notify($actor, $source, $recipients, $id, $target ? (int)$target['user_id'] : null);
    return ['commentId' => $id];
}

function az_feed_comment_change(array $actor, string $origin, string $id, string $action, array $payload): array
{
    $row = az_feed_comment_row($payload['commentId'], $origin, $id, true);
    if ((int)$row['user_id'] !== (int)$actor['id']) throw new AzHttpError(403, 'You can edit or delete your own comments.', 'comment_owner_required');
    if ((int)$row['revision'] !== $payload['revision'] || $row['state'] === 'deleted') {
        throw new AzHttpError(409, 'This comment changed. Reload the conversation before saving.', 'revision_conflict');
    }
    $q = az_db()->prepare('UPDATE feed_comments SET body=?,state=?,revision=revision+1,updated_at=?,edited_at=? WHERE id=? AND revision=?');
    $q->execute([$action === 'delete' ? '' : $payload['body'], $action === 'delete' ? 'deleted' : $row['state'], az_now(),
        $action === 'edit' ? az_now() : $row['edited_at'], $row['id'], $payload['revision']]);
    if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This comment changed. Reload the conversation.', 'revision_conflict');
    return ['commentId' => $row['id']];
}

function az_feed_comment_report(array $actor, string $origin, string $id, array $payload): array
{
    $row = az_feed_comment_row($payload['commentId'], $origin, $id, true);
    $author = az_account_user((int)$row['user_id']);
    if ($row['state'] !== 'visible' || (int)$row['revision'] !== $payload['revision'] || ($author['status'] ?? '') !== 'active') {
        throw new AzHttpError(409, 'This comment changed. Reload before reporting it.', 'revision_conflict');
    }
    if ((int)$row['user_id'] === (int)$actor['id']) throw new AzHttpError(400, 'Use the edit or delete controls for your own comment.', 'own_comment');
    $q = az_db()->prepare('SELECT id FROM feed_comment_reports WHERE comment_id=? AND comment_revision=? AND reporter_id=?');
    $q->execute([$row['id'], $row['revision'], (int)$actor['id']]);
    if ($report = $q->fetchColumn()) return ['reportId' => $report];
    az_account_throttle('feed-report-' . $actor['id'], 20, 3600);
    $report = az_id();
    az_db()->prepare('INSERT INTO feed_comment_reports(id,comment_id,reporter_id,comment_revision,reason,detail,created_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([$report, $row['id'], (int)$actor['id'], $row['revision'], $payload['reason'], $payload['detail'], az_now()]);
    foreach (az_agent_workspace_admin_ids() as $admin) {
        if ($admin === (int)$actor['id']) continue;
        az_agent_workspace_emit((int)$actor['id'], $admin, 'feed_report', 'Comment reported',
            'Review a reported comment in community moderation.', 'feed-moderation.php?report=' . $report, true);
    }
    return ['reportId' => $report];
}

function az_feed_comment_moderate(array $actor, string $origin, string $id, array $payload): array
{
    $row = az_feed_comment_row($payload['commentId'], $origin, $id, true);
    if ((int)$row['revision'] !== $payload['revision'] || $row['state'] === 'deleted') throw new AzHttpError(409, 'This comment changed. Reload before reviewing it.', 'revision_conflict');
    $state = $payload['decision'] === 'hide' ? 'hidden' : 'visible';
    $q = az_db()->prepare('UPDATE feed_comments SET state=?,revision=revision+1,updated_at=? WHERE id=? AND revision=?');
    $q->execute([$state, az_now(), $row['id'], $row['revision']]);
    if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This comment changed. Reload before reviewing it.', 'revision_conflict');
    if ($state === 'hidden') {
        az_db()->prepare("UPDATE feed_comment_reports SET state='actioned',revision=revision+1,reviewed_by=?,reviewed_at=? WHERE comment_id=? AND state='open'")
            ->execute([(int)$actor['id'], az_now(), $row['id']]);
    }
    az_db()->prepare('INSERT INTO feed_comment_moderation(id,comment_id,actor_id,action,note,created_at) VALUES(?,?,?,?,?,?)')
        ->execute([az_id(), $row['id'], (int)$actor['id'], $payload['decision'], $payload['note'], az_now()]);
    return ['commentId' => $row['id'], 'state' => $state];
}

function az_feed_comment_dismiss(array $actor, string $origin, string $id, array $payload): array
{
    if (!az_valid_id($payload['reportId'])) throw new AzHttpError(404, 'This report is unavailable.', 'not_found');
    $q = az_db()->prepare("UPDATE feed_comment_reports SET state='dismissed',revision=revision+1,reviewed_by=?,reviewed_at=?
        WHERE id=? AND revision=? AND state='open' AND comment_id IN(SELECT id FROM feed_comments WHERE source_type=? AND source_id=?)");
    $q->execute([(int)$actor['id'], az_now(), $payload['reportId'], $payload['revision'], $origin, $id]);
    if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This report changed. Reload the moderation queue.', 'revision_conflict');
    return ['reportId' => $payload['reportId']];
}
