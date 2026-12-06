<?php
declare(strict_types=1);

const AZ_CREATIVE_STUDIO_TABLES = [
    'creative_assets', 'creative_projects', 'creative_card_publications',
    'creative_asset_refs', 'creative_card_products',
];

function az_creative_schema_ready(PDO $db, int $minimumVersion = 69): bool
{
    if (az_schema_version($db) < $minimumVersion) return false;
    $tables = $minimumVersion >= 70
        ? array_merge(AZ_CREATIVE_STUDIO_TABLES, AZ_CREATIVE_PRINT_TABLES)
        : AZ_CREATIVE_STUDIO_TABLES;
    if ($minimumVersion >= 71) $tables[] = 'creative_print_jobs';
    if (!az_creative_tables_ready($db, $tables)) return false;
    if ($minimumVersion < 71) return true;
    try {
        $db->query('SELECT e.print_method,p.print_state,p.print_updated_at,p.print_updated_by
            FROM creative_print_editions e CROSS JOIN creative_print_orders p WHERE 1=0');
        return true;
    } catch (PDOException $exception) {
        az_log_exception($exception);
        return false;
    }
}

function az_creative_tables_ready(PDO $db, array $tables): bool
{
    $marks = implode(',', array_fill(0, count($tables), '?'));
    $catalog = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
        ? "information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' AND table_name"
        : "sqlite_master WHERE type='table' AND name";
    try {
        $query = $db->prepare("SELECT COUNT(*) FROM $catalog IN ($marks)");
        $query->execute($tables);
        return (int)$query->fetchColumn() === count($tables);
    } catch (PDOException $exception) {
        az_log_exception($exception);
        return false;
    }
}

function az_upgrade_creative_studio_schema(PDO $db): void
{
    if (az_schema_version($db) < 68 || az_creative_schema_ready($db)) return;
    az_prepare_storage();
    $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Creative Studio upgrade unavailable.');
    try {
        if (az_creative_schema_ready($db)) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $owner = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();

        $db->exec("CREATE TABLE IF NOT EXISTS creative_assets (
            id CHAR(32) PRIMARY KEY, owner_id $owner NOT NULL, checksum CHAR(64) NOT NULL,
            mime VARCHAR(32) NOT NULL, byte_count BIGINT NOT NULL, received BIGINT NOT NULL DEFAULT 0,
            ready INTEGER NOT NULL DEFAULT 0, updated_at VARCHAR(32) NOT NULL,
            UNIQUE(owner_id, checksum), FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_projects (
            id CHAR(32) PRIMARY KEY, owner_id $owner NOT NULL, kind VARCHAR(12) NOT NULL,
            name VARCHAR(160) NOT NULL, payload $text NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            preview_asset CHAR(32) NOT NULL, print_size VARCHAR(6) NOT NULL DEFAULT '', width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(preview_asset) REFERENCES creative_assets(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_card_publications (
            card_id CHAR(32) PRIMARY KEY, post_id CHAR(32) NULL UNIQUE,
            name VARCHAR(160) NOT NULL, snapshot $text NOT NULL, password_hash VARCHAR(255) NULL,
            draft_revision INTEGER NOT NULL, version_id CHAR(32) NOT NULL, published_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(card_id) REFERENCES creative_projects(id) ON DELETE CASCADE,
            FOREIGN KEY(post_id) REFERENCES creator_club_posts(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_asset_refs (
            project_id CHAR(32) NOT NULL, asset_id CHAR(32) NOT NULL, purpose VARCHAR(12) NOT NULL,
            PRIMARY KEY(project_id, asset_id, purpose),
            FOREIGN KEY(project_id) REFERENCES creative_projects(id) ON DELETE CASCADE,
            FOREIGN KEY(asset_id) REFERENCES creative_assets(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_card_products (
            product_id CHAR(32) PRIMARY KEY, card_id CHAR(32) NOT NULL UNIQUE,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id) ON DELETE CASCADE,
            FOREIGN KEY(card_id) REFERENCES creative_projects(id) ON DELETE CASCADE)$suffix");
        if ($mysql) $db->beginTransaction();
        else {
            $db->exec('CREATE INDEX IF NOT EXISTS creative_projects_owner ON creative_projects(owner_id,kind,updated_at)');
            $db->exec('CREATE INDEX IF NOT EXISTS creative_asset_refs_media ON creative_asset_refs(asset_id)');
        }
        $db->exec('UPDATE studio_schema SET version=69 WHERE id=1 AND version=68');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_creative_can_author(array $user): bool
{
    return ($user['status'] ?? '') === 'active' && (bool)array_intersect(
        ['model', 'professional', 'editor', 'admin'], $user['roles'] ?? []
    );
}

function az_creative_db(int $minimumVersion = 69): PDO
{
    $db = az_db();
    if (!az_creative_schema_ready($db, $minimumVersion)) {
        $feature = match ($minimumVersion) {
            71 => 'Print Jobs',
            70 => 'Print listings',
            default => 'Photo Editor and Card Builder',
        };
        throw new AzHttpError(503, "$feature are temporarily unavailable. Please try again later.", 'creative_upgrade_pending');
    }
    return $db;
}

function az_creative_require_author(): array
{
    $user = az_require_auth(true);
    if (!az_creative_can_author($user)) throw new AzHttpError(403, 'Creator access is required.', 'role_required');
    az_creative_db();
    return $user;
}

function az_creative_project_id(mixed $id): string
{
    if (!is_string($id) || !az_valid_id($id)) throw new AzHttpError(404, 'Creative project unavailable.', 'creative_missing');
    return $id;
}

function az_creative_asset_path(string $id): string
{
    return az_media_path(['storage_name' => $id . '.bin']);
}

function az_creative_asset(string $id, int $owner, bool $ready = true): array
{
    $query = az_db()->prepare('SELECT * FROM creative_assets WHERE id=? AND owner_id=?' . ($ready ? ' AND ready=1' : ''));
    $query->execute([az_creative_project_id($id), $owner]);
    $asset = $query->fetch();
    if (!$asset) throw new AzHttpError(404, 'Creative media unavailable.', 'creative_media_missing');
    return $asset;
}

function az_creative_upload_data(array $asset): array
{
    return ['id' => $asset['id'], 'offset' => (int)$asset['received'], 'ready' => (bool)$asset['ready']];
}

function az_creative_collect_media(int $owner): void
{
    $db = az_db();
    $age = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
    $printRefs = az_creative_tables_ready($db, ['creative_print_asset_refs'])
        ? ' AND NOT EXISTS(SELECT 1 FROM creative_print_asset_refs r WHERE r.asset_id=a.id)' : '';
    $jobRefs = az_creative_tables_ready($db, ['creative_print_jobs'])
        ? ' AND NOT EXISTS(SELECT 1 FROM creative_print_jobs j WHERE j.outside_asset=a.id)
            AND NOT EXISTS(SELECT 1 FROM creative_print_jobs j WHERE j.inside_asset=a.id)' : '';
    $postRefs = az_creative_tables_ready($db, ['creative_post_cards'])
        ? ' AND NOT EXISTS(SELECT 1 FROM creative_post_cards c WHERE a.id IN (c.front_asset,c.left_asset,c.right_asset,c.back_asset))' : '';
    $digitalRefs = az_creative_tables_ready($db, ['creative_digital_assets'])
        ? ' AND NOT EXISTS(SELECT 1 FROM creative_digital_assets r WHERE r.asset_id=a.id)' : '';
    // A partially unavailable optional schema must not collect paid artwork.
    if (!az_digital_ready($db) && (az_creative_tables_ready($db,['creative_digital_editions'])
        || (az_schema_version($db)>=73 && $db->query("SELECT 1 FROM commerce_products WHERE checkout_mode='digital_card' LIMIT 1")->fetchColumn()))) return;
    $query = $db->prepare('SELECT a.id FROM creative_assets a WHERE owner_id=? AND updated_at<?
        AND NOT EXISTS(SELECT 1 FROM creative_asset_refs r WHERE r.asset_id=a.id)
        AND NOT EXISTS(SELECT 1 FROM creative_projects p WHERE p.preview_asset=a.id)' . $printRefs . $jobRefs . $postRefs . $digitalRefs . ' LIMIT 50');
    $query->execute([$owner, $age]);
    $remove = $db->prepare('DELETE FROM creative_assets WHERE id=? AND owner_id=?');
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $remove->execute([$id, $owner]);
        if ($remove->rowCount() === 1) @unlink(az_creative_asset_path($id));
    }
}

function az_creative_begin_upload(array $body, int $owner): array
{
    $checksum = az_text($body['checksum'] ?? '', 64, 'Asset identity');
    if (!preg_match('/\A[a-f0-9]{64}\z/D', $checksum)) throw new AzHttpError(400, 'Invalid media checksum.', 'invalid_checksum');
    $mime = az_enum($body['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'], 'Media type');
    $size = az_integer($body['size'] ?? 0, 1, str_starts_with($mime, 'video/') ? 16777216 : 201326592, 'Media bytes');
    $db = az_db();
    $query = $db->prepare('SELECT * FROM creative_assets WHERE owner_id=? AND checksum=?');
    $query->execute([$owner, $checksum]);
    if ($asset = $query->fetch()) {
        if ($mime !== $asset['mime'] || $size !== (int)$asset['byte_count']) {
            throw new AzHttpError(409, 'The saved media does not match this file.', 'asset_conflict');
        }
        if (!$asset['ready'] || is_file(az_creative_asset_path($asset['id']))) {
            $db->prepare('UPDATE creative_assets SET updated_at=? WHERE id=?')->execute([az_now(), $asset['id']]);
            return az_creative_upload_data($asset);
        }
        $db->prepare('UPDATE creative_assets SET received=0,ready=0,updated_at=? WHERE id=?')->execute([az_now(), $asset['id']]);
        return ['id' => $asset['id'], 'offset' => 0, 'ready' => false];
    }

    az_creative_collect_media($owner);
    $query = $db->prepare('SELECT COALESCE(SUM(byte_count),0) FROM creative_assets WHERE owner_id=?');
    $query->execute([$owner]);
    $limit = (int)(az_config()['limits']['max_personal_media_bytes'] ?? 5368709120);
    if ($size + (int)$query->fetchColumn() > $limit) throw new AzHttpError(409, 'Creative Studio storage is full.', 'creative_quota');
    $id = az_id();
    $db->prepare('INSERT INTO creative_assets(id,owner_id,checksum,mime,byte_count,updated_at) VALUES(?,?,?,?,?,?)')
        ->execute([$id, $owner, $checksum, $mime, $size, az_now()]);
    return ['id' => $id, 'offset' => 0, 'ready' => false];
}

function az_creative_validate_media(string $path, array $asset): void
{
    if (hash_file('sha256', $path) !== $asset['checksum']) throw new AzHttpError(409, 'The upload was incomplete. Please retry.', 'checksum_mismatch');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if ($mime !== $asset['mime']) throw new AzHttpError(415, 'Use a JPEG, PNG, WebP, MP4, or WebM file.', 'invalid_creative_media');
    if (str_starts_with($mime, 'image/')) {
        $image = @getimagesize($path);
        if (!$image || $image[0] * $image[1] > 32000000) throw new AzHttpError(413, 'Choose an image up to 32 megapixels.', 'image_too_large');
    }
}

function az_creative_upload_chunk(string $id, int $offset, string $temporary, int $owner): array
{
    $db = az_db();
    $asset = az_creative_asset($id, $owner, false);
    $received = (int)$asset['received'];
    if ($asset['ready'] || $offset < $received) return az_creative_upload_data($asset);
    $bytes = filesize($temporary);
    $next = $received + (int)$bytes;
    if ($offset !== $received || !$bytes || $bytes > az_limits()['chunkBytes'] || $next > (int)$asset['byte_count']) {
        throw new AzHttpError(409, 'Reload the upload position and try again.', 'chunk_position');
    }
    az_prepare_storage();
    $path = az_creative_asset_path($id);
    $source = fopen($temporary, 'rb');
    $target = fopen($path, 'c+b');
    if (!$source || !$target) {
        if ($source) fclose($source);
        if ($target) fclose($target);
        throw new AzHttpError(507, 'Creative media storage is unavailable.', 'storage_unavailable');
    }
    @chmod($path, 0640);
    try {
        if ((int)fstat($target)['size'] < $received) {
            ftruncate($target, 0);
            $db->prepare('UPDATE creative_assets SET received=0 WHERE id=?')->execute([$id]);
            throw new AzHttpError(409, 'Resume the upload from the start.', 'chunk_position');
        }
        if (!ftruncate($target, $received) || fseek($target, $received) !== 0
            || stream_copy_to_stream($source, $target) !== $bytes || !fflush($target)) {
            throw new AzHttpError(507, 'Unable to save this part of the upload.', 'storage_unavailable');
        }
    } finally {
        fclose($source);
        fclose($target);
    }
    $ready = $next === (int)$asset['byte_count'];
    if ($ready) {
        try {
            az_creative_validate_media($path, $asset);
        } catch (AzHttpError $error) {
            @unlink($path);
            $db->prepare('UPDATE creative_assets SET received=0,updated_at=? WHERE id=?')->execute([az_now(), $id]);
            throw $error;
        }
    }
    $db->prepare('UPDATE creative_assets SET received=?,ready=?,updated_at=? WHERE id=?')->execute([$next, (int)$ready, az_now(), $id]);
    return ['id' => $id, 'offset' => $next, 'ready' => $ready];
}

/** Blob references are issued by the server and resolved within the creator's account. */
function az_creative_asset_ids(array $data): array
{
    if (array_key_exists('$asset', $data)) {
        if (count($data) !== 1) throw new AzHttpError(400, 'Invalid media reference.', 'invalid_reference');
        return [az_creative_project_id($data['$asset'])];
    }
    $ids = [];
    foreach ($data as $value) {
        if (is_array($value)) array_push($ids, ...az_creative_asset_ids($value));
    }
    return array_values(array_unique($ids));
}

function az_creative_project_assets(array $data, int $owner): array
{
    $ids = az_creative_asset_ids($data);
    if (count($ids) > 350) throw new AzHttpError(400, 'Use up to 350 media assets per project.', 'asset_limit');
    if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $query = az_db()->prepare("SELECT id,mime FROM creative_assets WHERE owner_id=? AND ready=1 AND id IN ($marks)");
    $query->execute([$owner, ...$ids]);
    $assets = array_column($query->fetchAll(), null, 'id');
    if (count($assets) !== count($ids)) throw new AzHttpError(404, 'Creative media unavailable.', 'creative_media_missing');
    return $assets;
}

function az_creative_project(string $id, int $owner): array
{
    $query = az_db()->prepare('SELECT * FROM creative_projects WHERE id=? AND owner_id=?');
    $query->execute([az_creative_project_id($id), $owner]);
    $project = $query->fetch();
    if (!$project) throw new AzHttpError(404, 'Creative project unavailable.', 'creative_missing');
    return $project;
}

function az_creative_project_summary(array $row): array
{
    $publication = !empty($row['version_id']) ? [
        'url' => az_url('creator-card.php?id=' . $row['id']),
        'publishedEdit' => (int)$row['draft_revision'], 'protectedVideos' => $row['password_hash'] !== null,
        'clubPostId' => $row['post_id'],
    ] : null;
    return [
        'id' => $row['id'], 'name' => $row['name'], 'kind' => $row['kind'], 'revision' => (int)$row['revision'],
        'width' => (int)$row['width'], 'height' => (int)$row['height'],
        'updated' => strtotime($row['updated_at']) * 1000,
        'previewUrl' => az_url('creative-media.php?id=' . $row['preview_asset']),
        'publication' => $publication, 'printSize' => $row['print_size'] ?? '',
        'shopListing' => $row['kind'] === 'card' ? az_print_card_listing($row['id']) : null,
    ];
}

function az_creative_project_list(int $owner, string $kind, int $page): array
{
    $offset = ($page - 1) * 24;
    $query = az_db()->prepare("SELECT d.id,d.name,d.kind,d.revision,d.updated_at,d.preview_asset,d.print_size,d.width,d.height,
        p.version_id,p.draft_revision,p.password_hash,p.post_id
        FROM creative_projects d LEFT JOIN creative_card_publications p ON p.card_id=d.id
        WHERE d.owner_id=? AND d.kind=? ORDER BY d.updated_at DESC,d.id DESC LIMIT 25 OFFSET $offset");
    $query->execute([$owner, $kind]);
    $rows = $query->fetchAll();
    return ['items' => array_map('az_creative_project_summary', array_slice($rows, 0, 24)), 'hasMore' => count($rows) > 24];
}

function az_creative_replace_refs(string $project, string $purpose, array $assets): void
{
    $db = az_db();
    $db->prepare('DELETE FROM creative_asset_refs WHERE project_id=? AND purpose=?')->execute([$project, $purpose]);
    $query = $db->prepare('INSERT INTO creative_asset_refs(project_id,asset_id,purpose) VALUES(?,?,?)');
    foreach ($assets as $asset) $query->execute([$project, $asset, $purpose]);
}

function az_creative_save(array $body, int $owner): array
{
    $id = az_creative_project_id($body['id'] ?? null);
    $kind = az_enum($body['kind'] ?? '', ['photo', 'card', 'template'], 'Project type');
    $revision = az_integer($body['revision'] ?? 0, 0, PHP_INT_MAX, 'Project revision');
    $name = az_text($body['name'] ?? '', 640, 'Project name');
    $data = $body['data'] ?? null;
    if ($data instanceof stdClass) $data = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
    if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 160 || !is_array($data)) {
        throw new AzHttpError(400, 'Enter a name and save a valid project.', 'invalid_project');
    }
    $assets = az_creative_project_assets($data, $owner);
    $ids = array_keys($assets);
    $size = '';
    $width = $height = 0;
    if ($kind === 'photo') {
        $preview = az_creative_project_id($data['preview']['$asset'] ?? null);
        $image = az_creative_project_id($data['image']['$asset'] ?? null);
        $width = az_integer($data['width'] ?? 0, 1, 32000000, 'Photo width');
        $height = az_integer($data['height'] ?? 0, 1, 32000000, 'Photo height');
        if ($width * $height > 32000000 || !is_array($data['layers'] ?? null)) {
            throw new AzHttpError(400, 'Choose a valid layer project.', 'invalid_project');
        }
        $images = [$preview, $image];
        foreach ($data['layers'] as $layer) $images[] = az_creative_project_id($layer['image']['$asset'] ?? null);
        foreach ($images as $assetId) {
            if (!str_starts_with($assets[$assetId]['mime'] ?? '', 'image/')) throw new AzHttpError(400, 'Photo layers must be images.', 'invalid_project');
        }
    } else {
        $snapshot = az_creative_card_snapshot($data, $assets);
        $size = $snapshot['size'];
        $preview = $snapshot['faces'][$snapshot['defaultView'] === 'open' ? 'left' : 'front'];
    }
    $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $folder = az_text($body['collectionId'] ?? '', 32, 'Collection');
    if ($folder !== '' && ($revision !== 0 || $kind === 'template')) throw new AzHttpError(400, 'Choose a collection when creating a new project.', 'creative_library_input');
    $db = $folder !== '' ? az_creative_library_db() : az_db();
    return az_creator_club_write($db, function () use ($db, $id, $owner, $kind, $name, $encoded, $preview, $size, $ids, $revision, $width, $height, $folder): array {
        if ($folder !== '') az_creative_library_owner_lock($db, $owner);
        $query = $db->prepare('SELECT owner_id,kind,revision,name,payload FROM creative_projects WHERE id=?');
        $query->execute([$id]);
        $existing = $query->fetch();
        $now = az_now();
        if (!$existing && $revision === 0) {
            $db->prepare('INSERT INTO creative_projects(id,owner_id,kind,name,payload,preview_asset,print_size,width,height,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $owner, $kind, $name, $encoded, $preview, $size, $width, $height, $now]);
            if ($folder !== '') {
                az_creative_collection($db, $owner, $kind, $folder);
                $db->prepare('INSERT INTO creative_collection_members(project_id,collection_id) VALUES(?,?)')->execute([$id,$folder]);
            }
        } elseif ($existing && (int)$existing['owner_id'] === $owner && $existing['kind'] === $kind) {
            if ($existing['name'] === $name && $existing['payload'] === $encoded) {
                return ['id' => $id, 'revision' => (int)$existing['revision']];
            }
            $query = $db->prepare('UPDATE creative_projects SET name=?,payload=?,preview_asset=?,print_size=?,width=?,height=?,updated_at=?,revision=revision+1 WHERE id=? AND owner_id=? AND revision=?');
            $query->execute([$name, $encoded, $preview, $size, $width, $height, $now, $id, $owner, $revision]);
            if ($query->rowCount() !== 1) throw new AzHttpError(409, 'This project changed. Reopen it before editing.', 'revision_conflict');
        } else {
            throw new AzHttpError(409, 'This project changed. Reopen it before editing.', 'revision_conflict');
        }
        az_creative_replace_refs($id, 'draft', $ids);
        return ['id' => $id, 'revision' => $revision + 1];
    });
}
