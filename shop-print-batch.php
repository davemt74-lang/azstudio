<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
require_once __DIR__ . '/includes/creative-print-batches.php';
require_once __DIR__ . '/includes/creative-print-batch-pdf.php';

$actor = az_require_roles(['model', 'professional', 'editor', 'admin']);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
$route = 'shop-print-batch.php';
$batch = null;
$plan = null;
$error = '';
$jobWarning = '';
$history = [];
$states = ['printing' => 'Printing', 'printed' => 'Printed', 'released' => 'Released'];
try {
    $db = az_print_batches_db();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf();
        $action = az_enum($_POST['action'] ?? '', ['preview', 'start', 'printed', 'released'], 'Batch action');
        if ($action === 'printed' || $action === 'released') {
            $id = az_creative_project_id($_POST['id'] ?? null);
            az_print_batch_finish($db, $actor, $id, $action);
            az_redirect($route . '?id=' . $id);
        }
        $selected = az_print_batch_selection($_POST['jobs'] ?? null);
        $paper = az_enum($_POST['paper'] ?? '', array_keys(AZ_PRINT_BATCH_PAPERS), 'Paper size');
        $limit = az_integer($_POST['limit'] ?? 4, 1, 4, 'Maximum per sheet');
        $id = az_creative_project_id($_POST['id'] ?? az_id());
        if ($action === 'start') {
            az_print_batch_start($db, $actor, $id, $selected, $paper, $limit);
            az_redirect($route . '?id=' . $id);
        }
        $plan = az_print_batch_preview($db, $actor, $selected, $paper, $limit);
        $sheetNumber = az_integer($_POST['sheet'] ?? 1, 1, $plan['sheets'], 'Sheet number');
    } elseif (isset($_GET['id'])) {
        $id = az_creative_project_id($_GET['id']);
        $batch = az_print_batch_get($db, $actor, $id);
        $plan = $batch['plan'];
        $sheetNumber = az_integer($_GET['sheet'] ?? 1, 1, $plan['sheets'], 'Sheet number');
        if (isset($_GET['download']) || isset($_GET['reprint'])) {
            $filename = 'Card-Batch-' . substr($id, 0, 8);
            $reprintKey = isset($_GET['reprint']) ? array_key_first(az_print_batch_selection([$_GET['reprint']])) : null;
            $printPlan = $plan;
            if ($reprintKey !== null) {
                $job = az_print_batch_reprint_job($db, $actor, $batch, $reprintKey);
                $printPlan = az_print_batch_plan([$job], $plan['paper'], $plan['limit']);
                $filename = 'Card-Reprint-' . substr($job['id'], 0, 8);
            } else {
                if ($batch['state'] !== 'printing') throw new AzHttpError(409, 'This print batch has already finished.', 'print_batch_conflict');
                az_print_batch_require_jobs($db, $actor, $batch);
            }
            $pdf = az_print_batch_pdf($printPlan);
            try {
                if ($reprintKey === null) {
                    $current = az_print_batch_get($db, $actor, $id);
                    if ($current['state'] !== 'printing') throw new AzHttpError(409, 'This print batch has already finished.', 'print_batch_conflict');
                    az_print_batch_require_jobs($db, $actor, $current);
                } else {
                    az_print_batch_reprint_job($db, $actor, $batch, $reprintKey);
                }
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="' . $filename . '.pdf"');
                header('Content-Length: ' . fstat($pdf)['size']);
                fpassthru($pdf);
            } finally {
                fclose($pdf);
            }
            exit;
        }
        if ($batch['state'] === 'printing') {
            try {
                az_print_batch_require_jobs($db, $actor, $batch);
            } catch (AzHttpError $exception) {
                $jobWarning = 'A job is no longer available. Release this batch to return the remaining jobs to the queue.';
            }
        }
    } else {
        $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
        $history = az_print_batch_history($db, $actor, $page);
    }
} catch (AzHttpError $exception) {
    $error = $exception->getMessage();
    http_response_code($exception->status);
} catch (Throwable $exception) {
    az_log_exception($exception);
    $error = 'The print batch could not be opened. Please try again.';
    http_response_code(503);
}

