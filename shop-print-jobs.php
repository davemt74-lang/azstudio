<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
require_once __DIR__ . '/includes/creative-print-batch-layout.php';
$actor = az_require_roles(['model', 'professional', 'editor', 'admin']);
$admin = az_has_role($actor, 'admin');
header('Cache-Control: private, no-store');
$view = ($_GET['view'] ?? '') === 'all' ? 'all' : 'queue';
$route = 'shop-print-jobs.php?view=' . $view;
$page = 1;
$error = '';
$rows = [];
try {
    $db = az_creative_db(71);
    $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf();
        az_print_job_update($db, $actor, $_POST);
        az_redirect($route . '&updated=1');
    }
} catch (AzHttpError $exception) {
    $error = $exception->getMessage();
    http_response_code($exception->status);
} catch (Throwable $exception) {
    az_log_exception($exception);
    $error = 'The print job could not be updated. Please try again.';
    http_response_code(503);
}
if (isset($db)) {
    try {
        $rows = az_print_job_rows($db, $actor, $view, $page);
    } catch (Throwable $exception) {
        az_log_exception($exception);
        $error = 'Print Jobs are temporarily unavailable. Please try again later.';
        http_response_code(503);
    }
}
az_shop_page_start('Print Jobs', $actor, 'shop-print-jobs', true);
?>
<h1>Print Jobs</h1>
<p>Track paid card orders, pre-sale batches, promotions, giveaways, and test prints.</p>
<?php if ($admin) az_shop_admin_navigation('shop-print-jobs.php'); ?>
<nav class="azh-store-nav" aria-label="Print job views">
    <a href="shop-print-jobs.php?view=queue"<?= $view === 'queue' ? ' aria-current="page"' : '' ?>>Print queue</a>
    <a href="shop-print-jobs.php?view=all"<?= $view === 'all' ? ' aria-current="page"' : '' ?>>All jobs</a>
    <a href="shop-print-batch.php">Print batches</a>
    <a href="creative-studio.php?tool=cards">My Cards</a>
</nav>
<details><summary>PDF print settings</summary><p>Print the two landscape US Letter pages at actual size (100%). For duplex printing, flip on the short edge. Set the copy count to the job quantity, then trim and fold at the guides.</p></details>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
<?php if (!$error && isset($_GET['updated'])): ?><p class="azh-store-success" role="status">Print status updated.</p><?php endif; ?>
<?php if (!$error && !$rows): ?><p><?= $view === 'queue' ? 'No jobs waiting to print.' : 'No print jobs yet.' ?></p><?php endif; ?>
<?php
$visible = array_slice($rows, 0, 24);
$hasSelection = $view === 'queue' && array_filter($visible,
    static fn(array $job): bool => $job['print_state'] === 'queued' && az_print_job_can_print($job, $actor));
