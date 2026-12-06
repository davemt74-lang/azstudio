<?php
declare(strict_types=1);

function az_creative_external_clip(mixed $input): array
{
    $url = az_text($input, 2000, 'Video URL');
    $parsed = parse_url($url);
    if (!$parsed || ($parsed['scheme'] ?? '') !== 'https' || empty($parsed['host'])
        || isset($parsed['user']) || isset($parsed['pass']) || !filter_var($url, FILTER_VALIDATE_URL)) {
        throw new AzHttpError(400, 'Use an HTTPS video URL.', 'invalid_card_video');
    }
    $host = strtolower($parsed['host']);
    $path = $parsed['path'] ?? '';
    if (in_array($host, ['youtu.be', 'youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
        parse_str($parsed['query'] ?? '', $query);
        $video = $host === 'youtu.be' ? trim($path, '/') : ($query['v'] ?? preg_replace('#^/(?:shorts|embed)/#', '', $path));
        if (is_string($video) && preg_match('/\A[A-Za-z0-9_-]{11}\z/D', $video)) {
            return ['kind' => 'embed', 'url' => 'https://www.youtube-nocookie.com/embed/' . $video];
        }
    } elseif (in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)
        && preg_match('#^/(?:video/)?([0-9]{1,16})/?$#D', $path, $matches)) {
        return ['kind' => 'embed', 'url' => 'https://player.vimeo.com/video/' . $matches[1]];
    } else {
        return ['kind' => 'direct', 'url' => $url];
    }
    throw new AzHttpError(400, 'Use an individual YouTube or Vimeo video link.', 'invalid_card_video');
}

function az_creative_card_snapshot(array $data, array $assets): array
{
    $design = $data['design'] ?? null;
    if (!is_array($design) || ($design['version'] ?? null) !== 1 || !is_array($design['panels'] ?? null)) {
        throw new AzHttpError(400, 'Save a valid card design.', 'invalid_card');
    }
    $size = az_enum($design['size'] ?? '', ['4x6', '5x7'], 'Folded size');
    $default = az_enum($data['defaultView'] ?? 'front', ['front', 'open'], 'Opening view');
    $faces = [];
    foreach (['front', 'left', 'right', 'back'] as $side) {
        $id = az_creative_project_id($data['faces'][$side]['$asset'] ?? null);
        if (!str_starts_with($assets[$id]['mime'] ?? '', 'image/')) throw new AzHttpError(400, 'Render all card faces before saving.', 'invalid_card_face');
        $faces[$side] = $id;
    }

    $media = $data['media'] ?? [];
    if (!is_array($media) || !is_array($media['clips'] ?? []) || !is_array($media['hotspots'] ?? [])) {
        throw new AzHttpError(400, 'Save valid card video settings.', 'invalid_card_video');
    }
    $clips = [];
    foreach ($media['clips'] ?? [] as $clip) {
        $id = az_creative_project_id($clip['id'] ?? null);
        if (isset($clip['url'])) {
            $clips[$id] = az_creative_external_clip($clip['url']);
        } else {
            $file = az_creative_project_id($clip['file']['$asset'] ?? null);
            if (!str_starts_with($assets[$file]['mime'] ?? '', 'video/')) throw new AzHttpError(400, 'Choose an uploaded video.', 'invalid_card_video');
            $clips[$id] = ['kind' => 'upload', 'asset' => $file];
        }
    }
    $hotspots = [];
    foreach (array_keys($faces) as $side) {
        $hotspots[$side] = [];
        if (!is_array($media['hotspots'][$side] ?? [])) throw new AzHttpError(400, 'A card video is outside the card face.', 'invalid_card_hotspot');
        foreach ($media['hotspots'][$side] ?? [] as $hotspot) {
            $id = az_creative_project_id($hotspot['clip'] ?? null);
            if (!isset($clips[$id])) throw new AzHttpError(400, 'A card video is missing.', 'invalid_card_video');
            $bounds = ['clip' => $id];
            foreach (['x', 'y', 'w', 'h'] as $coordinate) {
                $value = $hotspot[$coordinate] ?? null;
                if ((!is_float($value) && !is_int($value)) || $value < 0 || $value > 1) {
                    throw new AzHttpError(400, 'A card video is outside the card face.', 'invalid_card_hotspot');
                }
                $bounds[$coordinate] = $value;
            }
            $hotspots[$side][] = $bounds;
        }
    }
    return ['size' => $size, 'defaultView' => $default, 'faces' => $faces, 'hotspots' => $hotspots, 'clips' => $clips];
}

function az_creative_club_draft_posts(int $owner): array
{
    $query = az_db()->prepare("SELECT id,title FROM creator_club_posts WHERE creator_id=?
        AND state IN ('draft','rejected','withdrawn') ORDER BY updated_at DESC,id DESC LIMIT 100");
    $query->execute([$owner]);
    return $query->fetchAll();
}

function az_creative_publish(array $actor, array $body): array
{
    $owner = (int)$actor['id'];
    $cardId = az_creative_project_id($body['id'] ?? null);
    $revision = az_integer($body['revision'] ?? 0, 1, PHP_INT_MAX, 'Card revision');
    $postId = az_text($body['postId'] ?? '', 32, 'Club post');
    if ($postId !== '' && !az_has_role($actor, 'model')) throw new AzHttpError(403, 'A model account is required for Club posts.', 'club_role_required');
    $protect = az_bool($body['protectVideos'] ?? false, 'Video password protection');
    $password = $body['password'] ?? '';
    $db = az_db();
    return az_creator_club_write($db, function () use ($db, $owner, $cardId, $revision, $postId, $protect, $password): array {
        // Serialize with Club edits, review decisions and scheduled releases for this creator.
        $db->prepare('UPDATE users SET status=status WHERE id=?')->execute([$owner]);
        $project = az_creative_project($cardId, $owner);
        if ($project['kind'] !== 'card' || (int)$project['revision'] !== $revision) throw new AzHttpError(409, 'Reopen the latest saved card before publishing.', 'revision_conflict');
        $old = $db->prepare('SELECT * FROM creative_card_publications WHERE card_id=?');
        $old->execute([$cardId]);
        $previous = $old->fetch();
        if ($postId !== '') {
            $query = $db->prepare("SELECT id FROM creator_club_posts WHERE id=? AND creator_id=? AND state IN ('draft','rejected','withdrawn')");
            $query->execute([az_creative_project_id($postId), $owner]);
            if (!$query->fetchColumn()) throw new AzHttpError(409, 'Choose one of your editable Club posts. Submit it for review once the card is attached.', 'club_post_unavailable');
            $query = $db->prepare('SELECT card_id FROM creative_card_publications WHERE post_id=? AND card_id<>?');
            $query->execute([$postId, $cardId]);
            if ($query->fetchColumn()) throw new AzHttpError(409, 'This Club post already has a card.', 'club_card_exists');
            $db->prepare('UPDATE creator_club_posts SET revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(), $postId]);
            az_creator_club_audit($db, 'post', $postId, $owner, 'card_attached');
        }

        $data = json_decode($project['payload'], true, 64, JSON_THROW_ON_ERROR);
        $snapshot = az_creative_card_snapshot($data, az_creative_project_assets($data, $owner));
        $hash = null;
        if ($protect && $snapshot['clips']) {
            $hash = $password === '' ? ($previous['password_hash'] ?? null) : password_hash(az_account_password($password), PASSWORD_DEFAULT);
            if (!$hash) throw new AzHttpError(400, 'Set a password for this card’s videos.', 'invalid_password');
        }
        // A public release stores rendered faces and clip access data. The editable project stays private.
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $version = az_id();
        $now = az_now();
        if ($previous) {
            $db->prepare('UPDATE creative_card_publications SET post_id=?,name=?,snapshot=?,password_hash=?,draft_revision=?,version_id=?,published_at=? WHERE card_id=?')
                ->execute([$postId ?: null, $project['name'], $encoded, $hash, $revision, $version, $now, $cardId]);
        } else {
            $db->prepare('INSERT INTO creative_card_publications(post_id,name,snapshot,password_hash,draft_revision,version_id,published_at,card_id) VALUES(?,?,?,?,?,?,?,?)')
                ->execute([$postId ?: null, $project['name'], $encoded, $hash, $revision, $version, $now, $cardId]);
        }
        $files = array_values($snapshot['faces']);
        foreach ($snapshot['clips'] as $clip) {
            if ($clip['kind'] === 'upload') $files[] = $clip['asset'];
        }
        az_creative_replace_refs($cardId, 'publication', array_unique($files));
        if ($postId !== '' || ($previous && $previous['post_id'] !== null)) az_creative_library_restrict($db, $cardId);
        return ['url' => az_url('creator-card.php?id=' . $cardId), 'protectedVideos' => $hash !== null, 'clubPostId' => $postId ?: null, 'publishedEdit' => $revision];
    });
}

function az_creative_remove_publication(string $id, int $owner, int $revision, bool $delete = false): void
{
    $db = az_db();
    az_creator_club_write($db, function () use ($db, $id, $owner, $revision, $delete): void {
        az_creative_library_owner_lock($db, $owner);
        $project = az_creative_project($id, $owner);
        if ((int)$project['revision'] !== $revision) throw new AzHttpError(409, 'Reopen this project before changing it.', 'revision_conflict');
        if ($project['kind'] === 'card') az_creative_library_restrict($db, $id);
        if ($delete) {
            if (az_schema_version($db) >= 70) $db->prepare("UPDATE creative_print_editions SET state='withdrawn',reviewed_at=? WHERE card_id=? AND state='pending'")
                ->execute([az_now(),$id]);
            $db->prepare('DELETE FROM creative_projects WHERE id=? AND owner_id=? AND revision=?')->execute([$id, $owner, $revision]);
        } else {
            $db->prepare('DELETE FROM creative_card_publications WHERE card_id=?')->execute([$id]);
            az_creative_replace_refs($id, 'publication', []);
        }
    });
}

function az_creative_card(string $id, ?array $viewer): array
{
    $db = az_creative_db();
    $query = $db->prepare('SELECT p.*,d.owner_id FROM creative_card_publications p JOIN creative_projects d ON d.id=p.card_id WHERE p.card_id=?');
    $query->execute([az_creative_project_id($id)]);
    $row = $query->fetch();
    $author = $row ? az_account_user((int)$row['owner_id']) : null;
    if (!$author || !az_creative_can_author($author)) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    if ($row['post_id'] !== null) {
        $post = az_creator_club_post_row($row['post_id'], $viewer);
        if ((int)$post['creator_id'] !== (int)$row['owner_id']) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    }
    $row['content'] = json_decode($row['snapshot'], true, 32, JSON_THROW_ON_ERROR);
    return $row;
}

function az_creative_card_unlock(array $card, mixed $password): void
{
    if (!$card['password_hash'] || az_creative_card_is_unlocked($card)) return;
    az_account_throttle('creative-card:' . $card['card_id'], 12, 900);
    if (!is_string($password) || strlen($password) > 72 || !password_verify($password, $card['password_hash'])) {
        throw new AzHttpError(403, 'Enter the correct video password.', 'invalid_password');
    }
    $_SESSION['creative_video_unlocks'][$card['card_id']] = ['version' => $card['version_id'], 'expires' => time() + 1800];
    if (count($_SESSION['creative_video_unlocks']) > 30) array_shift($_SESSION['creative_video_unlocks']);
}

function az_creative_card_is_unlocked(array $card): bool
{
    $grant = $_SESSION['creative_video_unlocks'][$card['card_id']] ?? [];
    return !$card['password_hash'] || (($grant['version'] ?? null) === $card['version_id'] && ($grant['expires'] ?? 0) > time());
}

function az_creative_card_summary(array $row): array
{
    return ['id' => $row['card_id'], 'name' => $row['name'], 'url' => 'creator-card.php?id=' . $row['card_id'],
        'cover' => 'creative-media.php?card=' . $row['card_id'] . '&face=front&v=' . $row['version_id']];
}

/** Includes the author status and role in every public discovery query. */
function az_creative_public_card_sql(bool $withProducts = false): string
{
    $products = $withProducts ? ' JOIN creative_card_products l ON l.card_id=p.card_id' : '';
    return "FROM creative_card_publications p JOIN creative_projects d ON d.id=p.card_id
        JOIN users u ON u.id=d.owner_id AND u.status='active'$products
        WHERE p.post_id IS NULL AND EXISTS(
            SELECT 1 FROM user_roles r WHERE r.user_id=u.id AND r.role IN ('model','professional','editor','admin')
        )";
}

function az_creative_public_cards(?int $owner = null, int $page = 1): array
{
    $db = az_db();
    if (!az_creative_schema_ready($db)) return ['cards' => [], 'hasMore' => false];
    $offset = max(0, ($page - 1) * 12);
    $query = $db->prepare('SELECT p.card_id,p.name,p.version_id ' . az_creative_public_card_sql()
        . ($owner !== null ? ' AND d.owner_id=?' : '') . " ORDER BY p.published_at DESC,p.card_id DESC LIMIT 13 OFFSET $offset");
    $query->execute($owner === null ? [] : [$owner]);
    $rows = $query->fetchAll();
    return ['cards' => array_map('az_creative_card_summary', array_slice($rows, 0, 12)), 'hasMore' => count($rows) > 12];
}

function az_creative_product_card_id(string $productId): string
{
    $db = az_db();
    if (!az_creative_schema_ready($db)) return '';
    $query = $db->prepare('SELECT card_id FROM creative_card_products WHERE product_id=?');
    $query->execute([$productId]);
    return (string)$query->fetchColumn();
}

function az_creative_link_product(string $productId, mixed $input): void
{
    $cardId = az_text($input, 900, 'Published card');
    if ($cardId !== '' && az_print_product_edition($productId)) {
        throw new AzHttpError(409, 'Submit a print edition from My Cards to update this listing.', 'print_edition_required');
    }
    if ($cardId !== '' && !az_valid_id($cardId)) {
        $url = parse_url($cardId);
        if (!$url || basename($url['path'] ?? '') !== 'creator-card.php') {
            throw new AzHttpError(400, 'Choose a published card or paste its share link.', 'invalid_product_card');
        }
        parse_str($url['query'] ?? '', $parameters);
        $cardId = az_creative_project_id($parameters['id'] ?? null);
    }
    if ($cardId === az_creative_product_card_id($productId)) return;
    $db = az_creative_db();
    if ($cardId !== '') {
        $card = az_creative_card($cardId, null);
        if ($card['post_id'] !== null) throw new AzHttpError(400, 'Choose a publicly published card.', 'invalid_product_card');
        $query = $db->prepare('SELECT product_id FROM creative_card_products WHERE card_id=? AND product_id<>?');
        $query->execute([$cardId, $productId]);
        if ($query->fetchColumn()) throw new AzHttpError(409, 'This card already has a shop product.', 'card_product_exists');
    }
    $db->prepare('DELETE FROM creative_card_products WHERE product_id=?')->execute([$productId]);
    if ($cardId !== '') $db->prepare('INSERT INTO creative_card_products(product_id,card_id) VALUES(?,?)')->execute([$productId, $cardId]);
}

function az_creative_product_cards(array $productIds): array
{
    if (!$productIds) return [];
    $db = az_db();
    if (az_schema_version($db) < 69) return [];
    $marks = implode(',', array_fill(0, count($productIds), '?'));
    try {
        $query = $db->prepare('SELECT p.card_id,p.name,p.version_id,l.product_id '
            . az_creative_public_card_sql(true) . " AND l.product_id IN ($marks)");
        $query->execute($productIds);
        $cards = [];
        foreach ($query->fetchAll() as $row) $cards[$row['product_id']] = az_creative_card_summary($row);
        return az_digital_product_cards($productIds) + az_print_product_cards($productIds) + $cards;
    } catch (PDOException $exception) {
        az_log_exception($exception);
        return [];
    }
}

function az_creative_club_has_card(string $postId, PDO $db): bool
{
    if ($postId === '' || !az_creative_schema_ready($db)) return false;
    $query = $db->prepare('SELECT 1 FROM creative_card_publications WHERE post_id=?');
    $query->execute([$postId]);
    return (bool)$query->fetchColumn();
}

function az_creative_club_card(string $postId, array $viewer): ?array
{
    $db = az_db();
    if (!az_creative_schema_ready($db)) return null;
    $query = $db->prepare('SELECT card_id,name,version_id FROM creative_card_publications WHERE post_id=?');
    $query->execute([$postId]);
    $row = $query->fetch();
    if (!$row) return null;
    try {
        az_creative_card($row['card_id'], $viewer);
        return az_creative_card_summary($row);
    } catch (AzHttpError $error) {
        if ($error->status !== 404) throw $error;
        return null;
    }
}