az_shop_page_start('Print batches', $actor, 'shop-print-batches', true);
?>
<link rel="stylesheet" href="<?= az_h(az_url('assets/print-batches.css')) ?>">
<nav class="azh-store-nav" aria-label="Print batch views">
    <a href="shop-print-jobs.php?view=queue">Print queue</a>
    <a href="shop-print-batch.php">Print batches</a>
</nav>
<?php if ($error): ?>
    <h1>Print batches</h1>
    <p class="azh-store-error" role="alert"><?= az_h($error) ?></p>
<?php elseif (!$plan): ?>
    <h1>Print batches</h1>
    <?php if (!$history): ?><p>No print batches yet. Select queued jobs to prepare a batch.</p><?php endif; ?>
    <?php foreach (array_slice($history, 0, 24) as $entry):
        $summary = json_decode($entry['plan_json'], true, 16, JSON_THROW_ON_ERROR);
    ?>
        <article class="azh-store-panel">
            <h2><a href="<?= az_h($route . '?id=' . $entry['id']) ?>">Batch <?= az_h(substr($entry['id'], 0, 8)) ?></a></h2>
            <p><?= az_h($states[$entry['state']]) ?> · <?= az_h(AZ_PRINT_METHODS[$entry['print_method']]) ?> ·
                <?= (int)$summary['copies'] ?> cards · <?= (int)$summary['sheets'] ?> sheets · <?= az_h($summary['paperName']) ?></p>
        </article>
    <?php endforeach; ?>
    <nav class="azh-store-nav" aria-label="Print batch pages">
        <?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">Previous page</a><?php endif; ?>
        <?php if (count($history) > 24): ?><a href="?page=<?= $page + 1 ?>">Next page</a><?php endif; ?>
    </nav>
<?php else:
    $sheet = az_print_batch_sheet($plan, $sheetNumber);
    $ranges = az_print_batch_sheet_ranges($plan);
    $batchUrl = $route . '?id=' . $id;
    $selection = $batch ? [] : array_keys($selected);
