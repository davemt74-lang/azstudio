<?php
declare(strict_types=1);

function az_render_feed_engagement(string $origin, string $postId, ?array $viewer): void
{
    if (!$viewer || !az_valid_id($postId)) return;
    $key = $origin . '-' . $postId;
    ?>
    <section class="azh-engagement" data-post-engagement data-origin="<?= az_h($origin) ?>" data-post-id="<?= az_h($postId) ?>" data-csrf="<?= az_h(az_csrf_token()) ?>" aria-label="Post discussion">
      <div class="azh-engagement-bar">
        <button type="button" class="azh-like-button" data-like aria-pressed="false" disabled><span data-like-label>Like</span><span data-like-count aria-label="Likes">0</span></button>
        <span class="azh-comment-total"><span data-comment-count>0</span><span data-comment-noun> comments</span></span>
        <button type="button" class="azh-engagement-link" data-engagement-retry hidden>Retry</button>
      </div>
      <p class="azh-engagement-status" data-engagement-status role="status" aria-live="polite"></p>
      <details class="azh-discussion" data-discussion>
        <summary>Comments &amp; replies</summary>
        <div class="azh-comment-list" data-comments></div>
        <button type="button" class="azh-engagement-link" data-comments-more hidden>Load more comments</button>
        <form class="azh-comment-compose" data-comment-compose>
          <div class="azh-comment-context" data-compose-context hidden><span></span><button type="button" data-compose-cancel>Cancel</button></div>
          <label for="comment-<?= az_h($key) ?>">Your comment</label>
          <textarea id="comment-<?= az_h($key) ?>" name="body" rows="2" maxlength="2000" placeholder="Join the conversation…" required></textarea>
          <button type="submit" data-comment-send>Post comment</button>
        </form>
      </details>
      <noscript><p>Enable JavaScript to like posts and join the discussion.</p></noscript>
    </section>
    <?php
}
