<?php
declare(strict_types=1);

/** A post advertises only the current, approved edition of the exact artwork it shows. */
function az_card_shop_offer(string $cardId, int $revision, int $ownerId, string $size, array $faces): ?array
{
    if (!az_valid_id($cardId) || $revision < 1 || $ownerId < 1) return null;
    try {
        $db = az_db();
        if (!az_creative_schema_ready($db, 70)) return null;
        $query = $db->prepare("SELECT p.product_id,e.id,e.print_size,e.images
            FROM creative_print_products p JOIN creative_print_editions e ON e.id=p.edition_id
            WHERE p.card_id=? AND e.card_id=p.card_id AND e.card_revision=? AND e.owner_id=? AND e.state='approved'");
        $query->execute([$cardId, $revision, $ownerId]);
        $edition = $query->fetch();
        if (!$edition || $edition['print_size'] !== $size) return null;
        $design = json_decode($edition['images'], true, 32, JSON_THROW_ON_ERROR);
        foreach (['front', 'left', 'right', 'back'] as $face) {
            if (!is_string($faces[$face] ?? null) || !az_valid_id($faces[$face])
                || ($design['faces'][$face] ?? null) !== $faces[$face]) return null;
        }
        $owner = az_account_user($ownerId);
        if (!$owner || !az_creative_can_author($owner)) return null;

        // Resolve through the storefront: live promotions, options, stock, payments,
        // category visibility and the store switch all use the same rules as checkout.
        $product = az_shop_product_available($edition['product_id']);
        if (($product['checkoutMode'] ?? '') !== 'stripe'
            || !az_print_product_matches_edition($product, $edition['id'])) return null;
        $stock = $product['fulfillment'];
        $inStock = !empty($stock['inStock']);
        $shippingReady = empty($stock['shippingEnabled']) || ($stock['shippingRate'] ?? '') !== 'carrier'
            || !empty($stock['carrierCheckoutAvailable']);
        $canBuy = $inStock && ((!empty($product['stripeReady']) && $shippingReady) || !empty($product['localEnabled']));
        $availability = !$inStock ? 'Sold out' : (
            empty($product['hasVariants']) && ($stock['stockMode'] ?? '') === 'made_to_order'
                ? 'Made to order'
                : (!empty($stock['lowStock']) && ($stock['available'] ?? 0) > 0
                    ? 'Only ' . (int)$stock['available'] . ' left' : 'In stock')
        );
        if ($inStock && !$canBuy) $availability .= ' · Checkout unavailable';
        return [
            'productId' => $product['id'],
            'editionId' => $edition['id'],
            'title' => $product['title'],
            'priceCents' => (int)$product['priceCents'],
            'currency' => strtoupper($product['currency']),
            'priceFrom' => !empty($product['priceFrom']),
            'availability' => $availability,
            'canBuy' => $canBuy,
            'hasVariants' => !empty($product['hasVariants']),
        ];
    } catch (AzHttpError $error) {
        if ($error->status !== 404) az_log_exception($error);
        return null;
    } catch (Throwable $error) {
        // Shopping is an optional enhancement to a readable post. A catalog
        // or Stillroom recovery failure must never take the feed offline.
        az_log_exception($error);
        return null;
    }
}

function az_card_shop_attachment_offer(array $attachment): ?array
{
    $faces = [];
    foreach (['front', 'left', 'right', 'back'] as $face) $faces[$face] = $attachment[$face . '_asset'] ?? null;
    return az_card_shop_offer($attachment['card_id'], (int)$attachment['card_revision'],
        (int)$attachment['owner_id'], $attachment['print_size'], $faces);
}

function az_card_shop_offer_path(array $offer): string
{
    return az_url('shop-product.php?' . http_build_query([
        'id' => $offer['productId'], 'printEdition' => $offer['editionId'],
    ]));
}

function az_render_card_shop_offer(?array $offer): void
{
    if (!$offer) return;
    ?>
    <div class="azh-card-shop-offer" data-card-shop-offer role="group" aria-label="Shop this card">
      <div class="azh-card-shop-info">
        <span class="azh-card-shop-label">Printed card</span>
        <strong><?= az_h($offer['title']) ?></strong>
        <span class="azh-card-shop-price"><?= $offer['priceFrom'] ? 'From ' : '' ?>$<?= number_format($offer['priceCents'] / 100, 2) ?> <?= az_h($offer['currency']) ?></span>
        <span class="azh-card-shop-availability"><?= az_h($offer['availability']) ?></span>
      </div>
      <a class="azh-card-shop-action<?= $offer['canBuy'] ? ' is-buyable' : '' ?>" href="<?= az_h(az_card_shop_offer_path($offer)) ?>"><?= $offer['canBuy'] ? ($offer['hasVariants'] ? 'Choose options' : 'Buy card') : 'View in shop' ?></a>
    </div>
    <?php
}
