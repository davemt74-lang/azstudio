<?php
declare(strict_types=1);

function az_render_creative_club_card(string $postId, array $viewer): void
{
    $card = az_creative_club_card($postId, $viewer);
    if (!$card) return;
    ?><p><a class="club-text-link" href="<?= az_h(az_url($card['url'])) ?>"><?= az_h($card['name']) ?> · View card</a></p><?php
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