?>
    <h1><?= $batch ? 'Print batch ' . az_h(substr($id, 0, 8)) : 'Preview print batch' ?></h1>
    <p><?= count($plan['jobs']) ?> jobs · <?= (int)$plan['copies'] ?> cards · <?= (int)$plan['sheets'] ?> sheets ·
        <?= az_h($plan['paperName']) ?><?php if ($batch): ?> · <strong><?= az_h($states[$batch['state']]) ?></strong><?php endif; ?></p>
    <?php if ($jobWarning): ?><p class="azh-store-error" role="alert"><?= az_h($jobWarning) ?></p><?php endif; ?>
    <p>Print at actual size (100%) with duplex set to flip on the short edge. Set printer copies to 1. The PDF includes each job’s full quantity.</p>
    <div class="azh-store-panel">
        <h2>Sheet <?= $sheetNumber ?> of <?= (int)$plan['sheets'] ?></h2>
        <?php if ($plan['sheets'] > 1): ?>
            <form class="azh-print-batch-controls" method="<?= $batch ? 'get' : 'post' ?>" action="<?= $route ?>">
                <input type="hidden" name="id" value="<?= az_h($id) ?>">
                <?php if (!$batch): ?>
                    <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
                    <input type="hidden" name="action" value="preview">
                    <input type="hidden" name="paper" value="<?= az_h($plan['paper']) ?>">
                    <input type="hidden" name="limit" value="<?= (int)$plan['limit'] ?>">
                    <?php foreach ($selection as $key): ?><input type="hidden" name="jobs[]" value="<?= az_h($key) ?>"><?php endforeach; ?>
                <?php endif; ?>
                <label>Sheet number <input type="number" name="sheet" min="1" max="<?= (int)$plan['sheets'] ?>" value="<?= $sheetNumber ?>" required></label>
                <button class="azh-store-button" type="submit">Show sheet</button>
            </form>
        <?php endif; ?>
        <div class="azh-print-sheet-preview">
            <?php foreach (['Outside', 'Inside'] as $side): ?>
                <figure>
                    <figcaption><?= $side ?></figcaption>
                    <div class="azh-print-sheet" style="--paper-ratio:<?= az_print_pdf_number($plan['width']) ?>/<?= az_print_pdf_number($plan['height']) ?>">
                        <?php foreach ($sheet['placements'] as $placement):
                            if ($side === 'Inside') $placement = az_print_batch_inside($placement, $plan['width']);
                            $job = $plan['jobs'][$placement['job']];
                            $position = sprintf('--left:%.4F%%;--top:%.4F%%;--width:%.4F%%;--height:%.4F%%',
                                100 * $placement['x'] / $plan['width'], 100 * $placement['y'] / $plan['height'],
                                100 * $placement['w'] / $plan['width'], 100 * $placement['h'] / $plan['height']);
                        ?>
                            <div class="azh-print-sheet-slot" style="<?= az_h($position) ?>" title="<?= az_h($job['title']) ?>">
                                <strong><?= az_h($job['title']) ?></strong>
                                <span><?= az_h(substr($job['id'], 0, 8)) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </figure>
            <?php endforeach; ?>
        </div>
        <table class="azh-print-batch-jobs">
            <thead><tr><th scope="col">Job</th><th scope="col">Copies</th><th scope="col">Sheets</th><?php if (($batch['state'] ?? '') === 'printed'): ?><th scope="col">Reprint</th><?php endif; ?></tr></thead>
            <tbody>
                <?php foreach ($plan['jobs'] as $index => $job):
                    [$first, $last] = $ranges[$index];
                    $jobLabel = ($job['source'] === 'order' ? 'Order ' : 'Job ') . substr($job['id'], 0, 8);
                ?>
                    <tr>
                        <td><?= az_h($job['title']) ?><br><small><?= az_h($jobLabel) ?> · <?= az_h($job['size']) ?> in</small></td>
                        <td><?= (int)$job['quantity'] ?></td>
                        <td><?= $first ?><?= $first === $last ? '' : '–' . $last ?></td>
                        <?php if (($batch['state'] ?? '') === 'printed'): ?>
                            <td><a href="<?= az_h($batchUrl . '&reprint=' . rawurlencode($job['source'] . ':' . $job['id'])) ?>"
                                aria-label="<?= az_h('Reprint ' . $jobLabel) ?>">PDF</a></td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (!$batch || $batch['state'] === 'printing'): ?>
        <form class="azh-print-batch-controls" method="post" action="<?= $route ?>">
            <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= az_h($id) ?>">
            <?php if (!$batch): ?>
                <input type="hidden" name="paper" value="<?= az_h($plan['paper']) ?>">
                <input type="hidden" name="limit" value="<?= (int)$plan['limit'] ?>">
                <?php foreach ($selection as $key): ?><input type="hidden" name="jobs[]" value="<?= az_h($key) ?>"><?php endforeach; ?>
                <button class="azh-store-primary" name="action" value="start" type="submit">Start batch</button>
            <?php else: ?>
                <?php if (!$jobWarning): ?>
                    <a class="azh-store-primary" href="<?= az_h($batchUrl . '&download=1') ?>">Download batch PDF</a>
                    <button class="azh-store-button" name="action" value="printed" type="submit">Mark batch printed</button>
                <?php endif; ?>
                <button class="azh-store-button" name="action" value="released" type="submit">Release batch</button>
            <?php endif; ?>
        </form>
        <?php if ($batch && !$jobWarning): ?><p>Mark the batch printed after all sheets print successfully.</p><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
<?php az_shop_page_end(true); ?>
