<?php
declare(strict_types=1);

function az_render_shop_badge_editor(array $config, string $photo = ''): void
{
    $select = static function(string $name, string $label, array $options, mixed $value): void {
        ?><label><?= az_h($label) ?><select name="<?= az_h($name) ?>" aria-label="<?= az_h($label) ?>"><?php foreach ($options as $key => $text): ?><option value="<?= az_h($key) ?>"<?= $value === $key ? ' selected' : '' ?>><?= az_h($text) ?></option><?php endforeach; ?></select></label><?php
    };
    ?><fieldset class="azh-badge-editor azh-store-wide" data-badge-editor data-badge-labels="<?= az_h(json_encode(az_shop_badge_types(), JSON_THROW_ON_ERROR)) ?>">
<legend>Product tags &amp; badges</legend><p>Add up to three labels to product photos. Choose a shape and color for each label.</p>
<div class="azh-badge-editor-top"><div class="azh-badge-editor-settings">
<?php $select('badges[position]', 'Badge corner', ['top-left'=>'Top left','top-right'=>'Top right','bottom-left'=>'Bottom left','bottom-right'=>'Bottom right'], $config['position']); ?>
<?php $select('badges[size]', 'Badge size', ['small'=>'Small','medium'=>'Regular','large'=>'Large'], $config['size']); ?>
<?php $select('badges[saleMode]', 'Automatic sale badge', ['savings'=>'Show Save %','sale'=>'Show On Sale','hidden'=>'Hide sale badge'], $config['saleMode']); ?>
<?php $select('badges[saleShape]', 'Sale badge shape', az_shop_badge_shapes(), $config['saleShape']); ?>
<?php $select('badges[saleColor]', 'Sale badge color', az_shop_badge_colors(), $config['saleColor']); ?>
<p class="azh-badge-editor-help">Sale badges appear only during an active promotion. Savings are calculated from actual prices; options with different discounts show “Up to”.</p>
</div><div><div class="azh-badge-preview" data-badge-preview><?php if ($photo !== ''): ?><img src="<?= az_h($photo) ?>" alt="Product badge style preview"><?php else: ?><span class="azh-badge-preview-wordmark" aria-hidden="true">AZHOTTIE.</span><?php endif; ?><?php az_render_shop_badges(['checkoutMode'=>'stripe','regularPriceCents'=>10000,'priceCents'=>8000,'sale'=>['title'=>'Style preview']], $config); ?></div><p class="azh-badge-editor-help">Style preview. The sale example uses 20%; your shop uses the current promotion.</p></div></div>
<div class="azh-badge-editor-rows">
<?php for ($i = 0; $i < 3; $i++): $item = $config['items'][$i] ?? ['type'=>'none','text'=>'','shape'=>'pill','color'=>'rose']; $number = $i + 1; ?>
<div class="azh-badge-editor-row" data-badge-row><div class="azh-badge-editor-row-heading"><strong>Badge <?= $number ?></strong><button type="button" class="azh-store-button" data-badge-remove aria-label="Remove badge <?= $number ?>">Remove badge</button></div><div class="azh-badge-editor-fields">
<?php $select('badges[items]['.$i.'][type]', 'Badge '.$number.' label', az_shop_badge_types(), $item['type']); ?>
<label>Badge <?= $number ?> custom text<input name="badges[items][<?= $i ?>][text]" aria-label="Badge <?= $number ?> custom text" maxlength="28" value="<?= az_h($item['text']) ?>" placeholder="Your badge label"></label>
<?php $select('badges[items]['.$i.'][shape]', 'Badge '.$number.' shape', az_shop_badge_shapes(), $item['shape']); ?>
<?php $select('badges[items]['.$i.'][color]', 'Badge '.$number.' color', az_shop_badge_colors(), $item['color']); ?>
</div></div><?php endfor; ?></div>
<button type="button" class="azh-store-button" data-badge-add>Add badge</button>
</fieldset><?php
}
