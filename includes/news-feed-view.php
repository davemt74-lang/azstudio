<?php
declare(strict_types=1);
require_once __DIR__ . '/creative-card-links.php';
require_once __DIR__ . '/watch-views.php';
require_once __DIR__ . '/post-deletion.php';

function az_render_post_menu(array $post, array $viewer, string $return = 'feed'): void
{
    $canDelete = az_can_delete_post($viewer, $post['origin'], (int)$post['ownerId']);
    $url = $post['url'] ?? null;
    if (!$canDelete && !$url) return;
    ?>
    <details class="azh-post-menu">
      <summary aria-label="Post options"><span aria-hidden="true">⋯</span></summary>
      <div class="azh-post-menu-actions">
        <?php if ($url): ?><a href="<?= az_h($url) ?>"><?= az_h($post['linkLabel'] ?? 'Open post') ?></a><?php endif; ?>
        <?php if ($canDelete): ?>
          <a class="azh-post-delete-link" href="<?= az_h(az_url('post-delete.php?' . http_build_query([
              'origin' => $post['origin'], 'id' => $post['id'], 'revision' => $post['revision'], 'returnTo' => $return,
          ]))) ?>">Delete post</a>
        <?php endif; ?>
      </div>
    </details>
    <?php
}

function az_render_feed_post(array $post, array $viewer, bool $profile = false): void
{
    $heading = $profile ? 'h3' : 'h2';
    $post['linkLabel'] = $post['product'] ? 'Open shop listing' : match ($post['origin']) {
        'club' => 'Open Creator Club', 'news' => 'Open post', 'promotion' => 'Open shop offer', 'card_campaign' => 'Open card campaign', default => 'Open video',
    };
    ?>
    <article class="azh-feed-card" data-post-id="<?= az_h($post['id']) ?>" data-post-key="<?= az_h($post['origin'] . '/' . $post['id']) ?>">
      <div class="azh-news-meta">
        <span class="azh-feed-source" data-module="<?= az_h($post['module']) ?>"><?= az_h($post['moduleLabel']) ?></span>
        <?php if (in_array($post['origin'],['club','card_campaign'],true) && !$profile): ?><a class="azh-feed-author" href="<?= az_h($post['profileUrl']) ?>"><?= az_h($post['credit']) ?></a><?php else: ?><span><?= az_h($post['credit']) ?></span><?php endif; ?>
        <time datetime="<?= az_h($post['publishedAt']) ?>"><?= az_h(az_watch_date($post['publishedAt'])) ?></time>
        <?php az_render_post_menu($post, $viewer, $profile ? 'profile' : 'feed'); ?>
      </div>
      <?php if ($post['title'] !== ''): ?><<?= $heading ?>><a href="<?= az_h($post['url']) ?>"><?= az_h($post['title']) ?></a></<?= $heading ?>><?php endif; ?>
      <?php if ($post['origin'] === 'club'): ?><p class="azh-feed-audience"><?= az_h($post['audienceLabel']) ?></p><?php endif; ?>
      <?php if ($post['excerpt'] !== ''): ?><p class="azh-feed-excerpt"><?= az_h($post['excerpt']) ?></p><?php endif; ?>
      <?php if ($post['origin'] === 'news' && $post['kind'] === 'card') az_render_news_post_card($post['id'], $viewer); ?>
      <?php if ($post['mediaUrl']): ?>
        <div class="watch-player azh-feed-player"><video controls playsinline preload="none" src="<?= az_h($post['mediaUrl']) ?>"<?= $post['coverUrl'] ? ' poster="' . az_h($post['coverUrl']) . '"' : '' ?><?php if (in_array($post['origin'], ['production', 'creator'], true)): ?> data-engagement-kind="<?= az_h($post['origin']) ?>" data-engagement-id="<?= az_h($post['id']) ?>" data-engagement-csrf="<?= az_h(az_csrf_token()) ?>"<?php endif; ?> aria-label="<?= az_h($post['title'] ?: 'Post video') ?>"></video></div>
      <?php elseif ($post['coverUrl']): ?>
        <a class="azh-feed-cover-link" href="<?= az_h($post['url']) ?>"><img class="azh-news-cover" src="<?= az_h($post['coverUrl']) ?>" alt="<?= az_h($post['coverAlt'] ?: $post['title']) ?>" loading="lazy"></a>
      <?php endif; ?>
      <?php if ($post['product']): ?><div class="azh-feed-product"><strong><?= az_h($post['product']['title']) ?></strong><span>$<?= number_format($post['product']['priceCents'] / 100, 2) ?> USD</span></div><?php endif; ?>
      <div class="azh-feed-card-foot"><a href="<?= az_h($post['url']) ?>"><?= $post['product'] ? 'View product' : ($post['origin'] === 'club' ? 'Visit club' : ($post['origin'] === 'news' ? 'Open post' : (in_array($post['origin'],['promotion','card_campaign'],true)?'Shop offer':'Open video'))) ?></a><?php if ($post['mediaUrl'] && $post['durationMs'] > 0): ?><span><?= az_h(az_watch_duration($post['durationMs'])) ?></span><?php endif; ?></div>
      <?php if ($post['origin'] === 'club') az_render_creative_club_card($post['id'], $viewer); ?>
      <?php az_render_feed_engagement($post['origin'], $post['id'], $viewer); ?>
    </article>
    <?php
}
