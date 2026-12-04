<?php
declare(strict_types=1);

const AZ_CLUB_BILLING_TABLES = ['creator_club_subscriptions', 'creator_club_subscription_invoices', 'creator_club_payment_restrictions'];

function az_upgrade_creator_club_billing_schema(PDO $db): void
{
    if (az_schema_version($db) < 72 || az_club_billing_ready($db)) return;
    az_prepare_storage();
    $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Club billing upgrade unavailable.');
    try {
        if (az_club_billing_ready($db)) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creator_club_subscriptions (
            id CHAR(32) PRIMARY KEY, fan_id $uid NOT NULL, creator_id $uid NOT NULL, tier_id CHAR(32) NOT NULL,
            tier_title VARCHAR(100) NOT NULL, monthly_cents INTEGER NOT NULL, mode VARCHAR(8) NOT NULL,
            state VARCHAR(16) NOT NULL, active_checkout_key CHAR(64) UNIQUE, payload TEXT NOT NULL, expires_epoch BIGINT NOT NULL,
            session_id VARCHAR(190) UNIQUE, checkout_url VARCHAR(2048), provider_subscription_id VARCHAR(190) UNIQUE,
            provider_customer_id VARCHAR(190), provider_event_epoch BIGINT NOT NULL DEFAULT 0,
            cancel_at_period_end INTEGER NOT NULL DEFAULT 0, created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(fan_id) REFERENCES users(id), FOREIGN KEY(creator_id) REFERENCES users(id),
            FOREIGN KEY(tier_id) REFERENCES creator_club_tiers(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creator_club_subscription_invoices (
            invoice_id VARCHAR(190) PRIMARY KEY, subscription_id CHAR(32) NOT NULL, entitlement_id CHAR(32) NOT NULL UNIQUE,
            payment_intent VARCHAR(190) NOT NULL UNIQUE, total_cents BIGINT NOT NULL, paid_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(subscription_id) REFERENCES creator_club_subscriptions(id),
            FOREIGN KEY(entitlement_id) REFERENCES creator_club_entitlements(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creator_club_payment_restrictions (
            payment_intent VARCHAR(190) PRIMARY KEY, refunded INTEGER NOT NULL DEFAULT 0,
            dispute_state VARCHAR(16) NOT NULL DEFAULT '', dispute_epoch BIGINT NOT NULL DEFAULT 0)$suffix");
        if ($mysql) $db->beginTransaction();
        $db->exec('UPDATE studio_schema SET version=73 WHERE id=1 AND version=72');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_club_billing_ready(PDO $db): bool
{
    return az_schema_version($db) >= 73 && az_creative_tables_ready($db, AZ_CLUB_BILLING_TABLES);
}

function az_club_billing_available(array $config, PDO $db): bool
{
    return $config['ready'] && $config['clubSubscriptions'] && az_club_billing_ready($db);
}

/** Predicate shared by Club lists and direct private-media access. */
function az_club_access_origin_sql(PDO $db): string
{
    $test = (az_config()['features']['creator_club_test_grants'] ?? false) ? "e.origin='admin_test'" : '1=0';
    if (!az_club_billing_ready($db)) return $test;
    $cfg = az_stripe_config();
    $testPayments = $cfg['mode'] === 'test' && str_starts_with($cfg['key'], 'sk_test_') ? ",'stripe_club_test'" : '';
    return "($test OR (e.origin IN ('stripe_club_live'$testPayments) AND EXISTS(
        SELECT 1 FROM creator_club_subscription_invoices i JOIN creator_club_subscriptions s ON s.id=i.subscription_id
        LEFT JOIN creator_club_payment_restrictions b ON b.payment_intent=i.payment_intent
        WHERE i.entitlement_id=e.id AND s.state IN ('subscribed','past_due') AND COALESCE(b.refunded,0)=0
        AND COALESCE(b.dispute_state,'') NOT IN ('open','lost')
    )))";
}

function az_club_stripe_id(mixed $value, string $prefix): ?string
{
    return is_string($value) && str_starts_with($value, $prefix . '_')
        && preg_match('/\A[A-Za-z0-9_]{8,185}\z/D', $value) ? $value : null;
}

function az_club_hosted_url(mixed $url, string $host): string
{
    $parts = is_string($url) && strlen($url) <= 2048 ? parse_url($url) : false;
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $host
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || preg_match('/[\x00-\x20\\\\]/', $url)) {
        throw new AzHttpError(502, 'Stripe returned an invalid billing link.', 'provider_outcome_unknown');
    }
    return $url;
}

function az_club_subscription_rows(PDO $db, int $fan, ?int $creator = null): array
{
    if (!az_club_billing_ready($db)) return [];
    $scope = $creator === null ? '' : ' AND s.creator_id=?';
    $query = $db->prepare("SELECT s.id,s.creator_id,s.tier_id,s.tier_title,s.monthly_cents,s.mode,s.state,s.session_id,
        s.checkout_url,s.provider_customer_id,s.cancel_at_period_end,u.name AS creator_name,
        (SELECT MAX(e.ends_at) FROM creator_club_subscription_invoices i JOIN creator_club_entitlements e ON e.id=i.entitlement_id
            LEFT JOIN creator_club_payment_restrictions b ON b.payment_intent=i.payment_intent
            WHERE i.subscription_id=s.id AND e.revoked_at IS NULL AND COALESCE(b.refunded,0)=0
            AND COALESCE(b.dispute_state,'') NOT IN ('open','lost')) AS paid_through
        FROM creator_club_subscriptions s JOIN users u ON u.id=s.creator_id
        WHERE s.fan_id=?$scope ORDER BY s.created_at DESC,s.id DESC LIMIT 100");
    $query->execute($creator === null ? [$fan] : [$fan, $creator]);
    return $query->fetchAll();
}

function az_club_subscription_payload(array $row, string $email, array $config): array
{
    $id = $row['id'];
    $return = $config['base'] . '/creator-club-billing.php';
    $metadata = ['azh_club_checkout' => $id];
    return [
        'mode' => 'subscription', 'customer_email' => $email, 'client_reference_id' => $id,
        'payment_method_types' => ['card'], 'expires_at' => (int)$row['expires_epoch'],
        'metadata' => $metadata, 'subscription_data' => ['metadata' => $metadata],
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => (int)$row['monthly_cents'],
            'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'AZHottie Club · ' . $row['tier_title']]]]],
        'automatic_tax' => ['enabled' => $config['automaticTax'] ? 'true' : 'false'],
        'success_url' => $return . '?checkout=' . $id, 'cancel_url' => $return,
    ];
}

function az_club_subscription_start(array $viewer, string $tierId, int $revision): string
{
    $db = az_db();
    $cfg = az_stripe_config();
    if (!az_club_billing_available($cfg, $db)) throw new AzHttpError(503, 'Club checkout is currently unavailable.', 'club_checkout_unavailable');
    if (!az_valid_id($tierId)) throw new AzHttpError(404, 'Membership tier unavailable.', 'tier_unavailable');
    $viewer = az_feed_engagement_actor($viewer);
    $fan = (int)$viewer['id'];
    az_account_throttle('club-subscribe', 12, 900);
    az_prepare_storage();
    $checkoutKey = hash('sha256', "$fan|$tierId|" . $cfg['mode']);
    $lock = @fopen(AZ_STORAGE . '/club-checkout-' . $checkoutKey . '.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new AzHttpError(503, 'Club checkout is busy. Try again.', 'checkout_busy');
    try {
        $checkout = az_creator_club_write($db, function () use ($db, $tierId, $revision, $viewer, $fan, $cfg, $checkoutKey): array {
            $query = $db->prepare('SELECT * FROM creator_club_subscriptions WHERE active_checkout_key=?');
            $query->execute([$checkoutKey]);
            if ($row = $query->fetch()) return $row;
            $query = $db->prepare("SELECT * FROM creator_club_tiers WHERE id=? AND state='approved' AND archived=0");
            $query->execute([$tierId]);
            $tier = $query->fetch();
            $creator = $tier ? az_account_user((int)$tier['creator_id']) : null;
            if (!$tier || !$creator || $creator['status'] !== 'active' || $fan === (int)$creator['id'] || !az_has_role($creator, 'model')
                || !az_social_visible(az_social_row((int)$creator['id']), $viewer, $creator) || (int)$tier['monthly_cents'] < 100) {
                throw new AzHttpError(404, 'Membership tier unavailable.', 'tier_unavailable');
            }
            if ((int)$tier['revision'] !== $revision) throw new AzHttpError(409, 'Review the current tier before subscribing.', 'tier_changed');
            $row = ['id' => az_id(), 'tier_title' => $tier['title'], 'monthly_cents' => (int)$tier['monthly_cents'],
                'expires_epoch' => time() + 7200, 'state' => 'creating', 'session_id' => null, 'checkout_url' => null];
            $row['payload'] = json_encode(az_club_subscription_payload($row, $viewer['email'], $cfg), JSON_THROW_ON_ERROR);
            $now = az_now();
            $db->prepare("INSERT INTO creator_club_subscriptions(id,fan_id,creator_id,tier_id,tier_title,monthly_cents,mode,
                state,active_checkout_key,payload,expires_epoch,created_at,updated_at) VALUES(?,?,?,?,?,?,?,'creating',?,?,?,?,?)")
                ->execute([$row['id'], $fan, $tier['creator_id'], $tierId, $row['tier_title'], $row['monthly_cents'], $cfg['mode'],
                    $checkoutKey, $row['payload'], $row['expires_epoch'], $now, $now]);
            return $row;
        });
        if ($checkout['state'] === 'open' && $checkout['checkout_url'] && (int)$checkout['expires_epoch'] > time()) {
            return az_club_hosted_url($checkout['checkout_url'], 'checkout.stripe.com');
        }
        if ($checkout['state'] !== 'creating' || (int)$checkout['expires_epoch'] <= time()) {
            throw new AzHttpError(409, 'Open Club billing to check the existing checkout or subscription.', 'checkout_pending');
        }
        $session = az_stripe_create_remote(json_decode($checkout['payload'], true, 16, JSON_THROW_ON_ERROR), 'club-' . $checkout['id'], $cfg['key']);
        $sid = az_club_stripe_id($session['id'] ?? null, 'cs');
        if (!$sid || ($session['mode'] ?? '') !== 'subscription' || ($session['livemode'] ?? null) !== ($cfg['mode'] === 'live')
            || ($session['client_reference_id'] ?? '') !== $checkout['id']) {
            throw new AzHttpError(502, 'Stripe could not confirm this checkout. Retry the original request.', 'provider_outcome_unknown');
        }
        $url = az_club_hosted_url($session['url'] ?? null, 'checkout.stripe.com');
        $query = $db->prepare("UPDATE creator_club_subscriptions SET state='open',session_id=?,checkout_url=?,updated_at=? WHERE id=? AND state='creating'");
        $query->execute([$sid, $url, az_now(), $checkout['id']]);
        if ($query->rowCount() !== 1) throw new AzHttpError(409, 'Your checkout changed. Open Club billing to see its current status.', 'checkout_changed');
        return $url;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_club_subscription_portal(array $viewer, string $id): string
{
    $db = az_db();
    $cfg = az_stripe_config();
    if (!az_club_billing_ready($db) || !str_starts_with($cfg['key'], 'sk_') || !$cfg['base']) {
        throw new AzHttpError(503, 'Club billing is temporarily unavailable.', 'club_billing_unavailable');
    }
    if (!az_valid_id($id)) throw new AzHttpError(404, 'Subscription unavailable.', 'subscription_missing');
    az_account_throttle('club-billing', 20, 900);
    $query = $db->prepare('SELECT provider_customer_id FROM creator_club_subscriptions WHERE id=? AND fan_id=? AND mode=?');
    $query->execute([$id, $viewer['id'], $cfg['mode']]);
    $customer = az_club_stripe_id($query->fetchColumn(), 'cus');
    if (!$customer) throw new AzHttpError(404, 'Subscription unavailable.', 'subscription_missing');
    $portal = az_provider_stripe_request('POST', '/billing_portal/sessions',
        ['customer' => $customer, 'return_url' => $cfg['base'] . '/creator-club-billing.php'], $cfg);
    if (($portal['customer'] ?? '') !== $customer || ($portal['livemode'] ?? null) !== ($cfg['mode'] === 'live')) {
        throw new AzHttpError(502, 'Stripe could not confirm the billing account.', 'provider_outcome_unknown');
    }
    return az_club_hosted_url($portal['url'] ?? null, 'billing.stripe.com');
}

function az_club_subscription_cancel_checkout(array $viewer, string $id): void
{
    $db = az_db();
    $cfg = az_stripe_config();
    if (!az_valid_id($id) || !az_club_billing_ready($db)) throw new AzHttpError(404, 'Club checkout unavailable.', 'club_checkout_missing');
    az_account_throttle('club-billing', 20, 900);
    $query = $db->prepare("SELECT session_id FROM creator_club_subscriptions WHERE id=? AND fan_id=? AND mode=? AND state='open'");
    $query->execute([$id, $viewer['id'], $cfg['mode']]);
    $sid = az_club_stripe_id($query->fetchColumn(), 'cs');
    if (!$sid) throw new AzHttpError(404, 'Club checkout unavailable.', 'club_checkout_missing');
    $path = '/checkout/sessions/' . $sid;
    $session = az_provider_stripe_request('GET', $path, [], $cfg);
    if (($session['status'] ?? '') === 'open') $session = az_provider_stripe_request('POST', $path . '/expire', [], $cfg, 'azh-club-expire-' . $id);
    if (($session['status'] ?? '') !== 'expired' || ($session['id'] ?? '') !== $sid) {
        throw new AzHttpError(409, 'Stripe is already processing this checkout. Review its current status.', 'checkout_pending');
    }
    $lock = az_community_lock();
    try {
        az_creator_club_write($db, fn() => az_club_checkout_event($db, 'checkout.session.expired', $session));
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
