<?php
declare(strict_types=1);

function az_upgrade_news_schema(PDO $db): void
{
    if (az_schema_version($db) < 57 || az_schema_version($db) >= 58) return;
    az_prepare_storage();
    $lock = fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('News migration lock unavailable.');
    try {
        if (az_schema_version($db) >= 58) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS news_posts (
            id CHAR(32) PRIMARY KEY, author_id $uid NOT NULL,
            title VARCHAR(200) NOT NULL, summary VARCHAR(600) NOT NULL, body $text NOT NULL,
            kind VARCHAR(16) NOT NULL DEFAULT 'post', media_id CHAR(32) NULL, media_owner_id $uid NULL, media_revision INTEGER NULL,
            product_id CHAR(32) NULL,
            state VARCHAR(16) NOT NULL DEFAULT 'draft', revision INTEGER NOT NULL DEFAULT 1,
            cover_storage_name VARCHAR(80) NULL, cover_mime_type VARCHAR(80) NULL,
            cover_alt VARCHAR(240) NOT NULL DEFAULT '',
            published_at VARCHAR(32) NULL, created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(author_id) REFERENCES users(id))$suffix");
        if ($mysql) {
            $q = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='creator_club_posts'");
            $columns = $q->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $columns = array_column($db->query('PRAGMA table_info(creator_club_posts)')->fetchAll(), 'name');
        }
        foreach (['photo_storage_name' => 'VARCHAR(80) NULL', 'photo_mime_type' => 'VARCHAR(80) NULL', 'photo_alt' => "VARCHAR(240) NOT NULL DEFAULT ''"] as $column => $definition) {
            if (!in_array($column, $columns, true)) $db->exec("ALTER TABLE creator_club_posts ADD COLUMN $column $definition");
        }
        if ($mysql) {
            $q = $db->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=?');
            $q->execute(['news_posts', 'news_publication']);
            if (!(int)$q->fetchColumn()) $db->exec('CREATE INDEX news_publication ON news_posts(state,published_at,id)');
        } else {
            $db->exec('CREATE INDEX IF NOT EXISTS news_publication ON news_posts(state,published_at,id)');
        }
        $db->exec('UPDATE studio_schema SET version=58 WHERE id=1');
        if (!$mysql) $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** Photos are stored in protected media and are delivered through their post's audience check. */
function az_post_photo_upload(array $photo): ?array
{
    if (($photo['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    if (($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($photo['tmp_name'] ?? '')) {
        throw new AzHttpError(400, 'The photo could not be uploaded. Choose it again.', 'upload_failed');
    }
    $size = filesize($photo['tmp_name']);
    if ($size === false || $size < 1 || $size > 5 * 1024 * 1024) {
        throw new AzHttpError(413, 'Choose a photo up to 5 MB.', 'photo_too_large');
    }
    $info = @getimagesize($photo['tmp_name']);
    $mime = $info['mime'] ?? '';
    if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $info[0] > 12000 || $info[1] > 12000 || $info[0] * $info[1] > 40000000) {
        throw new AzHttpError(415, 'Choose a JPG, PNG, or WebP photo up to 40 megapixels.', 'unsupported_photo');
    }
    $storage = az_id() . '.bin';
    $path = az_media_path(['storage_name' => $storage]);
    if (!move_uploaded_file($photo['tmp_name'], $path)) {
        throw new AzHttpError(507, 'The server could not save this photo.', 'storage_unavailable');
    }
    @chmod($path, 0640);
    return ['storage_name' => $storage, 'mime_type' => $mime];
}

function az_news_row(string $id): array
{
    if (!az_valid_id($id)) throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    $q = az_db()->prepare("SELECT * FROM news_posts WHERE id=? AND state<>'deleted'");
    $q->execute([$id]);
    $row = $q->fetch();
    if (!$row) throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    return $row;
}

function az_news_read(string $id, array $viewer, bool $preview = false): array
{
    if ($preview && !az_has_role($viewer, 'admin')) {
        throw new AzHttpError(403, 'Administrator access is required to preview a draft.', 'role_required');
    }
    $row = az_news_row($id);
    if (!$preview) {
        $author = az_account_user((int)$row['author_id']);
        if ($row['state'] !== 'published' || !$row['published_at'] || $row['published_at'] > az_now() || ($author['status'] ?? '') !== 'active') {
            throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
        }
    }
    if ($row['media_id']) {
        $media = az_personal_media_row($row['media_id'], (int)$row['media_owner_id']);
        $owner = az_account_user((int)$row['media_owner_id']);
        if ((int)$media['revision'] !== (int)$row['media_revision'] || ($owner['status'] ?? '') !== 'active') {
            throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
        }
    }
    if (!$preview && $row['product_id'] && !az_news_product($row['product_id'])) {
        throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    }
    return $row;
}

function az_news_save(array $body, array $actor, ?array $cover = null): array
{
    if (($actor['status'] ?? '') !== 'active' || !az_has_role($actor, 'admin')) {
        throw new AzHttpError(403, 'Administrator access is required to publish news.', 'role_required');
    }
    $id = az_text($body['id'] ?? '', 32, 'Post ID');
    if (!az_valid_id($id)) throw new AzHttpError(400, 'The post ID is invalid. Reload the editor.', 'invalid_id');
    $revision = az_integer($body['revision'] ?? null, 0, PHP_INT_MAX, 'Revision');
    $q = az_db()->prepare('SELECT * FROM news_posts WHERE id=?');
    $q->execute([$id]);
    $old = $q->fetch() ?: null;
    if (($old['state'] ?? '') === 'deleted') throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    if (($old && (int)$old['revision'] !== $revision) || (!$old && $revision !== 0)) {
        throw new AzHttpError(409, 'This post changed in another tab. Copy your edits and reload the saved post.', 'revision_conflict');
    }
    $action = az_enum($body['action'] ?? '', ['save', 'publish', 'unpublish'], 'Post action');
    $title = az_text($body['title'] ?? '', 200, 'Title');
    $summary = az_text($body['summary'] ?? '', 600, 'Summary');
    $content = az_text($body['body'] ?? '', 6000, 'Post');
    $alt = az_text($body['cover_alt'] ?? '', 240, 'Image description');
    $kind = az_enum($body['kind'] ?? 'post', ['post', 'photo', 'video', 'product', 'card'], 'Post type');
    $mediaId = az_text($body['media_id'] ?? '', 32, 'Video');
    $productId = az_text($body['product_id'] ?? '', 32, 'Product');
    $media = null;
    if ($kind === 'video' && $mediaId !== '') {
        $mediaOwner = $old && $old['media_id'] === $mediaId ? (int)$old['media_owner_id'] : (int)$actor['id'];
        $media = az_personal_media_row($mediaId, $mediaOwner);
        if (!str_starts_with((string)$media['mime_type'], 'video/') || !is_file(az_media_path($media))) {
            throw new AzHttpError(400, 'Choose an available video from your media library.', 'video_required');
        }
    }
    if ($kind === 'product' && $productId !== '' && !az_news_product($productId)) {
        throw new AzHttpError(409, 'Choose a product currently available in the shop.', 'product_unavailable');
    }
    $state = $old['state'] ?? 'draft';
    if ($action === 'publish') $state = 'published';
    if ($action === 'unpublish') $state = 'draft';
    if ($state === 'published') {
        if ($kind === 'post' && $content === '') throw new AzHttpError(400, 'Write a post before publishing.', 'body_required');
        if ($kind === 'video' && !$media) throw new AzHttpError(400, 'Choose a video before publishing.', 'video_required');
        if ($kind === 'product' && $productId === '') throw new AzHttpError(400, 'Choose a product before publishing.', 'product_required');
    }
    if ($title === '' && $content === '' && $state === 'draft') $title = 'Untitled draft';
    $storage = $old['cover_storage_name'] ?? null;
    $mime = $old['cover_mime_type'] ?? null;
    if (az_bool($body['remove_cover'] ?? false, 'Remove image')) {
        $storage = null;
        $mime = null;
    }
    if ($kind !== 'photo') {
        $storage = null;
        $mime = null;
    }
    $uploaded = $kind === 'photo' && $cover ? az_post_photo_upload($cover) : null;
    if ($uploaded) {
        $storage = $uploaded['storage_name'];
        $mime = $uploaded['mime_type'];
    }
    $now = az_now();
    $publishedAt = $state === 'published' ? ($old['published_at'] ?? $now) : null;
    try {
        if ($state === 'published' && $kind === 'photo' && !$storage) {
            throw new AzHttpError(400, 'Choose a photo before publishing.', 'photo_required');
        }
        $values = [$title, $summary, $content, $state, $storage, $mime, $alt, $publishedAt, $now,
            $kind, $media['id'] ?? null, $media['user_id'] ?? null, $media['revision'] ?? null, $kind === 'product' && $productId !== '' ? $productId : null];
        $db = az_db();
        az_creator_club_write($db, function () use ($db, $old, $id, $revision, $actor, $now, $kind, $state, $body, $values): void {
            $previousCard = ($old['kind'] ?? '') === 'card' ? az_post_card_attachment($db, 'news', $id) : null;
            $card = $kind === 'card' ? az_post_card_select($db, $previousCard, $body, (int)$actor['id']) : null;
            if ($kind === 'card' && $state === 'published' && !$card) {
                throw new AzHttpError(400, 'Choose a card before publishing.', 'card_required');
            }
            if ($old) {
                $q = $db->prepare('UPDATE news_posts SET title=?,summary=?,body=?,state=?,cover_storage_name=?,cover_mime_type=?,cover_alt=?,published_at=?,updated_at=?,kind=?,media_id=?,media_owner_id=?,media_revision=?,product_id=?,revision=revision+1 WHERE id=? AND revision=?');
                $q->execute([...$values, $id, $revision]);
                if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This post changed. Reload the saved post.', 'revision_conflict');
            } else {
                $q = $db->prepare('INSERT INTO news_posts(title,summary,body,state,cover_storage_name,cover_mime_type,cover_alt,published_at,updated_at,kind,media_id,media_owner_id,media_revision,product_id,id,author_id,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                $q->execute([...$values, $id, (int)$actor['id'], $now]);
            }
            az_post_card_save($db, 'news', $id, $previousCard, $card);
        });
    } catch (Throwable $error) {
        if ($uploaded) @unlink(az_media_path($uploaded));
        throw $error;
    }
    if (!empty($old['cover_storage_name']) && $old['cover_storage_name'] !== $storage) {
        @unlink(az_media_path(['storage_name' => $old['cover_storage_name']]));
    }
    return az_news_row($id);
}

function az_news_product(string $id): ?array
{
    return az_news_products([$id])[$id] ?? null;
}

function az_news_products(array $ids): array
{
    $layout = az_shop_homepage_public();
    if (!$layout['storeEnabled']) return [];
    $result = [];
    foreach (array_chunk(array_unique($ids), 24) as $chunk) {
        foreach (az_shop_public_products($chunk) as $product) {
            if (!empty($layout['categories'][$product['category']])) $result[$product['id']] = $product;
        }
    }
    return $result;
}

function az_news_excerpt(string $value, int $length = 260): string
{
    $value = preg_replace('/\s+/u', ' ', $value) ?? '';
    $excerpt = mb_safe_trim($value, $length);
    return $excerpt === $value ? $excerpt : rtrim($excerpt) . '…';
}

/** Module labels follow saved production records, including previously published cuts. */
function az_news_source_module(array $row): array
{
    if($row['origin']==='promotion')return ['promotions','Shop promotions'];
    if($row['origin']==='card_campaign')return ['promotions','Card campaigns'];
    if ($row['origin'] === 'news') return $row['kind'] === 'product' ? ['products', 'Products'] : ['news', 'Studio posts'];
    if ($row['origin'] === 'club') return ['creator-club', 'Creator Club'];
    if ($row['origin'] === 'creator') return ['model-videos', 'Model videos'];
    if (empty($row['project_id'])) return ['interviews', 'Model interviews'];
    $source = json_decode($row['source_edit_json'], true);
    $timeline = is_array($source) ? ($source['timelineId'] ?? '') : '';
    if (is_string($timeline) && az_valid_id($timeline)) {
        $q = az_db()->prepare("SELECT a.applied_timeline_revision FROM edit_ai_proposals a
            JOIN production_edits e ON e.id=a.applied_timeline_id AND e.owner_id=a.owner_id AND e.project_id=a.project_id
            WHERE e.id=? AND e.project_id=? AND e.owner_id=? AND a.state='applied'");
        $q->execute([$timeline, $row['project_id'], $row['owner_id']]);
        $applied = $q->fetchColumn();
        if ($applied !== false && (int)($source['timelineRevision'] ?? 0) >= (int)$applied) return ['ai-edits', 'AI edits'];
    }
    return ['video-studio', 'Video Studio'];
}

/** Published sources are read directly, so edits and withdrawals appear without a second copy. */
function az_member_news_feed(array $viewer, array $query, ?int $authorId = null): array
{
    az_creator_club_require_active($viewer, az_db());
    $source = az_enum($query['source'] ?? 'all', ['all', 'news', 'production', 'creator', 'club', 'products','promotions'], 'Feed filter');
    $search = az_text($query['search'] ?? '', 120, 'Search');
    $page = az_integer($query['page'] ?? 1, 1, 100000, 'Page');
    $now = az_now();
    $cursor = az_text($query['cursor'] ?? '', 1024, 'Feed page');
    $scopeParts = [(int)$viewer['id'], $source, $search];
    if ($authorId !== null) $scopeParts[] = $authorId;
    $scope = hash('sha256', json_encode($scopeParts));
    $after = null;
    if ($cursor !== '') {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        $after = $raw === false ? null : json_decode($raw, true);
        if (!is_array($after) || ($after['scope'] ?? null) !== $scope
            || !is_string($after['date'] ?? null) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $after['date'])
            || !in_array($after['origin'] ?? null, ['news', 'production', 'creator', 'club','promotion','card_campaign'], true)
            || !is_string($after['id'] ?? null) || !az_valid_id($after['id'])) {
            throw new AzHttpError(400, 'This feed page no longer matches your filters. Return to the latest posts.', 'invalid_feed_cursor');
        }
    }
    // Product posts use the same current catalog checks as the storefront.
    $ids = az_db()->query("SELECT DISTINCT product_id FROM news_posts WHERE state='published' AND product_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $products = az_news_products($ids);
    $productWhere = 'n.product_id IS NULL';
    $productArgs = array_keys($products);
    if ($productArgs) $productWhere .= ' OR n.product_id IN (' . implode(',', array_fill(0, count($productArgs), '?')) . ')';
    [$clubWhere, $clubArgs] = az_creator_club_feed_predicate($viewer, $now, true);
    $parts = [
        'news' => "SELECT n.id,n.title,n.body AS description,n.summary,'AZHottie Studio' AS credit,n.published_at,n.updated_at,
            COALESCE(m.duration_ms,0) AS duration_ms,COALESCE(m.mime_type,'') AS mime_type,
            COALESCE(n.cover_storage_name,m.cover_storage_name) AS cover_storage_name,n.cover_alt,n.revision AS source_revision,
            'news' AS origin,'' AS source_edit_json,NULL AS project_id,n.author_id AS owner_id,n.kind,n.product_id,'' AS audience
            FROM news_posts n JOIN users u ON u.id=n.author_id
            LEFT JOIN personal_media m ON m.id=n.media_id AND m.user_id=n.media_owner_id AND m.revision=n.media_revision
            WHERE n.state='published' AND n.published_at IS NOT NULL AND u.status='active'
            AND (n.media_id IS NULL OR (m.id IS NOT NULL AND EXISTS(SELECT 1 FROM users mu WHERE mu.id=n.media_owner_id AND mu.status='active'))) AND ($productWhere)",
        'production' => "SELECT v.id,v.fan_title AS title,v.fan_description AS description,'' AS summary,v.fan_credit AS credit,
            v.fan_published_at AS published_at,v.fan_updated_at AS updated_at,v.duration_ms,v.mime_type,
            v.cover_storage_name,'' AS cover_alt,v.revision AS source_revision,'production' AS origin,v.source_edit_json,
            p.id AS project_id,v.owner_id,'video' AS kind,NULL AS product_id,'' AS audience
            FROM finished_videos v JOIN interviews i ON i.id=v.interview_id JOIN users u ON u.id=v.owner_id
            LEFT JOIN production_projects p ON p.interview_id=i.id AND p.owner_id=v.owner_id
            WHERE " . az_public_video_conditions(),
        'creator' => "SELECT v.id,v.title,v.description,'' AS summary,v.public_credit AS credit,v.published_at,v.updated_at,
            m.duration_ms,m.mime_type,m.cover_storage_name,'' AS cover_alt,m.revision AS source_revision,
            'creator' AS origin,'' AS source_edit_json,NULL AS project_id,0 AS owner_id,
            'video' AS kind,NULL AS product_id,'' AS audience
            FROM model_videos v JOIN personal_media m ON m.id=v.media_id AND m.user_id=v.user_id JOIN users u ON u.id=v.user_id
            WHERE v.status='published' AND v.published_at IS NOT NULL AND v.rights_confirmed=1 AND u.status='active'
            AND EXISTS(SELECT 1 FROM user_roles ur WHERE ur.user_id=v.user_id AND ur.role='model')",
        'club' => "SELECT p.id,p.title,p.body AS description,'' AS summary," . az_creator_club_name_sql() . " AS credit,
            p.published_at,p.updated_at,COALESCE(m.duration_ms,0) AS duration_ms,COALESCE(m.mime_type,'') AS mime_type,
            p.photo_storage_name AS cover_storage_name,p.photo_alt AS cover_alt,p.revision AS source_revision,
            'club' AS origin,'' AS source_edit_json,NULL AS project_id,p.creator_id AS owner_id,
            CASE WHEN p.photo_storage_name IS NOT NULL THEN 'photo' WHEN p.media_id IS NOT NULL THEN 'video' ELSE 'post' END AS kind,
            NULL AS product_id,p.audience FROM creator_club_posts p JOIN users u ON u.id=p.creator_id
            LEFT JOIN user_social_profiles s ON s.user_id=p.creator_id
            LEFT JOIN personal_media m ON m.id=p.media_id AND m.user_id=p.creator_id
            WHERE $clubWhere",
    ];
    if ($authorId === null) {
        $saleIds = array_column(array_filter(az_sale_public_campaigns(), static fn(array $s): bool => (bool)$s['show_feed']), 'id');
        if ($saleIds) $parts[] = "SELECT s.id,s.title,s.description,'' AS summary,'AZHottie Shop' AS credit,s.published_at,s.updated_at,0 AS duration_ms,'' AS mime_type,
            NULL AS cover_storage_name,'' AS cover_alt,s.revision AS source_revision,'promotion' AS origin,'' AS source_edit_json,NULL AS project_id,s.created_by AS owner_id,'post' AS kind,NULL AS product_id,'' AS audience
            FROM shop_sale_campaigns s WHERE s.id IN (" . implode(',', array_map(static fn($id) => az_db()->quote($id), $saleIds)) . ')';
    } else {
        $parts = [$parts['news'], $parts['club']];
    }
    $launches=array_filter(az_card_campaign_public_rows($authorId,$viewer,false,250),static fn($c)=>(bool)$c['show_feed']);
    if($launches){
        $dates=[];$ids=[];
        foreach($launches as $c){
            $id=az_db()->quote($c['id']);$ids[]=$id;
            $epoch=$c['access_mode']==='early'&&time()>=(int)$c['public_epoch']?(int)$c['public_epoch']:(int)$c['starts_epoch'];
            $dates[]='WHEN '.$id.' THEN '.az_db()->quote(gmdate('Y-m-d\TH:i:s\Z',$epoch));
        }
        $parts[]="SELECT c.id,c.title,c.description,'' AS summary,u.name AS credit,
            CASE c.id ".implode(' ',$dates)." END AS published_at,c.updated_at,0 AS duration_ms,'' AS mime_type,NULL AS cover_storage_name,
            '' AS cover_alt,c.revision AS source_revision,'card_campaign' AS origin,'' AS source_edit_json,NULL AS project_id,
            c.owner_id,'post' AS kind,NULL AS product_id,'' AS audience
            FROM creative_card_campaigns c JOIN users u ON u.id=c.owner_id WHERE c.id IN (".implode(',',$ids).")";
    }
    $from = ' FROM (' . implode(' UNION ALL ', $parts) . ') AS posts WHERE published_at<=?';
    $args = [...$productArgs, ...$clubArgs, $now];
    if ($authorId !== null) {
        $from .= ' AND owner_id=?';
        $args[] = $authorId;
    }
    if($source==='promotions'){$from.=" AND origin IN ('promotion','card_campaign')";}
    elseif ($source === 'products') {
        $from .= " AND origin='news' AND kind='product'";
    } elseif ($source === 'news') {
        $from .= " AND origin='news' AND kind<>'product'";
    } elseif ($source !== 'all') {
        $from .= ' AND origin=?';
        $args[] = $source;
    }
    if ($search !== '') {
        $from .= ' AND (title LIKE ? OR description LIKE ? OR summary LIKE ? OR credit LIKE ?)';
        array_push($args, ...array_fill(0, 4, '%' . $search . '%'));
    }
    $q = az_creator_club_query(az_db(), 'SELECT COUNT(*)' . $from, $args);
    $total = (int)$q->fetchColumn();
    if ($after) {
        $from .= ' AND (published_at<? OR (published_at=? AND origin>?) OR (published_at=? AND origin=? AND id<?))';
        array_push($args, $after['date'], $after['date'], $after['origin'], $after['date'], $after['origin'], $after['id']);
    }
    $q = az_creator_club_query(az_db(), 'SELECT *' . $from . ' ORDER BY published_at DESC,origin,id DESC LIMIT 13', $args);
    $rows = $q->fetchAll();
    $hasMore = count($rows) > 12;
    if ($hasMore) array_pop($rows);
    $last = $rows ? end($rows) : null;
    $nextCursor = $hasMore && $last ? rtrim(strtr(base64_encode(json_encode([
        'scope' => $scope, 'date' => $last['published_at'], 'origin' => $last['origin'], 'id' => $last['id'],
    ])), '+/', '-_'), '=') : null;
    $posts = [];
    foreach ($rows as $row) {
        [$module, $label] = az_news_source_module($row);
        $news = $row['origin'] === 'news';
        $club = $row['origin'] === 'club';
        $endpoint = match ($row['origin']) {
            'news' => 'news-media.php', 'club' => 'creator-club-media.php',
            'creator' => 'model-video-file.php', default => 'public-media.php',
        };
        $identity = ($club ? 'post=' : 'id=') . $row['id'];
        $product = $row['product_id'] ? ($products[$row['product_id']] ?? null) : null;
        $url = az_url(($news ? 'feed.php?post=' : 'watch.php?id=') . $row['id']);
        if ($club) $url = az_url('creator-club.php?creator=' . $row['owner_id'] . '#club-posts');
        if ($product) $url = az_url('shop-product.php?id=' . $product['id']);
        if($row['origin']==='promotion')$url=az_url('shop.php?sale='.$row['id'].'#shop-browse');
        if($row['origin']==='card_campaign')$url=az_url('card-campaign.php?id='.$row['id'].'&from=feed');
        $cover = $row['cover_storage_name'] ? az_url($endpoint . '?' . $identity . '&type=' . ($club ? 'photo' : 'cover') . '&v=' . $row['source_revision']) : null;
        if ($product) $cover = $product['images'][0]['src'] ?? null;
        $posts[] = [
            'id' => $row['id'], 'title' => (string)$row['title'], 'origin' => $row['origin'],
            'ownerId' => (int)$row['owner_id'], 'revision' => (int)$row['source_revision'],
            'excerpt' => $news || $club ? (string)$row['description'] : az_news_excerpt((string)$row['description']),
            'credit' => $row['credit'] ?: 'AZHottie Studio', 'publishedAt' => $row['published_at'],
            'module' => $module, 'moduleLabel' => $label, 'durationMs' => (int)$row['duration_ms'],
            'url' => $url, 'mediaUrl' => $row['kind'] === 'video' ? az_url($endpoint . '?' . $identity . '&type=' . ($row['origin'] === 'production' ? 'finished' : 'video')) : null,
            'profileUrl' => ($club||$row['origin']==='card_campaign') ? az_url('user.php?id=' . (int)$row['owner_id'] . '#profile-posts') : null,
            'coverUrl' => $cover, 'coverAlt' => $row['cover_alt'], 'kind' => $row['kind'],
            'audienceLabel' => $club ? ($row['audience'] === 'followers' ? 'Free followers' : 'Tier members') : 'AZHottie members',
            'product' => $product,
        ];
    }
    return ['posts' => $posts, 'total' => $total, 'page' => $page, 'hasMore' => $hasMore, 'nextCursor' => $nextCursor,
        'source' => $source, 'search' => $search, 'older' => $after !== null];
}
