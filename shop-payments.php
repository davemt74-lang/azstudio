<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php'; require_once __DIR__ . '/includes/shop-store-view.php';
$user = az_require_admin(); header('Cache-Control: private, no-store'); header('Referrer-Policy: no-referrer'); $error = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf(); $lock = az_community_lock();
        try { $fresh = az_current_user(); if (!$fresh) throw new AzHttpError(401, 'Sign in again.', 'authentication_required');
            az_shop_payment_settings_save($fresh, ['secretKey' => $_POST['secretKey'] ?? '', 'webhookSecret' => $_POST['webhookSecret'] ?? '',
                'publicBaseUrl' => $_POST['publicBaseUrl'] ?? '', 'enabled' => isset($_POST['enabled']), 'allowLive' => isset($_POST['allowLive']),
                'automaticTax' => isset($_POST['automaticTax']), 'clubSubscriptions' => isset($_POST['clubSubscriptions'])]);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
        az_redirect('shop-payments.php?saved=1');
    }
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
catch (Throwable $exception) { az_log_exception($exception); $error = 'Payment settings could not be saved. Please retry.'; http_response_code(503); }
$status = az_shop_payment_status();
az_shop_page_start('Stripe payments', $user, 'shop-payments', true);
?><h1>Stripe payments.</h1><p>Connect Stripe Checkout for account-owned purchases and signed payment confirmations.</p><?php az_shop_admin_navigation('shop-payments.php'); ?>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?><?php if (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Stripe settings saved. Use a test checkout and verify its webhook before taking live payments.</p><?php endif; ?>
<div class="azh-store-keys"><div><strong><?= $status['available'] ? 'Configured' : 'Setup required' ?></strong><span>Checkout configuration · <?= az_h($status['mode']) ?> mode</span></div><div><strong><?= $status['secretConfigured'] ? 'Key saved' : 'Key missing' ?></strong><span>Stripe secret key</span></div><div><strong><?= $status['lastWebhook'] ? 'Event received' : 'No events yet' ?></strong><span><?= az_h($status['lastWebhook'] ?: 'Awaiting a signed webhook') ?></span></div></div>
<?php if ($status['environmentOverrides']): ?><p class="azh-store-note">These server settings override values entered here: <?= az_h(implode(', ', $status['environmentOverrides'])) ?>.</p><?php endif; ?>
<section class="azh-store-panel"><h2>Connection settings</h2><form method="post" class="azh-store-form" autocomplete="off"><?php az_shop_form_hidden('settings'); ?>
<label class="azh-store-checkbox azh-store-wide"><input type="checkbox" name="enabled"<?= $status['enabled'] ? ' checked' : '' ?>>Enable Stripe Checkout</label>
<label class="azh-store-wide">Public site URL<input name="publicBaseUrl" type="url" value="<?= az_h($status['base']) ?>" placeholder="https://azhottie.com" required maxlength="300"></label>
<label>Stripe secret key<input name="secretKey" type="password" autocomplete="new-password" placeholder="<?= $status['secretConfigured'] ? 'Saved · leave blank to keep' : 'sk_test_…' ?>" maxlength="250"></label>
<label>Webhook signing secret<input name="webhookSecret" type="password" autocomplete="new-password" placeholder="<?= $status['webhookConfigured'] ? 'Saved · leave blank to keep' : 'whsec_…' ?>" maxlength="250"></label>
<label class="azh-store-checkbox"><input type="checkbox" name="allowLive"<?= $status['allowLive'] ? ' checked' : '' ?>>Enable live payments when using a live key</label>
<label class="azh-store-checkbox"><input type="checkbox" name="automaticTax"<?= $status['automaticTax'] ? ' checked' : '' ?>>Use Stripe Tax configured in my Stripe account</label>
<label class="azh-store-checkbox"><input type="checkbox" name="clubSubscriptions"<?= $status['clubSubscriptions'] ? ' checked' : '' ?>>Enable monthly Club subscriptions</label>
<button class="azh-store-button azh-store-button-primary" type="submit">Save Stripe settings</button></form></section>
<section class="azh-store-panel"><h2>Webhook setup</h2><p>Add this endpoint in your Stripe Dashboard, using the same test or live mode as the saved key.</p><p><code><?= az_h($status['webhookUrl'] ?: 'Save your public site URL to show the endpoint.') ?></code></p><p>Subscribe to <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code>, <code>checkout.session.async_payment_failed</code>, <code>checkout.session.expired</code>, <code>charge.refunded</code>, <code>charge.dispute.created</code> and <code>charge.dispute.closed</code>.</p><p>Copy the endpoint signing secret into the field above. A return from Stripe stays pending until a signed payment event confirms the order.</p><p><a href="https://dashboard.stripe.com/apikeys" target="_blank" rel="noopener noreferrer">Stripe API keys</a> · <a href="https://docs.stripe.com/checkout/fulfillment" target="_blank" rel="noopener noreferrer">Stripe webhook guide</a></p></section>
<section class="azh-store-panel"><h2>Club subscriptions</h2><p>Add <code>invoice.paid</code>, <code>invoice.payment_failed</code>, <code>customer.subscription.updated</code>, and <code>customer.subscription.deleted</code> to the webhook above. Enable cancellation and payment method updates in the <a href="https://dashboard.stripe.com/settings/billing/portal" target="_blank" rel="noopener noreferrer">Stripe customer portal</a>. Test joining an approved tier in Stripe test mode before accepting live subscriptions.</p></section>
<?php az_shop_page_end(true); ?>
