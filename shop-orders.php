<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php'; require_once __DIR__ . '/includes/shop-store-view.php';
require_once __DIR__ . '/includes/shop-cart-view.php';
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
$user = az_current_user();
if (!$user) az_redirect('login.php?return=' . rawurlencode(az_shop_auth_return('shop-orders.php?' . http_build_query($_GET))));
$error = ''; $orders = []; $more = false;
try {
    $attempt = az_text($_GET['checkout'] ?? '', 32, 'Checkout');
    $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
    $result = az_shop_buyer_orders($user, $attempt, $page); $orders = $result['orders']; $more = $result['hasMore'];
    $cartOrders=empty($attempt)?az_cart_buyer_checkouts($user,$page):['orders'=>[],'hasMore'=>false];
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
az_shop_page_start('My orders', $user, 'shop-orders', true);
?><h1>My orders.</h1><p><a class="azh-store-button" href="shop.php">Continue shopping</a><?php if (!empty($attempt)): ?> <a class="azh-store-button" href="shop-orders.php">All orders</a><?php endif; ?></p>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?>
<?php if (!$orders && empty($cartOrders['orders']) && !$error): ?><section class="azh-store-panel"><h2>Your orders will appear here</h2><p>Browse the shop and sign in to check out securely.</p></section><?php endif; ?>
<div data-store-append-list><?php foreach($cartOrders['orders']??[] as $order): ?><article class="azh-store-order" data-store-item="<?=az_h($order['id'])?>"><h2>Cart purchase · <?=az_h(substr($order['id'],0,8))?></h2><p><?=az_h(ucwords(str_replace('_',' ',$order['state'])))?><?=$order['mode']==='test'?' · Stripe test mode':''?></p><p>Items $<?=number_format((int)$order['amount_cents']/100,2)?> · <a href="shop-cart-order.php?id=<?=az_h($order['id'])?>">View all items and payment status</a></p></article><?php endforeach; ?><?php foreach ($orders as $order): $confirmed = !empty($order['order_id']); ?>
<article class="azh-store-order" data-store-item="<?= az_h($order['id']) ?>" data-payment-state="<?= az_h($order['checkout_state']) ?>"><h2><?= az_h($order['title']) ?></h2>
<?php if ($confirmed): ?><p class="azh-store-success" role="status"><?= $order['order_state'] === 'paid' ? 'Payment confirmed' : az_h(ucwords(str_replace('_', ' ', $order['order_state']))) ?><?= $order['mode'] === 'test' ? ' · Stripe test mode' : '' ?></p>
<?php elseif (in_array($order['checkout_state'], ['creating','open'], true)): ?><p class="azh-store-note" role="status">Waiting for Stripe payment confirmation. Your order appears as paid after the signed confirmation arrives.</p><a class="azh-store-button" href="shop-orders.php?checkout=<?= az_h($order['id']) ?>">Refresh payment status</a><?php if ($order['checkout_state'] === 'open' && is_string($order['redirect_url']) && preg_match('~\Ahttps://checkout\.stripe\.com/[^\s]*\z~D', $order['redirect_url'])): ?> <a class="azh-store-button" href="<?= az_h($order['redirect_url']) ?>">Continue payment</a><?php endif; ?>
<?php else: ?><p class="azh-store-note"><?= $order['checkout_state'] === 'failed' ? 'Payment failed.' : 'This checkout expired.' ?> <a href="shop-checkout.php?id=<?= az_h($order['product_id']) ?>">Start a new checkout</a></p><?php endif; ?>
<dl><dt>Quantity</dt><dd><?= (int)$order['quantity'] ?></dd><dt>Items</dt><dd>$<?= number_format((int)$order['amount_cents'] / 100, 2) ?> USD</dd><dt>Shipping</dt><dd>$<?= number_format((int)$order['shipping_fee_cents'] / 100, 2) ?></dd><?php if ($confirmed): ?><dt>Tax</dt><dd>$<?= number_format((int)$order['provider_tax_cents'] / 100, 2) ?></dd><dt>Total paid</dt><dd>$<?= number_format((int)$order['provider_total_cents'] / 100, 2) ?> USD</dd><?php if ((int)$order['refunded_cents']): ?><dt>Refund recorded</dt><dd>$<?= number_format((int)$order['refunded_cents'] / 100, 2) ?></dd><?php endif; ?><?php endif; ?><dt>Checkout date</dt><dd><?= az_h((new DateTimeImmutable($order['created_at']))->setTimezone(new DateTimeZone('America/Phoenix'))->format('M j, Y g:i a')) ?></dd><?php if ($order['shipping_status']): ?><dt>Shipping status</dt><dd><?= az_h(ucwords(str_replace('_', ' ', $order['shipping_status']))) ?></dd><?php endif; ?><?php if ($order['tracking_number']): ?><dt>Tracking</dt><dd><?= az_h($order['carrier'] . ' ' . $order['tracking_number']) ?></dd><?php endif; ?></dl>
<p><a href="shop-product.php?id=<?= az_h($order['product_id']) ?>">View product</a> · <a href="returns.php">Returns &amp; exchanges</a></p></article><?php endforeach; ?></div>
<?php if (($more || !empty($cartOrders['hasMore'])) && empty($attempt)): ?><div class="azh-store-more"><a class="azh-store-button" data-store-more href="shop-orders.php?page=<?= $page + 1 ?>">Load more</a></div><?php endif; ?><p data-store-load-status role="status"></p>
<script type="module" src="assets/shop-store.js?v=1.66.0"></script>
<?php az_shop_page_end(true); ?>
