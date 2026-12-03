<?php
declare(strict_types=1);
require_once __DIR__ . '/shop-store-view.php';

function az_render_wishlist_option_field(array $variants, string $selected, bool $syncWithPicker = false): void
{
    ?>
    <label>Preferred size / color
        <select name="variantId" aria-label="Preferred size / color"<?= $syncWithPicker ? ' data-wishlist-variant-input' : '' ?>>
            <option value="">Any size / color</option>
            <?php foreach ($variants as $variant): ?>
                <option value="<?= az_h($variant['id']) ?>"<?= $selected === $variant['id'] ? ' selected' : '' ?>>
                    <?= az_h(az_variant_label($variant)) ?><?= az_variant_available($variant) === 0 ? ' · Sold out' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
}

function az_render_wishlist_save_buttons(array $product, ?array $viewer, bool $productPage = false, string $selected = ''): void
{
    $return = 'shop-product.php?id=' . $product['id'] . ($selected !== '' ? '&variantId=' . $selected : '');
    $showModel = $productPage && $viewer && az_has_role($viewer, 'model');
    $variants = $viewer && $productPage && !empty($product['hasVariants']) ? az_variant_rows($product['id'], true) : [];
    ?>
    <div class="azh-wishlist-save-actions">
        <?php if (!$viewer): ?>
            <a class="azh-wishlist-save" data-wishlist-signin href="<?= az_h(az_url('login.php?return=' . rawurlencode($return))) ?>">
                <span aria-hidden="true">♡</span> Sign in to save to wishlist
            </a>
        <?php else: ?>
            <?php foreach ($showModel ? ['personal', 'model'] : ['personal'] as $kind): ?>
                <form method="post" action="<?= az_h(az_url('wishlist-action.php')) ?>" data-wishlist-save-form>
                    <?php az_shop_form_hidden('add'); ?>
                    <input type="hidden" name="list" value="<?= $kind ?>">
                    <input type="hidden" name="productId" value="<?= az_h($product['id']) ?>">
                    <?php if ($variants) az_render_wishlist_option_field($variants, $selected, true); ?>
                    <button type="submit" class="azh-wishlist-save<?= $kind === 'model' ? ' azh-wishlist-save-model' : '' ?>">
                        <span aria-hidden="true">♡</span> <?= $kind === 'model' ? 'Add to model wishlist' : 'Save to wishlist' ?>
                    </button>
                    <p class="azh-wishlist-save-status" data-wishlist-status role="status"></p>
                </form>
            <?php endforeach; ?>
            <?php if ($showModel): ?>
                <small class="azh-wishlist-public-hint">Your model wishlist is shared with your profile’s audience.</small>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

function az_render_wishlist_cards(array $listing, bool $owner, string $kind): void
{
    ?>
    <div class="azh-wishlist-grid" data-store-append-list>
    <?php foreach ($listing['items'] as $item):
        $row = $item['row'];
        $product = $item['product'];
        $variantId = $item['optionUnavailable'] ? '' : $row['variant_key'];
        ?>
        <article class="azh-wishlist-card" data-store-item="<?= az_h($row['id']) ?>" data-wishlist-item>
            <?php if ($product):
                $photo = $product['images'][0] ?? null;
                $url = az_url('shop-product.php?id=' . $product['id'] . ($variantId !== '' ? '&variantId=' . $variantId : ''));
                ?>
                <?php if ($photo): ?>
                    <a class="azh-wishlist-media" href="<?= az_h($url) ?>" aria-label="<?= az_h($product['title']) ?>">
                        <img src="<?= az_h(az_url($photo['src'])) ?>" alt="<?= az_h($photo['alt']) ?>" loading="lazy">
                    </a>
                <?php endif; ?>
                <div class="azh-wishlist-card-body">
                    <h3><a href="<?= az_h($url) ?>"><?= az_h($product['title']) ?></a></h3>
                    <p class="azh-wishlist-price"><?= !empty($product['priceFrom']) ? 'From ' : '' ?>$<?= number_format($product['priceCents'] / 100, 2) ?> USD</p>
                    <?php if ($item['optionUnavailable']): ?>
                        <p class="azh-wishlist-stock">Your saved option is unavailable. Edit preferences to choose another.</p>
                    <?php elseif (!$product['fulfillment']['inStock']): ?>
                        <p class="azh-wishlist-stock">Currently sold out</p>
                    <?php endif; ?>
                    <?php if ($row['note'] !== ''): ?><p class="azh-wishlist-note"><?= nl2br(az_h($row['note'])) ?></p><?php endif; ?>
                    <?php if ($owner): ?>
                        <details class="azh-wishlist-edit">
                            <summary>Edit preferences</summary>
                            <form method="post" action="<?= az_h(az_url('wishlist.php?list=' . $kind)) ?>" class="azh-wishlist-edit-form">
                                <?php az_shop_form_hidden('update'); ?>
                                <input type="hidden" name="id" value="<?= az_h($row['id']) ?>">
                                <input type="hidden" name="revision" value="<?= (int)$row['revision'] ?>">
                                <?php if (!empty($product['hasVariants'])) az_render_wishlist_option_field(az_variant_rows($product['id'], true), $variantId); ?>
                                <label><?= $kind === 'model' ? 'Public note' : 'Private note' ?>
                                    <textarea name="note" rows="3" maxlength="280"><?= az_h($row['note']) ?></textarea>
                                </label>
                                <button class="azh-store-button" type="submit">Save preferences</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="azh-wishlist-card-body">
                    <h3>Product unavailable</h3>
                    <?php if ($row['note'] !== ''): ?><p class="azh-wishlist-note"><?= nl2br(az_h($row['note'])) ?></p><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($owner): ?>
                <form method="post" action="<?= az_h(az_url('wishlist.php?list=' . $kind)) ?>" class="azh-wishlist-remove">
                    <?php az_shop_form_hidden('remove'); ?>
                    <input type="hidden" name="id" value="<?= az_h($row['id']) ?>">
                    <input type="hidden" name="revision" value="<?= (int)$row['revision'] ?>">
                    <button class="azh-store-button" type="submit" aria-label="Remove <?= az_h($product['title'] ?? 'unavailable item') ?> from wishlist">Remove</button>
                </form>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
    <?php
}

function az_render_model_wishlist_profile(array $listing, int $userId, bool $owner): void
{
    ?>
    <section class="social-posts-section azh-wishlist-scope" id="model-wishlist" aria-labelledby="model-wishlist-title">
        <div class="social-section-heading">
            <h2 id="model-wishlist-title">Wishlist</h2>
            <?php if ($listing['items']): ?><a href="<?= az_h(az_url('model-wishlist.php?user=' . $userId)) ?>">View full wishlist</a><?php endif; ?>
        </div>
        <?php if ($owner): ?><p><a href="<?= az_h(az_url('wishlist.php?list=model')) ?>">Manage model wishlist</a></p><?php endif; ?>
        <?php if ($listing['items']) az_render_wishlist_cards($listing, false, 'model'); ?>
    </section>
    <?php
}
