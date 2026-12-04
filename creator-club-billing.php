<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
$viewer = az_require_auth();
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$error = '';
$rows = [];
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf();
        $action = az_enum($_POST['action'] ?? '', ['subscribe','portal','cancel_checkout'], 'Club billing action');
        if ($action === 'cancel_checkout') {
            az_club_subscription_cancel_checkout($viewer, az_creative_project_id($_POST['id'] ?? null));
            az_redirect('creator-club-billing.php');
        }
        $url = $action === 'subscribe'
            ? az_club_subscription_start($viewer, az_creative_project_id($_POST['tierId'] ?? null), az_integer($_POST['revision'] ?? 0, 0, PHP_INT_MAX, 'Tier revision'))
            : az_club_subscription_portal($viewer, az_creative_project_id($_POST['id'] ?? null));
        header('Location: ' . $url, true, 303);
        exit;
    }
} catch (AzHttpError $exception) {
    $error = $exception->getMessage();
    http_response_code($exception->status);
} catch (Throwable $exception) {
    az_log_exception($exception);
    $error = 'Club billing is temporarily unavailable. Please try again.';
    http_response_code(503);
}
$config = az_stripe_config();
$rows = az_club_subscription_rows(az_db(), (int)$viewer['id']);
$returnedCheckout = $_GET['checkout'] ?? '';
az_shop_page_start('Club billing', $viewer, 'creator-club-billing', true);
?>
<h1>Club billing</h1>
<p><a class="azh-store-button" href="creator-club-workspace.php#club-memberships">My Clubs</a> <a class="azh-store-button" href="creator-clubs.php">Find a creator</a></p>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
<?php if (!$rows): ?><p>Your Club checkouts and subscriptions will appear here.</p><?php endif; ?>
<?php foreach ($rows as $row):
    $status = match ($row['state']) {
        'subscribed' => ($row['paid_through'] && $row['paid_through'] > az_now())
            ? ($row['cancel_at_period_end'] ? 'Ends at the end of the paid period' : 'Active') : 'Waiting for renewal payment',
        'unpaid' => 'Payment needed', 'past_due' => 'Stripe is retrying payment', 'ended' => 'Ended', 'expired' => 'Checkout ended',
        'open' => 'Checkout open', default => 'Awaiting Stripe confirmation',
    };
    if ($returnedCheckout === $row['id'] && in_array($row['state'], ['creating','open','pending'], true)) $status = 'Awaiting verified payment';
?>
<article class="azh-store-panel">
    <h2><?= az_h($row['tier_title']) ?></h2>
    <p><?= az_h($row['creator_name']) ?> · $<?= number_format((int)$row['monthly_cents'] / 100, 2) ?> per month · <strong><?= az_h($status) ?></strong><?= $row['mode'] === 'test' ? ' · Stripe test mode' : '' ?></p>
    <?php if ($row['paid_through'] && in_array($row['state'], ['subscribed','past_due'], true)): ?><p>Paid through <time datetime="<?= az_h($row['paid_through']) ?>"><?= az_h((new DateTimeImmutable($row['paid_through']))->setTimezone(new DateTimeZone('America/Phoenix'))->format('M j, Y, g:i a')) ?> Phoenix time</time></p><?php endif; ?>
    <?php if ($row['mode'] === $config['mode'] && ($row['provider_customer_id'] || in_array($row['state'], ['open','creating'], true))): ?>
      <form method="post" action="creator-club-billing.php">
        <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
        <input type="hidden" name="id" value="<?= az_h($row['id']) ?>">
        <input type="hidden" name="tierId" value="<?= az_h($row['tier_id']) ?>">
        <?php if ($row['provider_customer_id']): ?>
            <button class="azh-store-primary" type="submit" name="action" value="portal">Manage billing on Stripe</button>
        <?php else: ?>
            <button class="azh-store-primary" type="submit" name="action" value="subscribe">Continue checkout</button>
            <?php if ($row['state'] === 'open'): ?><button class="azh-store-button" type="submit" name="action" value="cancel_checkout">Cancel checkout</button><?php endif; ?>
        <?php endif; ?>
      </form>
    <?php endif; ?>
</article>
<?php endforeach; ?>
<?php az_shop_page_end(true); ?>