?>
<?php if ($hasSelection): ?>
    <link rel="stylesheet" href="<?= az_h(az_url('assets/print-batches.css')) ?>">
    <form class="azh-store-panel azh-print-batch-controls" id="print-batch-selection" method="post" action="shop-print-batch.php">
        <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
        <input type="hidden" name="action" value="preview">
        <label>Paper size
            <select name="paper">
                <?php foreach (AZ_PRINT_BATCH_PAPERS as $key => [$label]): ?>
                    <option value="<?= az_h($key) ?>"><?= az_h($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Maximum per sheet
            <select name="limit">
                <?php for ($size = 1; $size <= 4; $size++): ?>
                    <option value="<?= $size ?>"<?= $size === 4 ? ' selected' : '' ?>><?= $size ?></option>
                <?php endfor; ?>
            </select>
        </label>
        <button class="azh-store-primary" type="submit">Preview batch</button>
    </form>
<?php endif; ?>
<?php foreach ($visible as $job):
    $purpose = $job['source'] === 'order' ? 'Paid card order' : AZ_PRINT_PURPOSES[$job['purpose']];
    $status = AZ_PRINT_STATES[$job['print_state']];
    $status = match ($job['order_state']) {
        'refunded' => 'Refunded · ' . $status,
        'disputed' => 'Payment disputed · ' . $status,
        'reversed' => 'Payment reversed · ' . $status,
        default => $status,
    };
    $timestamp = $job['print_updated_at'] ?? $job['created_at'];
    $time = (new DateTimeImmutable($timestamp))->setTimezone(new DateTimeZone('America/Phoenix'));
    $updatedBy = $admin || (int)$job['print_updated_by'] === (int)$actor['id'] ? $job['updated_by'] : 'AZHottie staff';
    $actions = az_print_job_actions($job, $actor);
    $canPrint = az_print_job_can_print($job, $actor);
    $pdf = 'shop-print-order.php?' . ($job['source'] === 'order' ? 'id=' : 'job=') . $job['id'];
?>
<article class="azh-store-panel" id="job-<?= az_h($job['id']) ?>">
    <h2><?= az_h($job['title']) ?></h2>
    <?php if ($hasSelection && $canPrint && $job['print_state'] === 'queued'): ?>
        <label><input type="checkbox" form="print-batch-selection" name="jobs[]" value="<?= az_h($job['source'] . ':' . $job['id']) ?>"
            aria-label="<?= az_h('Include ' . $job['title'] . ' in print batch') ?>"> Include in print batch</label>
    <?php endif; ?>
    <p><?= az_h($purpose) ?> · <?= (int)$job['quantity'] ?> <?= (int)$job['quantity'] === 1 ? 'card' : 'cards' ?> · <?= az_h($job['print_size']) ?> in folded · <?= az_h(AZ_PRINT_METHODS[$job['print_method']]) ?> · <strong><?= az_h($status) ?></strong></p>
    <p><?= $job['source'] === 'order' ? 'Order' : 'Job' ?> <?= az_h(substr($job['id'], 0, 12)) ?> · Design revision <?= (int)$job['card_revision'] ?><?php if ($admin && $job['creator']): ?> · <?= az_h($job['creator']) ?><?php endif; ?></p>
    <p><?= $job['print_updated_at'] ? 'Updated' : 'Created' ?> <time datetime="<?= az_h($timestamp) ?>"><?= az_h($time->format('M j, Y, g:i a')) ?> Phoenix time</time><?php if ($job['print_updated_by']): ?> by <?= az_h($updatedBy ?? 'Staff') ?><?php endif; ?></p>
    <?php if ($job['print_state'] === 'previous' && isset($actions['printing'])): ?><p>Check whether this order was printed before starting it.</p><?php endif; ?>
    <?php if ($canPrint && $job['print_state'] === 'batched'): ?>
        <p><a class="azh-store-button" href="shop-print-batch.php">Find batch</a></p>
    <?php elseif ($canPrint): ?>
        <p><a class="azh-store-button" href="<?= az_h($pdf) ?>">Download print PDF</a></p>
    <?php endif; ?>
    <?php if ($actions): ?>
        <form method="post" action="<?= az_h($route . '&page=' . $page) ?>">
            <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
            <input type="hidden" name="source" value="<?= az_h($job['source']) ?>">
            <input type="hidden" name="id" value="<?= az_h($job['id']) ?>">
            <input type="hidden" name="expected" value="<?= az_h($job['print_state']) ?>">
            <?php foreach ($actions as $state => $label): ?>
                <button class="<?= $state === 'cancelled' ? 'azh-store-button' : 'azh-store-primary' ?>" name="state" value="<?= az_h($state) ?>" type="submit"><?= az_h($label) ?></button>
            <?php endforeach; ?>
        </form>
    <?php endif; ?>
</article>
<?php endforeach; ?>
<nav class="azh-store-nav" aria-label="Print job pages">
    <?php if ($page > 1): ?><a href="<?= az_h($route . '&page=' . ($page - 1)) ?>">Previous page</a><?php endif; ?>
    <?php if (count($rows) > 24): ?><a href="<?= az_h($route . '&page=' . ($page + 1)) ?>">Next page</a><?php endif; ?>
</nav>
<?php az_shop_page_end(true); ?>
