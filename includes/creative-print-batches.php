<?php
declare(strict_types=1);

require_once __DIR__ . '/creative-print-batch-layout.php';

function az_print_batches_db(): PDO
{
    $db = az_creative_db(71);
    if (az_creative_tables_ready($db, ['creative_print_batches'])) return $db;
    az_prepare_storage();
    $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock) throw new RuntimeException('Print batches upgrade unavailable.');
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Print batches upgrade unavailable.');
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $json = $mysql ? 'LONGTEXT' : 'TEXT';
        $index = $mysql ? ', INDEX print_batches_printer (printer_id, created_at), INDEX print_batches_method (print_method, created_at)' : '';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_batches (
            id CHAR(32) PRIMARY KEY, printer_id $uid NOT NULL, print_method VARCHAR(16) NOT NULL,
            state VARCHAR(16) NOT NULL, request_hash CHAR(64) NOT NULL, plan_json $json NOT NULL,
            created_at VARCHAR(32) NOT NULL, finished_at VARCHAR(32) NULL, finished_by $uid NULL
            $index)$suffix");
        if (!$mysql) {
            $db->exec('CREATE INDEX IF NOT EXISTS print_batches_printer ON creative_print_batches(printer_id, created_at)');
            $db->exec('CREATE INDEX IF NOT EXISTS print_batches_method ON creative_print_batches(print_method, created_at)');
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $db;
}

function az_print_batch_selection(mixed $values): array
{
    if (!is_array($values) || !$values || count($values) > 24) {
        throw new AzHttpError(400, 'Select up to 24 jobs from the print queue.', 'print_selection');
    }
    $selected = [];
    foreach ($values as $value) {
        if (!is_string($value) || !preg_match('/\A(job|order):([a-f0-9]{32})\z/', $value, $parts)) {
            throw new AzHttpError(400, 'One of the selected print jobs is invalid.', 'print_selection');
        }
        $selected[$value] = ['source' => $parts[1], 'id' => $parts[2]];
    }
    // Consistent row order also keeps concurrent requests from claiming in opposite directions.
    ksort($selected);
    return $selected;
}

function az_print_batch_job(array $job, string $id): array
{
    $images = az_print_job_artwork($job);
    return ['id' => $id, 'source' => $job['source'], 'owner' => (int)$job['owner_id'],
        'title' => $job['title'], 'size' => az_enum($job['print_size'], ['4x6', '5x7'], 'Folded size'),
        'quantity' => (int)$job['quantity'], 'method' => $job['print_method'],
        'outside' => az_creative_project_id($images['outside'] ?? null),
        'inside' => az_creative_project_id($images['inside'] ?? null)];
}

function az_print_batch_preview(PDO $db, array $actor, array $selected, string $paper, int $limit): array
{
    $jobs = [];
    foreach ($selected as $identity) {
        $job = az_print_job_row($db, $identity['source'], $identity['id'], $actor);
        if (!az_print_job_can_print($job, $actor)) {
            throw new AzHttpError(403, 'Select jobs available to your printer.', 'print_access');
        }
        if ($job['print_state'] !== 'queued') {
            throw new AzHttpError(409, 'A selected job is no longer queued. Refresh Print Jobs.', 'print_job_changed');
        }
        $jobs[] = az_print_batch_job($job, $identity['id']);
    }
    if (count(array_unique(array_column($jobs, 'method'))) !== 1) {
        throw new AzHttpError(400, 'Use separate batches for Self print and AZHottie printing.', 'print_method_mismatch');
    }
    return az_print_batch_plan($jobs, $paper, $limit);
}

