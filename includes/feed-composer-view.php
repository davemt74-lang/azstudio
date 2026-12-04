<?php
declare(strict_types=1);
require_once __DIR__ . '/news-composer-view.php';
require_once __DIR__ . '/creator-club-view.php';

function az_render_feed_composer(array $user): void
{
    $studio = az_has_role($user, 'admin');
    $club = az_has_role($user, 'model');
    $owner = (int)$user['id'];
    ?>
    <dialog class="azh-feed-composer" id="azh-feed-composer" aria-labelledby="azh-feed-composer-title">
      <header>
        <h2 id="azh-feed-composer-title">Create post</h2>
        <button type="button" class="azh-news-button azh-news-button-quiet" data-close-feed-composer>Close</button>
      </header>
      <div class="azh-feed-composer-body">
        <?php if ($studio && $club): ?>
          <label class="azh-composer-field">Post to
            <select data-feed-composer-destination>
              <option value="studio">AZHottie Studio</option><option value="club">My Creator Club</option>
            </select>
          </label>
        <?php endif; ?>
        <?php if ($studio): ?>
          <div data-feed-composer-pane="studio"><?php az_render_news_composer($owner, az_news_composer_default(), [], true); ?></div>
        <?php endif; ?>
        <?php if ($club): ?>
          <div data-feed-composer-pane="club"<?= $studio ? ' hidden' : '' ?>>
            <form class="club-form" action="creator-club-action.php" method="post" enctype="multipart/form-data" data-club-form data-club-editor>
              <?php az_creator_club_form_hidden('postSave', $owner, null, 'feed');
              az_creator_club_post_fields(az_creator_club_tiers($owner, true), az_personal_media_list($owner));
              az_creator_club_post_actions(); ?>
            </form>
          </div>
        <?php endif; ?>
      </div>
    </dialog>
    <?php if (az_post_cards_ready(az_db())) az_render_post_card_picker(); ?>
    <?php if ($studio): ?><script type="module" src="assets/post-composer.js?v=1.77.0"></script><?php endif; ?>
    <?php if ($club): ?><script type="module" src="assets/creator-club.js?v=1.75.0"></script><?php endif; ?>
    <?php
}
