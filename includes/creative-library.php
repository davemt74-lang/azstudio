<?php
declare(strict_types=1);

/** Additive, repairable library tables. Existing studios and the shop remain usable
 * if the hosting account cannot create the new tables yet. */
const AZ_CREATIVE_LIBRARY_TABLES = [
    'creative_collections', 'creative_collection_members', 'creative_gallery_profiles',
    'creative_gallery_groups', 'creative_gallery_group_cards', 'creative_digital_greetings',
];
const AZ_CREATIVE_GALLERY_THEMES = [
    'violet'=>'#6339b6', 'rose'=>'#922e60', 'teal'=>'#16665c', 'midnight'=>'#304676', 'amber'=>'#805713',
];

function az_creative_library_ready(PDO $db): bool
{
    return az_creative_tables_ready($db, AZ_CREATIVE_LIBRARY_TABLES);
}

function az_creative_gallery_ready(PDO $db): bool
{
    return az_creative_tables_ready($db,['creative_gallery_profiles','creative_gallery_groups','creative_gallery_group_cards']);
}

function az_creative_library_db(): PDO
{
    $db = az_creative_db();
    if (az_creative_library_ready($db)) return $db;
    $lock = null;
    try {
        az_prepare_storage();
        $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Creative library upgrade unavailable.');
        if (az_creative_library_ready($db)) return $db;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $owner = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $text = $mysql ? 'LONGTEXT' : 'TEXT';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creative_collections (
            id CHAR(32) PRIMARY KEY, owner_id $owner NOT NULL, kind VARCHAR(12) NOT NULL,
            name VARCHAR(160) NOT NULL, name_key CHAR(64) NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            UNIQUE(owner_id,kind,name_key), FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_collection_members (
            project_id CHAR(32) PRIMARY KEY, collection_id CHAR(32) NOT NULL,
            FOREIGN KEY(project_id) REFERENCES creative_projects(id) ON DELETE CASCADE,
            FOREIGN KEY(collection_id) REFERENCES creative_collections(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gallery_profiles (
            owner_id $owner PRIMARY KEY, enabled INTEGER NOT NULL DEFAULT 0, display_name VARCHAR(80) NOT NULL,
            bio $text NOT NULL, theme VARCHAR(16) NOT NULL, cover_card_id CHAR(32) NULL, revision INTEGER NOT NULL DEFAULT 1,
            FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(cover_card_id) REFERENCES creative_card_publications(card_id) ON DELETE SET NULL)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gallery_groups (
            id CHAR(32) PRIMARY KEY, owner_id $owner NOT NULL, name VARCHAR(80) NOT NULL,
            name_key CHAR(64) NOT NULL, description $text NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            UNIQUE(owner_id,name_key), FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gallery_group_cards (
            group_id CHAR(32) NOT NULL, card_id CHAR(32) NOT NULL, PRIMARY KEY(group_id,card_id),
            FOREIGN KEY(group_id) REFERENCES creative_gallery_groups(id) ON DELETE CASCADE,
            FOREIGN KEY(card_id) REFERENCES creative_card_publications(card_id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_digital_greetings (
            id CHAR(32) PRIMARY KEY, owner_id $owner NOT NULL, card_id CHAR(32) NOT NULL,
            recipient VARCHAR(80) NOT NULL, sender VARCHAR(80) NOT NULL, message $text NOT NULL,
            animation VARCHAR(8) NOT NULL, revision INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(owner_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(card_id) REFERENCES creative_card_publications(card_id) ON DELETE CASCADE)$suffix");
        if (!$mysql) {
            $db->exec('CREATE INDEX IF NOT EXISTS creative_collection_members_folder ON creative_collection_members(collection_id)');
            $db->exec('CREATE INDEX IF NOT EXISTS creative_group_cards_card ON creative_gallery_group_cards(card_id)');
            $db->exec('CREATE INDEX IF NOT EXISTS creative_greetings_owner ON creative_digital_greetings(owner_id,created_at)');
            $db->exec('CREATE INDEX IF NOT EXISTS creative_greetings_card ON creative_digital_greetings(card_id)');
            $db->commit();
        }
        if (!az_creative_library_ready($db)) throw new RuntimeException('Creative library tables missing.');
        return $db;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        az_log_exception($error);
        throw new AzHttpError(503, 'The new library tools are temporarily unavailable. Your saved projects are unchanged.', 'creative_library_pending');
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function az_creative_library_text(mixed $value, int $limit, string $label, bool $required = false): string
{
    $value = az_text($value, $limit * 4, $label);
    if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit || ($required && $value === '')) {
        throw new AzHttpError(400, "Enter $label (up to $limit characters).", 'creative_library_input');
    }
    return $value;
}

function az_creative_library_owner_lock(PDO $db, int $owner): void
{
    $db->prepare('UPDATE users SET status=status WHERE id=?')->execute([$owner]);
}

function az_creative_template_create(int $owner, array $body): array
{
    $source = az_creative_project(az_creative_project_id($body['sourceId'] ?? null), $owner);
    if ($source['kind'] !== 'card' || (int)$source['revision'] !== az_integer($body['sourceRevision'] ?? 0, 1, PHP_INT_MAX, 'Card revision')) {
        throw new AzHttpError(409, 'Reopen the latest saved card to create a template.', 'revision_conflict');
    }
    return az_creative_save([
        'id'=>az_creative_project_id($body['id'] ?? null), 'name'=>az_creative_library_text($body['name'] ?? '',160,'a template name',true),
        'kind'=>'template', 'revision'=>0, 'data'=>json_decode($source['payload'],true,64,JSON_THROW_ON_ERROR),
    ], $owner);
}

function az_creative_template_rename(int $owner, array $body): array
{
    $id = az_creative_project_id($body['id'] ?? null);
    $revision = az_integer($body['revision'] ?? 0, 1, PHP_INT_MAX, 'Template revision');
    $name = az_creative_library_text($body['name'] ?? '',160,'a template name',true);
    $db = az_creative_db();
    $q = $db->prepare("UPDATE creative_projects SET name=?,revision=revision+1,updated_at=? WHERE id=? AND owner_id=? AND kind='template' AND revision=?");
    $q->execute([$name,az_now(),$id,$owner,$revision]);
    if ($q->rowCount() !== 1) throw new AzHttpError(409, 'This template changed or was removed. Refresh Templates.', 'revision_conflict');
    return ['id'=>$id,'name'=>$name,'revision'=>$revision+1];
}

function az_creative_collections(PDO $db, int $owner, string $kind): array
{
    $query = $db->prepare('SELECT id,name,revision FROM creative_collections WHERE owner_id=? AND kind=? ORDER BY name,id');
    $query->execute([$owner,$kind]);
    return array_map(static fn($row)=>['id'=>$row['id'],'name'=>$row['name'],'revision'=>(int)$row['revision']],$query->fetchAll());
}

function az_creative_collection(PDO $db, int $owner, string $kind, string $id): array
{
    $query = $db->prepare('SELECT * FROM creative_collections WHERE id=? AND owner_id=? AND kind=?');
    $query->execute([az_creative_project_id($id),$owner,$kind]);
    if (!$row = $query->fetch()) throw new AzHttpError(404, 'This collection is unavailable.', 'creative_collection_missing');
    return $row;
}

function az_creative_collection_save(int $owner, array $body): array
{
    $db = az_creative_library_db();
    $kind = az_enum($body['kind'] ?? '',['photo','card'],'Collection type');
    $id = az_text($body['id'] ?? '',32,'Collection');
    $name = az_creative_library_text($body['name'] ?? '',160,'a collection name',true);
    $key = hash('sha256',mb_strtolower($name,'UTF-8'));
    $revision = az_integer($body['revision'] ?? 0,0,PHP_INT_MAX,'Collection revision');
    return az_creator_club_write($db,function() use($db,$owner,$kind,$id,$name,$key,$revision): array {
        az_creative_library_owner_lock($db,$owner);
        if ($id !== '') {
            $current = az_creative_collection($db,$owner,$kind,$id);
            if ((int)$current['revision'] !== $revision) throw new AzHttpError(409,'This collection changed. Refresh the library.','revision_conflict');
        } elseif ($revision !== 0) throw new AzHttpError(400,'Choose a collection.','creative_library_input');
        $q = $db->prepare('SELECT id FROM creative_collections WHERE owner_id=? AND kind=? AND name_key=?');
        $q->execute([$owner,$kind,$key]);
        $duplicate = $q->fetchColumn();
        if ($duplicate && $duplicate !== $id) throw new AzHttpError(409,'A collection with that name already exists.','creative_collection_duplicate');
        if ($id !== '') {
            $db->prepare('UPDATE creative_collections SET name=?,name_key=?,revision=revision+1 WHERE id=?')->execute([$name,$key,$id]);
        } else {
            $q = $db->prepare('SELECT COUNT(*) FROM creative_collections WHERE owner_id=? AND kind=?');
            $q->execute([$owner,$kind]);
            if ((int)$q->fetchColumn() >= 200) throw new AzHttpError(400,'Use up to 200 collections of each type.','creative_collection_limit');
            $id = az_id();
            $db->prepare('INSERT INTO creative_collections(id,owner_id,kind,name,name_key) VALUES(?,?,?,?,?)')->execute([$id,$owner,$kind,$name,$key]);
        }
        return ['id'=>$id,'name'=>$name,'revision'=>$revision+1];
    });
}

function az_creative_collection_delete(int $owner, array $body): array
{
    $db = az_creative_library_db();
    $kind = az_enum($body['kind'] ?? '',['photo','card'],'Collection type');
    $id = az_creative_project_id($body['id'] ?? null);
    $revision = az_integer($body['revision'] ?? 0,1,PHP_INT_MAX,'Collection revision');
    return az_creator_club_write($db,function() use($db,$owner,$kind,$id,$revision): array {
        az_creative_library_owner_lock($db,$owner);
        $row = az_creative_collection($db,$owner,$kind,$id);
        if ((int)$row['revision'] !== $revision) throw new AzHttpError(409,'This collection changed. Refresh the library.','revision_conflict');
        // Deleting a folder only removes its memberships, not any saved projects.
        $db->prepare('DELETE FROM creative_collections WHERE id=?')->execute([$id]);
        return ['deleted'=>true];
    });
}

function az_creative_collection_move(int $owner, array $body): array
{
    $db = az_creative_library_db();
    $kind = az_enum($body['kind'] ?? '',['photo','card'],'Collection type');
    $id = az_creative_project_id($body['projectId'] ?? null);
    $target = az_text($body['collectionId'] ?? '',32,'Collection');
    $expected = az_text($body['previousCollectionId'] ?? '',32,'Previous collection');
    return az_creator_club_write($db,function() use($db,$owner,$kind,$id,$target,$expected): array {
        az_creative_library_owner_lock($db,$owner);
        $project = az_creative_project($id,$owner);
        if ($project['kind'] !== $kind) throw new AzHttpError(400,'Choose a collection of the same project type.','creative_library_input');
        if ($target !== '') az_creative_collection($db,$owner,$kind,$target);
        $q = $db->prepare('SELECT collection_id FROM creative_collection_members WHERE project_id=?');
        $q->execute([$id]);
        $prior = $q->fetchColumn() ?: '';
        if ($prior === $target) return ['collectionId'=>$target];
        if ($prior !== $expected) throw new AzHttpError(409,'This item moved on another device. Refresh the library.','revision_conflict');
        $db->prepare('DELETE FROM creative_collection_members WHERE project_id=?')->execute([$id]);
        if ($target !== '') $db->prepare('INSERT INTO creative_collection_members(project_id,collection_id) VALUES(?,?)')->execute([$id,$target]);
        return ['collectionId'=>$target];
    });
}

function az_creative_library_projects(int $owner, string $kind, int $page, string $collection): array
{
    $db = az_creative_library_db();
    $where = 'd.owner_id=? AND d.kind=?';
    $values = [$owner,$kind];
    if ($collection === 'unfiled') $where .= ' AND m.project_id IS NULL';
    elseif ($collection !== 'all') {
        az_creative_collection($db,$owner,$kind,$collection);
        $where .= ' AND m.collection_id=?';
        $values[] = $collection;
    }
    $offset = ($page-1)*24;
    $query = $db->prepare("SELECT d.id,d.name,d.kind,d.revision,d.updated_at,d.preview_asset,d.print_size,d.width,d.height,
        p.version_id,p.draft_revision,p.password_hash,p.post_id,m.collection_id
        FROM creative_projects d LEFT JOIN creative_card_publications p ON p.card_id=d.id
        LEFT JOIN creative_collection_members m ON m.project_id=d.id
        WHERE $where ORDER BY d.updated_at DESC,d.id DESC LIMIT 25 OFFSET $offset");
    $query->execute($values);
    $rows = $query->fetchAll();
    return ['items'=>array_map(static fn($row)=>az_creative_project_summary($row)+['collectionId'=>$row['collection_id']??''],array_slice($rows,0,24)),
        'hasMore'=>count($rows)>24,'collections'=>az_creative_collections($db,$owner,$kind),'selected'=>$collection];
}

/** Current public releases only. No Club attachments or private projects enter these choices. */
function az_creative_gallery_cards(PDO $db, int $owner): array
{
    $q = $db->prepare('SELECT p.card_id,p.name,p.version_id,d.print_size ' . az_creative_public_card_sql() .
        ' AND d.owner_id=? ORDER BY p.published_at DESC,p.card_id DESC');
    $q->execute([$owner]);
    return array_map(static fn($row)=>az_creative_card_summary($row)+['size'=>$row['print_size']],$q->fetchAll());
}

function az_creative_require_public_release(PDO $db, int $owner, string $cardId): void
{
    $query = $db->prepare('SELECT 1 ' . az_creative_public_card_sql() . ' AND d.owner_id=? AND p.card_id=?');
    $query->execute([$owner,az_creative_project_id($cardId)]);
    if (!$query->fetchColumn()) throw new AzHttpError(404,'Choose one of your publicly published cards.','creative_public_card_required');
}

function az_creative_gallery_profile(PDO $db, int $owner): array
{
    $q = $db->prepare('SELECT * FROM creative_gallery_profiles WHERE owner_id=?');
    $q->execute([$owner]);
    $row = $q->fetch() ?: ['enabled'=>0,'display_name'=>'','bio'=>'','theme'=>'rose','cover_card_id'=>null,'revision'=>0];
    return ['enabled'=>(bool)$row['enabled'],'displayName'=>$row['display_name'],'bio'=>$row['bio'],
        'theme'=>array_key_exists($row['theme'],AZ_CREATIVE_GALLERY_THEMES)?$row['theme']:'rose',
        'cover'=>$row['cover_card_id']??'','revision'=>(int)$row['revision']];
}

function az_creative_gallery_groups(PDO $db, int $owner, ?string $url = null): array
{
    $q = $db->prepare('SELECT id,name,description,revision FROM creative_gallery_groups WHERE owner_id=? ORDER BY name,id');
    $q->execute([$owner]); $groups = $q->fetchAll();
    $members = $db->prepare('SELECT m.group_id,m.card_id FROM creative_gallery_group_cards m
        JOIN creative_gallery_groups g ON g.id=m.group_id
        JOIN creative_card_publications p ON p.card_id=m.card_id
        JOIN creative_projects d ON d.id=p.card_id
        WHERE g.owner_id=? AND d.owner_id=g.owner_id AND p.post_id IS NULL ORDER BY m.card_id');
    $members->execute([$owner]); $ids = [];
    foreach ($members->fetchAll() as $row) $ids[$row['group_id']][]=$row['card_id'];
    return array_map(static fn($group)=>[
        'id'=>$group['id'],'name'=>$group['name'],'description'=>$group['description'],'revision'=>(int)$group['revision'],
        'cards'=>$ids[$group['id']]??[],'url'=>$url ? $url.'&collection='.$group['id'] : null,
    ],$groups);
}

function az_creative_gallery_state(int $owner): array
{
    $db = az_creative_library_db();
    $profile = az_creative_gallery_profile($db,$owner);
    $url = $profile['enabled'] ? az_url('card-gallery.php?user='.$owner) : null;
    return $profile+['url'=>$url,'profileVisibility'=>az_social_row($owner)['visibility'],
        'cards'=>az_creative_gallery_cards($db,$owner),'collections'=>az_creative_gallery_groups($db,$owner,$url)];
}

function az_creative_gallery_save(int $owner, array $body): array
{
    $db = az_creative_library_db();
    $revision = az_integer($body['revision']??0,0,PHP_INT_MAX,'Gallery revision');
    $enabled = az_bool($body['enabled']??false,'Gallery visibility');
    $name = az_creative_library_text($body['displayName']??'',80,'a gallery name',$enabled);
    $bio = az_creative_library_text($body['bio']??'',400,'a gallery description');
    $theme = az_enum($body['theme']??'',array_keys(AZ_CREATIVE_GALLERY_THEMES),'Gallery theme');
    $cover = az_text($body['cover']??'',32,'Gallery cover');
    az_creator_club_write($db,function() use($db,$owner,$revision,$enabled,$name,$bio,$theme,$cover): void {
        az_creative_library_owner_lock($db,$owner);
        $current = az_creative_gallery_profile($db,$owner);
        if ($current['revision'] !== $revision) throw new AzHttpError(409,'The gallery changed. Reload its settings.','revision_conflict');
        if ($cover !== '') az_creative_require_public_release($db,$owner,$cover);
        $args = [(int)$enabled,$name,$bio,$theme,$cover?:null,$owner];
        if (!$revision) $db->prepare('INSERT INTO creative_gallery_profiles(enabled,display_name,bio,theme,cover_card_id,owner_id) VALUES(?,?,?,?,?,?)')->execute($args);
        else $db->prepare('UPDATE creative_gallery_profiles SET enabled=?,display_name=?,bio=?,theme=?,cover_card_id=?,revision=revision+1 WHERE owner_id=?')->execute($args);
    });
    return az_creative_gallery_state($owner);
}

function az_creative_gallery_group_save(int $owner, array $body): array
{
    $db = az_creative_library_db();
    $id = az_text($body['id']??'',32,'Gallery collection');
    $revision = az_integer($body['revision']??0,0,PHP_INT_MAX,'Collection revision');
    $name = az_creative_library_text($body['name']??'',80,'a collection name',true);
    $description = az_creative_library_text($body['description']??'',240,'a collection description');
    $key = hash('sha256',mb_strtolower($name,'UTF-8'));
    $cards = $body['cards']??null;
    if (!is_array($cards)||count($cards)>100) throw new AzHttpError(400,'Choose up to 100 published cards.','creative_library_input');
    $cards = array_values(array_unique(array_map('az_creative_project_id',$cards)));
    az_creator_club_write($db,function() use($db,$owner,$id,$revision,$name,$description,$key,$cards): void {
        az_creative_library_owner_lock($db,$owner);
        if ($id !== '') {
            $q = $db->prepare('SELECT revision FROM creative_gallery_groups WHERE owner_id=? AND id=?');
            $q->execute([$owner,az_creative_project_id($id)]);
            $prior = $q->fetchColumn();
            if ($prior === false) throw new AzHttpError(404,'Collection unavailable.','creative_collection_missing');
            if ((int)$prior !== $revision) throw new AzHttpError(409,'This collection changed. Refresh the gallery.','revision_conflict');
        } elseif ($revision !== 0) throw new AzHttpError(400,'Choose a collection.','creative_library_input');
        $q=$db->prepare('SELECT id FROM creative_gallery_groups WHERE owner_id=? AND name_key=?');$q->execute([$owner,$key]);
        if (($duplicate=$q->fetchColumn()) && $duplicate !== $id) throw new AzHttpError(409,'A collection with that name already exists.','creative_collection_duplicate');
        $available=array_column(az_creative_gallery_cards($db,$owner),'id');
        if (array_diff($cards,$available)) throw new AzHttpError(404,'Choose your own publicly published cards.','creative_public_card_required');
        if (!$id) {
            $q=$db->prepare('SELECT COUNT(*) FROM creative_gallery_groups WHERE owner_id=?');$q->execute([$owner]);
            if ((int)$q->fetchColumn()>=50) throw new AzHttpError(400,'Use up to 50 public collections.','creative_collection_limit');
            $id=az_id();
            $db->prepare('INSERT INTO creative_gallery_groups(id,owner_id,name,name_key,description) VALUES(?,?,?,?,?)')->execute([$id,$owner,$name,$key,$description]);
        } else {
            $db->prepare('UPDATE creative_gallery_groups SET name=?,name_key=?,description=?,revision=revision+1 WHERE id=?')->execute([$name,$key,$description,$id]);
        }
        $db->prepare('DELETE FROM creative_gallery_group_cards WHERE group_id=?')->execute([$id]);
        $q=$db->prepare('INSERT INTO creative_gallery_group_cards(group_id,card_id) VALUES(?,?)');
        foreach ($cards as $card) $q->execute([$id,$card]);
    });
    return az_creative_gallery_state($owner);
}

function az_creative_gallery_group_delete(int $owner, array $body): array
{
    $db=az_creative_library_db();
    $id=az_creative_project_id($body['id']??null);$revision=az_integer($body['revision']??0,1,PHP_INT_MAX,'Collection revision');
    $q=$db->prepare('DELETE FROM creative_gallery_groups WHERE owner_id=? AND id=? AND revision=?');
    $q->execute([$owner,$id,$revision]);
    if ($q->rowCount()!==1) throw new AzHttpError(409,'This collection changed or was removed. Refresh the gallery.','revision_conflict');
    return az_creative_gallery_state($owner);
}

function az_creative_public_gallery(int $owner, ?array $viewer, string $collection, int $page): array
{
    $db=az_creative_db();
    $author=az_account_user($owner);
    if (!az_creative_gallery_ready($db) || !$author || !az_creative_can_author($author)
        || !az_social_visible(az_social_row($owner),$viewer,$author)) {
        throw new AzHttpError(404,'Gallery unavailable.','creative_missing');
    }
    $profile=az_creative_gallery_profile($db,$owner);
    if (!$profile['enabled']) throw new AzHttpError(404,'Gallery unavailable.','creative_missing');
    $url=az_url('card-gallery.php?user='.$owner);
    $groups=az_creative_gallery_groups($db,$owner,$url);
    $chosen=null;
    if ($collection!=='') {
        foreach ($groups as $group) if ($group['id']===$collection) $chosen=$group;
        if (!$chosen) throw new AzHttpError(404,'Collection unavailable.','creative_missing');
    }
    $offset=($page-1)*12;
    $where=' AND d.owner_id=?'; $params=[$owner];
    if ($chosen) {
        $where.=' AND EXISTS(SELECT 1 FROM creative_gallery_group_cards m WHERE m.group_id=? AND m.card_id=p.card_id)';
        $params[]=$collection;
    }
    $q=$db->prepare('SELECT p.card_id,p.name,p.version_id '.az_creative_public_card_sql().$where." ORDER BY p.published_at DESC,p.card_id DESC LIMIT 13 OFFSET $offset");
    $q->execute($params);$rows=$q->fetchAll();
    $cover=null;
    if ($profile['cover']!=='') {
        $q=$db->prepare('SELECT p.card_id,p.name,p.version_id '.az_creative_public_card_sql().' AND d.owner_id=? AND p.card_id=?');
        $q->execute([$owner,$profile['cover']]); if ($row=$q->fetch()) $cover=az_creative_card_summary($row);
    }
    return $profile+['url'=>$url,'coverCard'=>$cover,'collections'=>$groups,'selected'=>$chosen,
        'cards'=>array_map('az_creative_card_summary',array_slice($rows,0,12)),'hasMore'=>count($rows)>12];
}

function az_creative_greeting_summary(array $row): array
{
    return ['id'=>$row['id'],'card'=>$row['card_id'],'recipient'=>$row['recipient'],'sender'=>$row['sender'],
        'message'=>$row['message'],'animation'=>$row['animation'],'revision'=>(int)$row['revision'],
        'createdAt'=>$row['created_at'],'updatedAt'=>$row['updated_at'],'url'=>az_url('digital-card.php?id='.$row['id'])];
}

function az_creative_greetings(int $owner, int $page): array
{
    $db=az_creative_library_db();$offset=($page-1)*24;
    $q=$db->prepare("SELECT g.* FROM creative_digital_greetings g JOIN creative_card_publications p ON p.card_id=g.card_id
        JOIN creative_projects d ON d.id=p.card_id AND d.owner_id=g.owner_id
        WHERE g.owner_id=? AND p.post_id IS NULL ORDER BY g.created_at DESC,g.id DESC LIMIT 25 OFFSET $offset");
    $q->execute([$owner]);$rows=$q->fetchAll();
    return ['greetings'=>array_map('az_creative_greeting_summary',array_slice($rows,0,24)),
        'cards'=>az_creative_gallery_cards($db,$owner),'hasMore'=>count($rows)>24];
}

function az_creative_greeting_save(int $owner, array $body): array
{
    $db=az_creative_library_db();
    $id=az_text($body['id']??'',32,'Digital card');
    $revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Digital card revision');
    $card=az_creative_project_id($body['card']??null);
    $recipient=az_creative_library_text($body['recipient']??'',80,'a recipient name');
    $sender=az_creative_library_text($body['sender']??'',80,'a sender name');
    $message=az_creative_library_text($body['message']??'',2000,'a personal message');
    $animation=az_enum($body['animation']??'', ['tap','auto'],'Opening animation');
    return az_creator_club_write($db,function() use($db,$owner,$id,$revision,$card,$recipient,$sender,$message,$animation): array {
        az_creative_library_owner_lock($db,$owner);
        az_creative_require_public_release($db,$owner,$card);
        $now=az_now();$args=[$card,$recipient,$sender,$message,$animation,$now];
        if (!$id) {
            if ($revision) throw new AzHttpError(400,'Choose a digital card.','creative_library_input');
            $id=az_id();
            $db->prepare('INSERT INTO creative_digital_greetings(card_id,recipient,sender,message,animation,updated_at,id,owner_id,created_at) VALUES(?,?,?,?,?,?,?,?,?)')
                ->execute([...$args,$id,$owner,$now]);
        } else {
            $q=$db->prepare('UPDATE creative_digital_greetings SET card_id=?,recipient=?,sender=?,message=?,animation=?,updated_at=?,revision=revision+1 WHERE id=? AND owner_id=? AND revision=?');
            $q->execute([...$args,az_creative_project_id($id),$owner,$revision]);
            if ($q->rowCount()!==1) throw new AzHttpError(409,'This digital card changed or was revoked. Refresh the list.','revision_conflict');
        }
        $q=$db->prepare('SELECT * FROM creative_digital_greetings WHERE id=? AND owner_id=?');$q->execute([$id,$owner]);
        return az_creative_greeting_summary($q->fetch());
    });
}

function az_creative_greeting_revoke(int $owner, array $body): array
{
    $db=az_creative_library_db();$id=az_creative_project_id($body['id']??null);
    $db->prepare('DELETE FROM creative_digital_greetings WHERE id=? AND owner_id=?')->execute([$id,$owner]);
    return ['revoked'=>true];
}

function az_creative_digital_public(string $id, ?array $viewer): array
{
    $db=az_creative_db();
    if (!az_creative_tables_ready($db,['creative_digital_greetings'])) throw new AzHttpError(404,'Digital card unavailable.','creative_missing');
    $q=$db->prepare('SELECT g.* FROM creative_digital_greetings g JOIN creative_card_publications p ON p.card_id=g.card_id
        JOIN creative_projects d ON d.id=p.card_id AND d.owner_id=g.owner_id WHERE g.id=? AND p.post_id IS NULL');
    $q->execute([az_creative_project_id($id)]);$greeting=$q->fetch();
    if (!$greeting) throw new AzHttpError(404,'Digital card unavailable.','creative_missing');
    $card=az_creative_card($greeting['card_id'],$viewer);
    if ($card['post_id']!==null || (int)$card['owner_id']!==(int)$greeting['owner_id']) {
        throw new AzHttpError(404,'Digital card unavailable.','creative_missing');
    }
    return ['greeting'=>$greeting,'card'=>$card];
}

/** A public release converted into a Club attachment must not leave a shareable
 * greeting or gallery membership that could return on a later publication. */
function az_creative_library_restrict(PDO $db, string $cardId): void
{
    if (az_creative_tables_ready($db,['creative_gallery_groups','creative_gallery_group_cards'])) {
        $db->prepare('UPDATE creative_gallery_groups SET revision=revision+1 WHERE id IN
            (SELECT group_id FROM creative_gallery_group_cards WHERE card_id=?)')->execute([$cardId]);
    }
    foreach (['creative_digital_greetings'=>'card_id','creative_gallery_group_cards'=>'card_id'] as $table=>$field) {
        if (az_creative_tables_ready($db,[$table])) $db->prepare("DELETE FROM $table WHERE $field=?")->execute([$cardId]);
    }
    if (az_creative_tables_ready($db,['creative_gallery_profiles'])) {
        $db->prepare('UPDATE creative_gallery_profiles SET cover_card_id=NULL,revision=revision+1 WHERE cover_card_id=?')->execute([$cardId]);
    }
}
