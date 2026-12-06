<?php
declare(strict_types=1);
require_once __DIR__ . '/creative-card-commerce.php';

function az_render_creative_club_card(string $postId, array $viewer, bool $showShop = true): void
{
    $attachment = az_post_card_attachment(az_db(), 'club', $postId);
    if ($attachment) {
        try { $post = az_creator_club_post_row($postId, $viewer); }
        catch (AzHttpError $error) { if ($error->status === 404) return; throw $error; }
        if ((int)$attachment['owner_id'] !== (int)$post['creator_id']) return;
        az_render_post_card_frame('creator-card.php?origin=club&post=' . $postId, $attachment['name']);
        if ($showShop && az_card_post_published($post)) {
            az_render_card_shop_offer(az_card_shop_attachment_offer($attachment));
            az_render_digital_attachment_offer($attachment);
        }
        return;
    }
    $card = az_creative_club_card($postId, $viewer);
    if (!$card) return;
    az_render_post_card_frame($card['url'] . '&embed=1', $card['name']);
    ?><p><a class="club-text-link" href="<?= az_h(az_url($card['url'])) ?>"><?= az_h($card['name']) ?> · View card</a></p><?php
    // Older Club posts publish their card directly instead of using a post snapshot.
    if ($showShop) {
        try {
            $post = az_creator_club_post_row($postId, $viewer);
            if (!az_card_post_published($post)) return;
            $published = az_creative_card($card['id'], $viewer);
            if ($published['post_id'] === $postId && (int)$published['owner_id'] === (int)$post['creator_id']) {
                az_render_card_shop_offer(az_card_shop_offer($published['card_id'], (int)$published['draft_revision'],
                    (int)$published['owner_id'], $published['content']['size'], $published['content']['faces']));
                az_render_digital_shop_offer(az_digital_listing_for_card($published['card_id'],(int)$published['draft_revision'],
                    (int)$published['owner_id'],$published['content']['faces'],$published['content']['size']));
            }
        } catch (AzHttpError $error) {
            if ($error->status !== 404) az_log_exception($error);
        } catch (Throwable $error) { az_log_exception($error); }
    }
}

function az_card_post_published(array $post): bool
{
    return $post['state'] === 'approved' && (int)$post['rights_confirmed'] === 1
        && !empty($post['published_at']) && $post['published_at'] <= az_now();
}

function az_render_news_post_card(string $postId, array $viewer, bool $preview = false): void
{
    try { $attachment = az_post_card_view('news', $postId, $viewer, $preview); }
    catch (AzHttpError $error) { if ($error->status === 404) return; throw $error; }
    az_render_post_card_frame('creator-card.php?origin=news&post=' . $postId . ($preview ? '&preview=1' : ''), $attachment['name']);
    if (!$preview) {
        az_render_card_shop_offer(az_card_shop_attachment_offer($attachment));
        az_render_digital_attachment_offer($attachment);
    }
}

function az_render_post_card_frame(string $path, string $name): void
{
    ?><iframe class="azh-post-card-frame" data-post-card-view loading="lazy" title="<?= az_h('3D card · ' . $name) ?>" src="<?= az_h(az_url($path)) ?>"></iframe><?php
}

function az_render_post_card_selection(?array $card = null): void
{
    ?><div class="azh-post-card-selection" data-post-card>
        <input type="hidden" name="card_id" value="<?= az_h($card['card_id'] ?? '') ?>">
        <input type="hidden" name="card_revision" value="<?= (int)($card['card_revision'] ?? 0) ?>">
        <button type="button" class="azh-post-card-button" data-post-card-open><?= $card ? 'Change card' : 'Choose Card' ?></button>
        <span data-post-card-selected role="status"><?= az_h($card['name'] ?? '') ?></span>
        <button type="button" class="azh-post-card-button" data-post-card-remove<?= empty($card['card_id']) ? ' hidden' : '' ?>>Remove card</button>
    </div><?php
    ?><p class="azh-post-card-help">If this exact saved design has an approved, available Shop listing, published posts show its price and purchase link automatically. Other cards are shared as showcases. The Shop listing is public even when a post is restricted to Club members.</p><?php
}

function az_render_post_card_picker(): void
{
    ?><dialog class="azh-post-card-picker" id="azh-post-card-picker" aria-labelledby="azh-post-card-title">
        <header><h2 id="azh-post-card-title">Choose from My Cards</h2><button type="button" class="azh-post-card-button" data-post-card-close>Cancel</button></header>
        <p role="status" data-post-card-status></p>
        <div class="azh-post-card-grid" data-post-card-list></div>
        <button type="button" class="azh-post-card-button" data-post-card-more hidden>Load more cards</button>
        <a href="creative-studio.php?tool=cards" target="_blank" rel="noopener" data-post-card-library hidden>Open My Cards</a>
    </dialog><script type="module" src="assets/post-card-picker.js?v=1.75.0"></script><?php
}

function az_render_creative_card_grid(array $cards): void
{
    ?><div class="azh-creative-card-grid">
    <?php foreach ($cards as $card): ?>
        <a href="<?= az_h(az_url($card['url'])) ?>">
            <img src="<?= az_h(az_url($card['cover'])) ?>" alt="" loading="lazy">
            <span><?= az_h($card['name']) ?></span>
            <?php if($offer=az_digital_listing_for_card($card['id'])): ?><small>Digital greeting · $<?= number_format($offer['priceCents']/100,2) ?></small><?php endif; ?>
        </a>
    <?php endforeach; ?>
    </div><?php
}

function az_render_digital_attachment_offer(array $attachment): void
{
    $faces=[];
    foreach(['front','left','right','back'] as $side)$faces[$side]=$attachment[$side.'_asset']??null;
    az_render_digital_shop_offer(az_digital_listing_for_card($attachment['card_id'],(int)$attachment['card_revision'],
        (int)$attachment['owner_id'],$faces,$attachment['print_size']));
}
function az_render_digital_shop_offer(?array $product): void
{
    if(!$product||empty($product['digitalEdition']))return;
    ?><div class="azh-card-shop-offer" data-digital-shop-offer role="group" aria-label="Digital card">
      <div class="azh-card-shop-info"><span class="azh-card-shop-label">Digital greeting</span><strong><?= az_h($product['title']) ?></strong>
      <span class="azh-card-shop-price">$<?= number_format($product['priceCents']/100,2) ?> USD</span><span class="azh-card-shop-availability">Personalized share link · No shipping</span></div>
      <a class="azh-card-shop-action<?= $product['stripeReady']?' is-buyable':'' ?>" href="<?= az_h(az_url('shop-product.php?id='.$product['id'].'&digitalEdition='.$product['digitalEdition'])) ?>"><?= $product['stripeReady']?'Personalize digital card':'View in Shop' ?></a>
    </div><?php
}
