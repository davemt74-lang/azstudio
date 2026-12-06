<?php
declare(strict_types=1);

function az_shop_payment_settings_write(array $settings): void
{
    az_prepare_storage();
    $path = AZ_STORAGE . '/stripe-settings.php';
    $temporary = tempnam(AZ_STORAGE, '.stripe-settings-');
    if (!$temporary) throw new RuntimeException('Payment settings storage unavailable.');
    try {
        chmod($temporary, 0600);
        if (file_put_contents($temporary, '<?php return ' . var_export($settings, true) . ";\n", LOCK_EX) === false || !rename($temporary, $path)) {
            throw new RuntimeException('Payment settings could not be saved.');
        }
        chmod($path, 0600);
        if (function_exists('opcache_invalidate')) opcache_invalidate($path, true);
    } finally { if (is_file($temporary)) unlink($temporary); }
}

function az_shop_payment_settings_save(array $actor, array $body): void
{
    az_shop_admin(az_feed_engagement_actor($actor));
    $stored = is_file(AZ_STORAGE . '/stripe-settings.php') ? require AZ_STORAGE . '/stripe-settings.php' : [];
    if (!is_array($stored)) $stored = [];
    $fallback = az_config()['commerce'] ?? [];
    if (!is_array($fallback)) $fallback = [];
    $secret = az_text($body['secretKey'] ?? '', 250, 'Stripe secret key');
    $webhook = az_text($body['webhookSecret'] ?? '', 250, 'Webhook signing secret');
    $secret = $secret !== '' ? $secret : (string)($stored['stripe_secret_key'] ?? $fallback['stripe_secret_key'] ?? '');
    $webhook = $webhook !== '' ? $webhook : (string)($stored['stripe_webhook_secret'] ?? $fallback['stripe_webhook_secret'] ?? '');
    $base = rtrim(az_text($body['publicBaseUrl'] ?? '', 300, 'Public site URL'), '/');
    $url = parse_url($base);
    if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
        || isset($url['user'], $url['pass']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
        || preg_match('/(?:localhost|\.local)\z/i', $url['host'])) throw new AzHttpError(400, 'Enter your public HTTPS site URL, including its installation folder if used.', 'invalid_site_url');
    if ($secret !== '' && !preg_match('/\Ask_(?:test|live)_[A-Za-z0-9_]{8,}\z/D', $secret)) throw new AzHttpError(400, 'Enter a valid Stripe secret key.', 'invalid_stripe_key');
    if ($webhook !== '' && !preg_match('/\Awhsec_[A-Za-z0-9_]{6,}\z/D', $webhook)) throw new AzHttpError(400, 'Enter a valid webhook signing secret.', 'invalid_webhook_secret');
    az_shop_payment_settings_write(['stripe_enabled' => az_bool($body['enabled'] ?? false, 'Stripe Checkout'), 'stripe_secret_key' => $secret, 'stripe_webhook_secret' => $webhook,
        'public_base_url' => $base, 'stripe_allow_live' => az_bool($body['allowLive'] ?? false, 'Live payments'),
        'stripe_automatic_tax' => az_bool($body['automaticTax'] ?? false, 'Automatic tax'),
        'stripe_club_subscriptions' => az_bool($body['clubSubscriptions'] ?? ($stored['stripe_club_subscriptions'] ?? $fallback['stripe_club_subscriptions'] ?? false), 'Club subscriptions')]);
}

function az_shop_payment_status(): array
{
    $config = az_stripe_config();
    $q = az_db()->query('SELECT received_at FROM commerce_stripe_events ORDER BY received_at DESC LIMIT 1');
    return ['available' => $config['ready'], 'enabled' => $config['enabled'], 'mode' => $config['mode'], 'base' => $config['base'],
        'secretConfigured' => $config['key'] !== '', 'webhookConfigured' => $config['webhook'] !== '',
        'allowLive' => $config['allowLive'], 'automaticTax' => $config['automaticTax'], 'clubSubscriptions' => $config['clubSubscriptions'],
        'lastWebhook' => $q->fetchColumn() ?: null,
        'webhookUrl' => $config['base'] ? $config['base'] . '/commerce-stripe-webhook.php' : '',
        'environmentOverrides' => array_values(array_filter(['AZH_STRIPE_SECRET_KEY','AZH_STRIPE_WEBHOOK_SECRET','AZH_PUBLIC_BASE_URL','AZH_STRIPE_ALLOW_LIVE','AZH_STRIPE_AUTOMATIC_TAX'], static fn(string $key): bool => getenv($key) !== false && getenv($key) !== ''))];
}

