<?php
declare(strict_types=1);

function az_upgrade_creative_post_cards_schema(PDO $db): void
{
    if (az_schema_version($db) < 71 || az_post_cards_ready($db)) return;
    az_prepare_storage();
    $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Post card upgrade unavailable.');
    try {
        if (az_post_cards_ready($db)) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creative_post_cards (
            id CHAR(32) PRIMARY KEY, news_id CHAR(32) UNIQUE, club_id CHAR(32) UNIQUE,
            card_id CHAR(32) NOT NULL, card_revision INTEGER NOT NULL, owner_id $uid NOT NULL,
            name VARCHAR(160) NOT NULL, print_size VARCHAR(6) NOT NULL,
            front_asset CHAR(32) NOT NULL, left_asset CHAR(32) NOT NULL, right_asset CHAR(32) NOT NULL, back_asset CHAR(32) NOT NULL,
            FOREIGN KEY(news_id) REFERENCES news_posts(id) ON DELETE CASCADE,
            FOREIGN KEY(club_id) REFERENCES creator_club_posts(id) ON DELETE CASCADE,
            FOREIGN KEY(front_asset) REFERENCES creative_assets(id) ON DELETE RESTRICT,
            FOREIGN KEY(left_asset) REFERENCES creative_assets(id) ON DELETE RESTRICT,
            FOREIGN KEY(right_asset) REFERENCES creative_assets(id) ON DELETE RESTRICT,
            FOREIGN KEY(back_asset) REFERENCES creative_assets(id) ON DELETE RESTRICT)$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=72 WHERE id=1 AND version=71');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_post_cards_ready(PDO $db): bool
{
    return az_schema_version($db) >= 72 && az_creative_tables_ready($db, ['creative_post_cards']);
}

function az_post_card_column(string $origin): string
{
    return match ($origin) { 'news' => 'news_id', 'club' => 'club_id' };
}

function az_post_card_attachment(PDO $db, string $origin, string $id): ?array
{
    if ($id === '' || !az_post_cards_ready($db)) return null;
    $column = az_post_card_column($origin);
    $query = $db->prepare("SELECT * FROM creative_post_cards WHERE $column=?");
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

/** A post holds its own copy of the four saved faces, with access set by the post. */
function az_post_card_select(PDO $db, ?array $old, array $input, int $owner): ?array
{
    if (!array_key_exists('card_id', $input)) return $old;
    $id = az_text($input['card_id'], 32, 'Card');
    if ($id === '') return null;
    if (!az_post_cards_ready($db)) throw new AzHttpError(503, 'Card attachments are temporarily unavailable.', 'card_attachment_unavailable');
    $revision = az_integer($input['card_revision'] ?? 0, 1, PHP_INT_MAX, 'Card revision');
    if ($old && $old['card_id'] === $id && (int)$old['card_revision'] === $revision) return $old;
    $project = az_creative_project(az_creative_project_id($id), $owner);
    if ($project['kind'] !== 'card' || (int)$project['revision'] !== $revision) {
        throw new AzHttpError(409, 'Choose the latest saved version of this card.', 'revision_conflict');
    }
    $payload = json_decode($project['payload'], true, 64, JSON_THROW_ON_ERROR);
    $snapshot = az_creative_card_snapshot($payload, az_creative_project_assets($payload, $owner));
    $attachment = ['id' => az_id(), 'card_id' => $id, 'card_revision' => $revision,
        'owner_id' => $owner, 'name' => $project['name'], 'print_size' => $snapshot['size']];
    foreach ($snapshot['faces'] as $face => $asset) $attachment[$face . '_asset'] = $asset;
    return $attachment;
}

function az_post_card_save(PDO $db, string $origin, string $id, ?array $old, ?array $card): void
{
    if (($old['id'] ?? null) === ($card['id'] ?? null)) return;
    $column = az_post_card_column($origin);
    if ($old) $db->prepare("DELETE FROM creative_post_cards WHERE $column=?")->execute([$id]);
    if ($card) {
        $db->prepare("INSERT INTO creative_post_cards(id,$column,card_id,card_revision,owner_id,name,print_size,
            front_asset,left_asset,right_asset,back_asset) VALUES(?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$card['id'], $id, $card['card_id'], $card['card_revision'], $card['owner_id'], $card['name'],
                $card['print_size'], $card['front_asset'], $card['left_asset'], $card['right_asset'], $card['back_asset']]);
    }
}

function az_post_card_view(string $origin, string $id, ?array $viewer, bool $preview): array
{
    if (!$viewer || ($viewer['status'] ?? '') !== 'active') throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    if ($origin === 'news') {
        $post = az_news_read($id, $viewer, $preview);
        if ($post['kind'] !== 'card') throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    } else {
        az_creator_club_post_row($id, $viewer);
    }
    $card = az_post_card_attachment(az_db(), $origin, $id);
    if (!$card) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    return $card;
}
