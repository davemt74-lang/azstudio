<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
$actor = az_require_admin();
header('Cache-Control: private, no-store');
$error = '';
$rows = [];
$page = 1;
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf();
        $lock = az_community_lock();
        try {
            $fresh = az_current_user();
            if (!$fresh) throw new AzHttpError(401, 'Sign in again before reviewing.', 'authentication_required');
            az_print_review($fresh, $_POST);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        try { az_commerce_dispatch(30); }
        catch (Throwable $deliveryError) { az_log_exception($deliveryError); }
        az_redirect('shop-card-reviews.php?reviewed=1');
    }
} catch (AzHttpError $exception) {
    $error = $exception->getMessage();
    http_response_code($exception->status);
} catch (Throwable $exception) {
    az_log_exception($exception);
    $error = 'The review could not be saved. Try again.';
    http_response_code(503);
}
try {
    $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
    $offset = ($page - 1) * 24;
    $query = az_creative_db(70)->query("SELECT e.*,u.name AS creator,p.id AS product_id,p.state AS product_state,l.edition_id AS current_edition
        FROM creative_print_editions e LEFT JOIN users u ON u.id=e.owner_id
        LEFT JOIN creative_print_products l ON l.card_id=e.card_id LEFT JOIN commerce_products p ON p.id=l.product_id
        ORDER BY CASE WHEN e.state='pending' THEN 0 ELSE 1 END,e.created_at DESC,e.id DESC LIMIT 25 OFFSET $offset");
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
} catch (AzHttpError $exception) {
    $error = $exception->getMessage();
    http_response_code($exception->status);
}
az_shop_page_start('Card reviews', $actor, 'shop-card-reviews', true);
?>
<h1>Card reviews</h1>
<p>Review the outside and inside sheets before adding a print card to the catalog.</p>
<?php az_shop_admin_navigation('shop-card-reviews.php'); ?>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
<?php if (!$error && isset($_GET['reviewed'])): ?><p class="azh-store-success" role="status">Review saved.</p><?php endif; ?>
<?php if (!$error && !$rows): ?><p>No print card submissions yet.</p><?php endif; ?>
<?php foreach (array_slice($rows, 0, 24) as $row):
    $status = match ($row['state']) {
        'pending' => 'Awaiting review',
        'approved' => $row['current_edition'] === $row['id'] ? ($row['product_state'] === 'active' ? 'In Shop' : 'Approved') : 'Previous edition',
        'declined' => 'Changes requested',
        default => 'Withdrawn',
    };
?>
<article class="azh-store-panel">
    <h2><?= az_h($row['title']) ?></h2>
    <p><?= az_h($status) ?> · <?= az_h($row['creator'] ?? 'Creator') ?> · <?= az_h($row['print_size']) ?> in folded · $<?= number_format((int)$row['price_cents'] / 100, 2) ?> · <?= az_h(AZ_PRINT_METHODS[$row['print_method'] ?? 'azhottie']) ?></p>
    <?php if ($row['description'] !== ''): ?><p><?= az_h($row['description']) ?></p><?php endif; ?>
    <p>
        <a class="azh-store-button" href="card-print-proof.php?edition=<?= az_h($row['id']) ?>&amp;sheet=outside" target="_blank" rel="noopener">Outside proof</a>
        <a class="azh-store-button" href="card-print-proof.php?edition=<?= az_h($row['id']) ?>&amp;sheet=inside" target="_blank" rel="noopener">Inside proof</a>
        <?php if ($row['product_id']): ?><a class="azh-store-button" href="shop-admin.php?edit=<?= az_h($row['product_id']) ?>">Products &amp; inventory</a><?php endif; ?>
    </p>
    <?php if ($row['state'] === 'pending'): ?>
        <form method="post" action="shop-card-reviews.php" class="azh-store-form">
            <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= az_h($row['id']) ?>">
            <label class="azh-store-wide">Review note<textarea name="note" maxlength="500" rows="2"><?= az_h(($error && ($_POST['id'] ?? '') === $row['id'] && is_string($_POST['note'] ?? null)) ? $_POST['note'] : '') ?></textarea></label>
            <div class="azh-store-wide">
                <button class="azh-store-primary" name="decision" value="approved" type="submit"><?= $row['product_id'] ? 'Approve update' : 'Approve as draft product' ?></button>
                <button class="azh-store-button" name="decision" value="declined" type="submit">Request changes</button>
            </div>
        </form>
    <?php elseif ($row['review_note'] !== ''): ?><p><?= az_h($row['review_note']) ?></p><?php endif; ?>
</article>
<?php endforeach; ?>
<nav class="azh-store-nav" aria-label="Card review pages">
    <?php if ($page > 1): ?><a href="shop-card-reviews.php?page=<?= $page - 1 ?>">Previous page</a><?php endif; ?>
    <?php if (count($rows) > 24): ?><a href="shop-card-reviews.php?page=<?= $page + 1 ?>">Next page</a><?php endif; ?>
</nav>
<?php az_shop_page_end(true); ?>