/** Only safe, account-owned order fields reach the customer view. */
function az_shop_buyer_orders(array $actor, string $attempt = '', int $page = 1): array
{
    $actor = az_feed_engagement_actor($actor);
    if ($attempt !== '' && !az_valid_id($attempt)) throw new AzHttpError(404, 'This checkout is unavailable.', 'not_found');
    $args = [(int)$actor['id']];
    $where = 'a.buyer_id=?';
    if ($attempt !== '') { $where .= ' AND a.id=?'; $args[] = $attempt; }
    $sql = "SELECT a.id,a.product_id,a.quantity,a.amount_cents,a.shipping_fee_cents,a.state AS checkout_state,a.created_at,a.mode,a.redirect_url,
        p.checkout_mode,p.title,o.id AS order_id,o.state AS order_state,o.provider_total_cents,o.provider_tax_cents,o.refunded_cents,
        s.status AS shipping_status,s.carrier,s.tracking_number
        FROM commerce_checkout_attempts a JOIN commerce_products p ON p.id=a.product_id
        LEFT JOIN commerce_orders o ON o.external_reference=CONCAT('stripe:',a.id) AND o.buyer_id=a.buyer_id
        LEFT JOIN commerce_shipments s ON s.order_id=o.id WHERE $where ORDER BY a.created_at DESC,a.id DESC LIMIT 21 OFFSET " . (($page - 1) * 20);
    // SQLite uses || for concatenation; MySQL uses CONCAT.
    if (az_db()->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
        $sql = str_replace("CONCAT('stripe:',a.id)", "('stripe:' || a.id)", $sql);
    }
    if(az_schema_version(az_db())>=62)$sql=str_replace('WHERE '.$where,'WHERE '.$where.' AND NOT EXISTS(SELECT 1 FROM shop_cart_checkout_items ci WHERE ci.attempt_id=a.id)',$sql);
    if(az_schema_version(az_db())>=63){$sql=str_replace('p.title,o.id AS order_id','COALESCE(va.title,p.title) AS title,o.id AS order_id',$sql);$sql=str_replace('LEFT JOIN commerce_orders o','LEFT JOIN shop_variant_attempts va ON va.attempt_id=a.id LEFT JOIN commerce_orders o',$sql);}
    if(az_schema_version(az_db())>=65){$sql=str_replace('o.provider_tax_cents,o.refunded_cents,','o.provider_tax_cents,o.refunded_cents,o.provider_refunded_cents,cu.code AS coupon_code,cu.discount_cents AS coupon_discount_cents,',$sql);$sql=str_replace('LEFT JOIN commerce_orders o',"LEFT JOIN shop_coupon_uses cu ON cu.source_kind='single' AND cu.source_id=a.id LEFT JOIN commerce_orders o",$sql);}
    $q = az_db()->prepare($sql); $q->execute($args); $rows = $q->fetchAll();
    $sales=az_sale_snapshots(array_column($rows,'id'));
    foreach($rows as &$row){
        $row=array_merge($row,$sales[$row['id']]??[]);
        if($row['checkout_mode']==='digital_card'&&($intent=az_digital_intent(az_db(),$row['id']))){
            $row['digital']=true;
            if($intent['order_id']!==null)$row['digital_card_id']=$intent['id'];
            $row['title']=az_digital_edition(az_db(),$intent['edition_id'])['title'];
        }
    }unset($row);
    if ($attempt !== '' && !$rows) throw new AzHttpError(404, 'This checkout is unavailable.', 'not_found');
    $more = count($rows) > 20;
    return ['orders' => array_slice($rows, 0, 20), 'hasMore' => $more, 'page' => $page];
}
