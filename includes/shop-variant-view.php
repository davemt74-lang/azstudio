<?php
declare(strict_types=1);

function az_variant_select(array $product, string $selected = '', ?array $variants = null): void
{
    $base = az_commerce_row($product['id']);
    $context = az_sale_context($product['id']);
    $variants ??= az_variant_rows($product['id'], true);
    ?>
    <label class="azh-variant-select">Size / color
        <select name="variantId" aria-label="Size / color" required>
            <option value="" disabled<?= $selected === '' ? ' selected' : '' ?>>Choose an option</option>
            <?php foreach ($variants as $variant):
                $label = az_variant_label($variant);
                $stock = az_variant_available($variant);
                $price = az_sale_price($product['id'], (int)($variant['price_cents'] ?? $base['price_cents']), $product['checkoutMode'], $context);
                $photo = az_variant_image($variant, $product['images'] ?? []);
                ?>
                <option value="<?= az_h($variant['id']) ?>"
                    data-cents="<?= $price['unitCents'] ?>" data-regular-cents="<?= $price['regularCents'] ?>"
                    data-sale-title="<?= az_h($price['sale']['title'] ?? '') ?>"
                    data-available="<?= $stock === null ? 99 : min(99, $stock) ?>" data-stock-mode="<?= az_h($variant['stock_mode']) ?>"
                    data-size="<?= az_h($variant['size_label']) ?>" data-color="<?= az_h($variant['color_label']) ?>"
                    data-title="<?= az_h($base['title'] . ' · ' . $label) ?>" data-sku="<?= az_h($variant['sku']) ?>"
                    data-photo="<?= $photo ? az_h(az_url($photo['src'])) : '' ?>" data-photo-alt="<?= az_h($photo['alt'] ?? '') ?>"
                    <?= $selected === $variant['id'] ? 'selected' : '' ?> <?= $stock === 0 ? 'disabled' : '' ?>>
                    <?= az_h($label) ?> · $<?= number_format($price['unitCents'] / 100, 2) ?><?= $stock === 0 ? ' · Sold out' : '' ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
}

function az_variant_add_form(array $product, string $selected = ''): void
{
    $variants = az_variant_rows($product['id'], true);
    if (!$variants) {
        ?><p class="azh-store-note">Product options are currently unavailable.</p><?php
        return;
    }
    ?>
    <form method="post" action="cart.php" class="azh-store-form azh-variant-purchase" data-variant-picker>
        <?php az_shop_form_hidden('add'); ?>
        <input type="hidden" name="productId" value="<?= az_h($product['id']) ?>">
        <?php if ($edition = az_print_product_edition_id($product)): ?><input type="hidden" name="printEdition" value="<?= az_h($edition) ?>"><?php endif; ?>
        <?php az_variant_select($product, $selected, $variants); ?>
        <div class="azh-variant-choices azh-store-wide" data-variant-choices hidden>
        <?php foreach (['size' => 'Size', 'color' => 'Color'] as $dimension => $label):
            $labels = array_values(array_unique(array_column($variants, $dimension . '_label')));
            if ($labels === ['']) continue;
            ?>
            <fieldset>
                <legend><?= az_h($label) ?></legend>
                <div class="azh-variant-buttons">
                <?php foreach ($labels as $value):
                    $hex = '';
                    if ($dimension === 'color') {
                        foreach ($variants as $variant) {
                            if ($variant['color_label'] === $value && !empty($variant['color_hex'])) {
                                $hex = $variant['color_hex'];
                                break;
                            }
                        }
                    }
                    ?>
                    <button type="button" class="azh-variant-choice" data-variant-<?= $dimension ?>="<?= az_h($value) ?>" aria-pressed="false">
                        <?php if ($hex !== ''): ?><span class="azh-color-swatch" style="--swatch-color:<?= az_h($hex) ?>" aria-hidden="true"></span><?php endif; ?>
                        <span><?= az_h($value !== '' ? $value : ($dimension === 'size' ? 'One size' : 'Original')) ?></span>
                        <small data-choice-stock></small>
                    </button>
                <?php endforeach; ?>
                </div>
            </fieldset>
        <?php endforeach; ?>
        </div>
        <p class="azh-store-wide azh-variant-status" data-variant-status role="status" hidden></p>
        <label>Quantity<input name="quantity" type="number" min="1" max="99" value="1" required></label>
        <button class="azh-store-button azh-store-button-primary" type="submit" data-variant-add<?= $product['fulfillment']['inStock'] ? '' : ' disabled' ?>>Add selected option to cart</button>
    </form>
    <?php $guide = az_variant_size_guide($product['id']); ?>
    <?php if ($guide !== ''): ?>
        <details class="azh-variant-size-guide"><summary>Size guide</summary><p><?= nl2br(az_h($guide)) ?></p></details>
    <?php endif;
}
