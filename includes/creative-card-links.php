<?php
declare(strict_types=1);

function az_render_creative_club_card(string $postId, array $viewer): void
{
    $attachment = az_post_card_attachment(az_db(), 'club', $postId);
    if ($attachment) {
        try { az_creator_club_post_row($postId, $viewer); }
        catch (AzHttpError $error) { if ($error->status === 404) return; throw $error; }
        az_render_post_card_frame('creator-card.php?origin=club&post=' . $postId, $attachment['name']);
        return;
    }
    $card = az_creative_club_card($postId, $viewer);
    if (!$card) return;
    az_render_post_card_frame($card['url'] . '&embed=1', $card['name']);
    ?><p><a class="club-text-link" href="<?= az_h(az_url($card['url'])) ?>"><?= az_h($card['name']) ?> · View card</a></p><?php
}

function az_render_news_post_card(string $postId, bool $preview = false): void
{
    $attachment = az_post_card_attachment(az_db(), 'news', $postId);
    if ($attachment) {
        az_render_post_card_frame('creator-card.php?origin=news&post=' . $postId . ($preview ? '&preview=1' : ''), $attachment['name']);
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
        </a>
    <?php endforeach; ?>
    </div><?php
}
