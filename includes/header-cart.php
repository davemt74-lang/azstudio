<?php
declare(strict_types=1);

/** Read the visitor's own cart without creating a cart or reserving stock. */
function az_header_cart_counts(?array $cart): array
{
    if (!$cart) return ['lines' => 0, 'quantity' => 0];
    $q = az_db()->prepare('SELECT COUNT(*) AS lines,COALESCE(SUM(quantity),0) AS quantity FROM shop_cart_lines WHERE cart_id=?');
    $q->execute([$cart['id']]);
    $row = $q->fetch();
    return ['lines' => (int)$row['lines'], 'quantity' => (int)$row['quantity']];
}

function az_header_cart_summary(): array
{
    $cart = az_cart_current(false);
    $counts = az_header_cart_counts($cart);
    $view = az_cart_view($cart);
    $review = $view['hasMore'] || count(array_filter($view['items'], static fn(array $item): bool => !$item['available'])) > 0;
    $items = array_map(static fn(array $item): array => [
        'productId' => $item['productId'], 'title' => $item['title'], 'quantity' => $item['quantity'],
        'unitCents' => $item['available'] ? $item['unitCents'] : null,
        'image' => $item['image'], 'available' => $item['available'],
    ], array_slice($view['items'], 0, 3));
    return ['quantity' => $counts['quantity'], 'lines' => $counts['lines'], 'items' => $items,
        'subtotalCents' => $review ? null : $view['totalCents'], 'needsReview' => $review];
}

function az_render_header_cart(bool $signedIn, bool $installed): void
{
    $quantity = 0;
    if ($installed && az_is_installed()) {
        try { $quantity = az_header_cart_counts(az_cart_current(false))['quantity']; }
        catch (Throwable $error) { az_log_exception($error); }
    }
    ?>
    <details class="azh-cart-menu" id="azh-header-cart" data-summary-url="<?= az_h(az_url('shop-cart-summary.php')) ?>" data-product-url="<?= az_h(az_url('shop-product.php')) ?>" data-checkout-url="<?= az_h(az_url('cart.php#cart-checkout')) ?>" data-signin-url="<?= az_h(az_url('login.php?return=cart.php')) ?>">
      <summary class="azh-cart-menu__toggle" aria-label="Shopping cart<?= $quantity ? ', '.$quantity.' item'.($quantity === 1 ? '' : 's') : '' ?>" title="Shopping cart" aria-controls="azh-header-cart-panel">
        <svg viewBox="0 0 24 24" width="23" height="23" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h3l2.8 12h11.4l2-9H5.7"/><path d="M8 15l-.7 3H20"/><circle cx="9" cy="21" r="1"/><circle cx="18" cy="21" r="1"/></svg>
        <span class="azh-cart-menu__badge" data-cart-badge aria-hidden="true"<?= $quantity ? '' : ' hidden' ?>><?= $quantity > 99 ? '99+' : $quantity ?></span>
      </summary>
      <div class="azh-cart-menu__panel" id="azh-header-cart-panel" role="group" aria-labelledby="azh-header-cart-title">
        <div class="azh-cart-menu__heading"><strong id="azh-header-cart-title">Your cart</strong><button type="button" class="azh-cart-menu__close" data-cart-close aria-label="Close shopping cart" hidden>×</button></div>
        <p class="azh-cart-menu__status" data-cart-status role="status" aria-live="polite">View your items and update quantities in your cart.</p>
        <button type="button" class="azh-cart-menu__retry" data-cart-retry hidden>Try again</button>
        <ul class="azh-cart-menu__items" data-cart-preview hidden></ul>
        <div class="azh-cart-menu__subtotal" data-cart-subtotal hidden><span>Items subtotal</span><strong data-cart-total></strong></div>
        <p class="azh-cart-menu__note" data-cart-note hidden>Discounts, shipping and tax are reviewed in your cart.</p>
        <div class="azh-cart-menu__actions"><a class="azh-cart-menu__view" href="<?= az_h(az_url('cart.php')) ?>">View cart</a><a class="azh-cart-menu__checkout" data-cart-checkout href="<?= az_h(az_url($signedIn ? 'cart.php#cart-checkout' : 'login.php?return=cart.php')) ?>" hidden><?= $signedIn ? 'Checkout' : 'Sign in to checkout' ?></a></div>
        <noscript><p class="azh-cart-menu__note">Open the cart page to see your saved items.</p></noscript>
      </div>
    </details>
    <?php
}
