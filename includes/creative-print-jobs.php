<?php
declare(strict_types=1);

const AZ_PRINT_METHODS = ['self' => 'Self print', 'azhottie' => 'AZHottie printing'];
const AZ_PRINT_PURPOSES = ['pre_sale' => 'Pre-sale batch', 'promotion' => 'Promotion or giveaway', 'test' => 'Test print'];
const AZ_PRINT_STATES = ['queued' => 'Queued', 'printing' => 'Printing', 'printed' => 'Printed',
    'batched' => 'In batch', 'cancelled' => 'Cancelled', 'previous' => 'Previous order'];

function az_upgrade_creative_print_jobs_schema(PDO $db): void
{
    if (az_creative_schema_ready($db, 71) || !az_creative_schema_ready($db, 70)) return;
    az_prepare_storage();
    $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Print Jobs upgrade unavailable.');
    try {
        if (az_creative_schema_ready($db, 71)) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $columns = [
            'creative_print_editions' => ['print_method' => "VARCHAR(16) NOT NULL DEFAULT 'azhottie'"],
            'creative_print_orders' => [
                'print_state' => "VARCHAR(16) NOT NULL DEFAULT 'previous'",
                'print_updated_at' => 'VARCHAR(32) NULL',
                'print_updated_by' => "$uid NULL",
            ],
        ];
        foreach ($columns as $table => $fields) {
            foreach ($fields as $column => $type) {
                if (!az_stripe_has_column($db, $table, $column)) $db->exec("ALTER TABLE $table ADD COLUMN $column $type");
            }
        }
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_jobs (
            id CHAR(32) PRIMARY KEY, owner_id $uid NOT NULL, card_id CHAR(32) NOT NULL, card_revision INTEGER NOT NULL,
            title VARCHAR(160) NOT NULL, print_size VARCHAR(6) NOT NULL, purpose VARCHAR(16) NOT NULL,
            quantity INTEGER NOT NULL, print_method VARCHAR(16) NOT NULL, print_state VARCHAR(16) NOT NULL,
            outside_asset CHAR(32) NOT NULL, inside_asset CHAR(32) NOT NULL, request_hash CHAR(64) NOT NULL,
            created_at VARCHAR(32) NOT NULL, print_updated_at VARCHAR(32) NULL, print_updated_by $uid NULL,
            FOREIGN KEY(outside_asset) REFERENCES creative_assets(id) ON DELETE RESTRICT,
            FOREIGN KEY(inside_asset) REFERENCES creative_assets(id) ON DELETE RESTRICT)$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=71 WHERE id=1 AND version=70');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_print_job_create(array $actor, array $body): array
{
    if (!az_creative_can_author($actor)) throw new AzHttpError(403, 'Creator access is required.', 'role_required');
    $db = az_creative_db(71);
    $owner = (int)$actor['id'];
    $id = az_creative_project_id($body['requestId'] ?? null);
    $cardId = az_creative_project_id($body['cardId'] ?? null);
    $revision = az_integer($body['revision'] ?? 0, 1, PHP_INT_MAX, 'Card revision');
    $purpose = az_enum($body['purpose'] ?? '', array_keys(AZ_PRINT_PURPOSES), 'Print purpose');
    $quantity = az_integer($body['quantity'] ?? 0, 1, 1000, 'Print quantity');
    $method = az_enum($body['printMethod'] ?? '', array_keys(AZ_PRINT_METHODS), 'Printer');
    $outside = az_creative_project_id($body['outside'] ?? null);
    $inside = az_creative_project_id($body['inside'] ?? null);
    $hash = hash('sha256', json_encode([$cardId, $revision, $purpose, $quantity, $method, $outside, $inside], JSON_THROW_ON_ERROR));
    return az_creator_club_write($db, function () use ($db, $owner, $id, $cardId, $revision, $purpose, $quantity, $method, $outside, $inside, $hash): array {
        $query = $db->prepare('SELECT owner_id,request_hash,print_state FROM creative_print_jobs WHERE id=?');
        $query->execute([$id]);
        if ($old = $query->fetch()) {
            if ((int)$old['owner_id'] !== $owner || !hash_equals($old['request_hash'], $hash)) {
                throw new AzHttpError(409, 'This request was already used. Open a new print job.', 'request_conflict');
            }
            return ['id' => $id, 'state' => $old['print_state']];
        }
        $card = az_creative_project($cardId, $owner);
        if ($card['kind'] !== 'card' || (int)$card['revision'] !== $revision) {
            throw new AzHttpError(409, 'Reopen the latest saved card before submitting it.', 'revision_conflict');
        }
        az_print_sheet_file(az_creative_asset($outside, $owner));
        az_print_sheet_file(az_creative_asset($inside, $owner));
        $db->prepare("INSERT INTO creative_print_jobs(id,owner_id,card_id,card_revision,title,print_size,purpose,
            quantity,print_method,print_state,outside_asset,inside_asset,request_hash,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,'queued',?,?,?,?)")
            ->execute([$id, $owner, $cardId, $revision, $card['name'], $card['print_size'], $purpose,
                $quantity, $method, $outside, $inside, $hash, az_now()]);
        return ['id' => $id, 'state' => 'queued'];
    });
}

function az_print_job_rows(PDO $db, array $actor, string $view, int $page): array
{
    $admin = az_has_role($actor, 'admin');
    $orderOwner = $admin ? '' : ' AND e.owner_id=?';
    $jobOwner = $admin ? '' : ' WHERE owner_id=?';
    $open = $view === 'queue' ? "WHERE j.print_state IN ('queued','printing','batched')
        AND (j.order_state IS NULL OR j.order_state IN ('paid','partially_refunded'))" : '';
    $offset = ($page - 1) * 24;
    $query = $db->prepare("SELECT j.*, u.name AS creator, updater.name AS updated_by FROM (
        SELECT p.order_id AS id, 'order' AS source, 'sale' AS purpose, e.owner_id,e.title,e.card_revision,e.print_size,
            o.quantity,e.print_method,p.print_state,COALESCE(o.paid_at,o.created_at) AS created_at,
            p.print_updated_at,p.print_updated_by,o.state AS order_state
        FROM creative_print_orders p JOIN commerce_orders o ON o.id=p.order_id
        JOIN creative_print_editions e ON e.id=p.edition_id
        WHERE o.state IN ('paid','partially_refunded','refunded','disputed','reversed')$orderOwner
        UNION ALL
        SELECT id,'job',purpose,owner_id,title,card_revision,print_size,quantity,print_method,print_state,
            created_at,print_updated_at,print_updated_by,NULL FROM creative_print_jobs$jobOwner
        ) j LEFT JOIN users u ON u.id=j.owner_id LEFT JOIN users updater ON updater.id=j.print_updated_by
        $open ORDER BY j.created_at DESC,j.id DESC,j.source LIMIT 25 OFFSET $offset");
    $query->execute($admin ? [] : [$actor['id'], $actor['id']]);
    return $query->fetchAll();
}

function az_print_job_row(PDO $db, string $source, string $id, array $actor): array
{
    $sql = $source === 'order'
        ? "SELECT e.*,p.*,o.quantity,o.state AS order_state FROM creative_print_orders p
            JOIN commerce_orders o ON o.id=p.order_id JOIN creative_print_editions e ON e.id=p.edition_id
            WHERE o.id=? AND o.state IN ('paid','partially_refunded','refunded','disputed','reversed')"
        : 'SELECT *,NULL AS order_state FROM creative_print_jobs WHERE id=?';
    $query = $db->prepare($sql);
    $query->execute([$id]);
    $job = $query->fetch();
    if (!$job || ((int)$job['owner_id'] !== (int)$actor['id'] && !az_has_role($actor, 'admin'))) {
        throw new AzHttpError(404, 'Print job unavailable.', 'print_job_missing');
    }
    return $job + ['source' => $source, 'print_method' => 'azhottie', 'print_state' => 'previous'];
}

function az_print_job_available(array $job): bool
{
    return $job['print_state'] !== 'cancelled' && in_array($job['order_state'], [null, 'paid', 'partially_refunded'], true);
}

function az_print_job_can_print(array $job, array $actor): bool
{
    if (!az_creative_can_author($actor) || !az_print_job_available($job)) return false;
    return $job['print_method'] === 'self' ? (int)$job['owner_id'] === (int)$actor['id'] : az_has_role($actor, 'admin');
}

function az_print_job_artwork(array $job): array
{
    return $job['source'] === 'order' ? json_decode($job['images'], true, 8, JSON_THROW_ON_ERROR)
        : ['outside' => $job['outside_asset'], 'inside' => $job['inside_asset']];
}

function az_print_job_actions(array $job, array $actor): array
{
    $canPrint = az_print_job_can_print($job, $actor);
    $actions = $canPrint ? match ($job['print_state']) {
        'queued', 'previous' => ['printing' => 'Start printing'],
        'printing' => ['printed' => 'Mark printed'],
        default => [],
    } : [];
    if ($job['source'] === 'job' && (($job['print_state'] === 'queued' && ($canPrint || (int)$job['owner_id'] === (int)$actor['id']))
        || ($job['print_state'] === 'printing' && $canPrint))) {
        $actions['cancelled'] = 'Cancel job';
    }
    return $actions;
}

function az_print_job_update(PDO $db, array $actor, array $body): void
{
    $source = az_enum($body['source'] ?? '', ['order', 'job'], 'Job source');
    $id = az_creative_project_id($body['id'] ?? null);
    $state = az_enum($body['state'] ?? '', ['printing', 'printed', 'cancelled'], 'Print status');
    $expected = az_enum($body['expected'] ?? '', array_keys(AZ_PRINT_STATES), 'Current print status');
    $job = az_print_job_row($db, $source, $id, $actor);
    if ($job['print_state'] !== $expected) throw new AzHttpError(409, 'This job changed. Review its current status.', 'print_job_changed');
    if (!isset(az_print_job_actions($job, $actor)[$state])) throw new AzHttpError(403, 'This print action is unavailable.', 'print_action_unavailable');
    if (!az_print_job_set_state($db, $source, $id, $state, $expected, (int)$actor['id'])) {
        throw new AzHttpError(409, 'This job changed. Review its current status.', 'print_job_changed');
    }
}

function az_print_job_set_state(PDO $db, string $source, string $id, string $state, string $expected, int $actor, bool $requirePayable = true): bool
{
    $sql = $source === 'order'
        ? 'UPDATE creative_print_orders SET print_state=?,print_updated_at=?,print_updated_by=? WHERE order_id=? AND print_state=?'
        : 'UPDATE creative_print_jobs SET print_state=?,print_updated_at=?,print_updated_by=? WHERE id=? AND print_state=?';
    if ($source === 'order' && $requirePayable) {
        $sql .= " AND EXISTS(SELECT 1 FROM commerce_orders o WHERE o.id=creative_print_orders.order_id AND o.state IN ('paid','partially_refunded'))";
    }
    $query = $db->prepare($sql);
    $query->execute([$state, az_now(), $actor, $id, $expected]);
    return $query->rowCount() === 1;
}