function az_print_batch_find(PDO $db, string $id): ?array
{
    $query = $db->prepare('SELECT * FROM creative_print_batches WHERE id=?');
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

function az_print_batch_get(PDO $db, array $actor, string $id): array
{
    $batch = az_print_batch_find($db, $id);
    if (!$batch || ($batch['print_method'] === 'azhottie' ? !az_has_role($actor, 'admin') : (int)$batch['printer_id'] !== (int)$actor['id'])) {
        throw new AzHttpError(404, 'Print batch unavailable.', 'print_batch_missing');
    }
    $batch['plan'] = json_decode($batch['plan_json'], true, 16, JSON_THROW_ON_ERROR);
    return $batch;
}

function az_print_batch_history(PDO $db, array $actor, int $page): array
{
    $where = "(print_method='self' AND printer_id=?)";
    if (az_has_role($actor, 'admin')) $where .= " OR print_method='azhottie'";
    $offset = ($page - 1) * 24;
    $query = $db->prepare("SELECT id,print_method,state,plan_json,created_at FROM creative_print_batches
        WHERE $where ORDER BY created_at DESC,id DESC LIMIT 25 OFFSET $offset");
    $query->execute([(int)$actor['id']]);
    return $query->fetchAll();
}

function az_print_batch_start(PDO $db, array $actor, string $id, array $selected, string $paper, int $limit): void
{
    $printer = (int)$actor['id'];
    $hash = hash('sha256', json_encode([array_keys($selected), $paper, $limit], JSON_THROW_ON_ERROR));
    az_creator_club_write($db, function () use ($db, $actor, $id, $selected, $paper, $limit, $printer, $hash): void {
        $existing = az_print_batch_find($db, $id);
        if ($existing) {
            if ((int)$existing['printer_id'] !== $printer || !hash_equals($existing['request_hash'], $hash)) {
                throw new AzHttpError(409, 'Open a new batch preview before changing the selection.', 'print_batch_conflict');
            }
            return;
        }
        $plan = az_print_batch_preview($db, $actor, $selected, $paper, $limit);
        $db->prepare("INSERT INTO creative_print_batches(id,printer_id,print_method,state,request_hash,plan_json,created_at)
            VALUES(?,?,?,'printing',?,?,?)")->execute([$id, $printer, $plan['jobs'][0]['method'], $hash,
                json_encode($plan, JSON_THROW_ON_ERROR), az_now()]);
        foreach ($plan['jobs'] as $job) {
            if (!az_print_job_set_state($db, $job['source'], $job['id'], 'batched', 'queued', $printer)) {
                throw new AzHttpError(409, 'A selected job changed. Refresh Print Jobs.', 'print_job_changed');
            }
        }
    });
}

function az_print_batch_require_jobs(PDO $db, array $actor, array $batch): void
{
    foreach ($batch['plan']['jobs'] as $saved) {
        az_print_batch_require_job($db, $actor, $saved, 'batched');
    }
}

function az_print_batch_require_job(PDO $db, array $actor, array $saved, string $state): void
{
    $job = az_print_job_row($db, $saved['source'], $saved['id'], $actor);
    if (!az_print_job_can_print($job, $actor) || $job['print_state'] !== $state || az_print_batch_job($job, $saved['id']) !== $saved) {
        throw new AzHttpError(409, 'A print job is no longer available for this action.', 'print_job_changed');
    }
}

function az_print_batch_reprint_job(PDO $db, array $actor, array $batch, string $key): array
{
    if ($batch['state'] !== 'printed') throw new AzHttpError(409, 'Confirm the print run before reprinting a job.', 'print_batch_conflict');
    foreach ($batch['plan']['jobs'] as $job) {
        if ($job['source'] . ':' . $job['id'] !== $key) continue;
        az_print_batch_require_job($db, $actor, $job, 'printed');
        return $job;
    }
    throw new AzHttpError(404, 'This job is not in the print batch.', 'print_job_missing');
}

function az_print_batch_finish(PDO $db, array $actor, string $id, string $state): void
{
    az_creator_club_write($db, function () use ($db, $actor, $id, $state): void {
        $batch = az_print_batch_get($db, $actor, $id);
        if ($batch['state'] === $state) return;
        $printer = (int)$actor['id'];
        $query = $db->prepare("UPDATE creative_print_batches SET state=?,finished_at=?,finished_by=? WHERE id=? AND state='printing'");
        $query->execute([$state, az_now(), $printer, $id]);
        if ($query->rowCount() !== 1) throw new AzHttpError(409, 'This print batch has already finished.', 'print_batch_conflict');
        $printed = $state === 'printed';
        if ($printed) az_print_batch_require_jobs($db, $actor, $batch);
        foreach ($batch['plan']['jobs'] as $job) {
            $changed = az_print_job_set_state($db, $job['source'], $job['id'], $printed ? 'printed' : 'queued', 'batched', $printer, $printed);
            if ($printed && !$changed) {
                throw new AzHttpError(409, 'A job changed before this batch could be confirmed.', 'print_job_changed');
            }
        }
    });
}
