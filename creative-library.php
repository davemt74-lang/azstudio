<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
$user = az_require_roles(['model','professional','editor','admin']);
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
$view = ($_GET['view'] ?? '') === 'digital' ? 'digital' : 'gallery';
az_shop_page_start($view === 'digital' ? 'Digital cards' : 'Public card gallery', $user, 'creative-studio', true);
?>
<link rel="stylesheet" href="assets/stillroom/library.css?v=1">
<div class="azh-creative-library" id="creative-library-manager" data-view="<?= az_h($view) ?>">
  <div class="library-header">
    <div>
      <h1><?= $view === 'digital' ? 'Digital cards' : 'Public card gallery' ?></h1>
      <p><?= $view === 'digital' ? 'Create and manage personalized animated greetings using your public cards.' : 'Make a gallery of your published cards with its own theme and shareable collections.' ?></p>
    </div>
    <div class="library-actions"><a class="library-button secondary" href="digital-card-store.php">Digital card store</a><a class="library-button secondary" href="<?= az_h(az_url('creative-studio.php?tool=cards')) ?>">My Cards</a>
      <a class="library-button secondary" href="?view=<?= $view === 'digital' ? 'gallery' : 'digital' ?>"><?= $view === 'digital' ? 'Public gallery' : 'Digital cards' ?></a></div>
  </div>
  <p role="status" id="library-status">Opening your library…</p>
  <button type="button" id="library-retry" class="secondary" hidden>Try again</button>
<?php if ($view === 'gallery'): ?>
  <section class="library-panel" id="gallery-settings-panel" hidden>
    <h2>Gallery appearance</h2>
    <form id="gallery-settings">
      <label>Display name <input id="gallery-name" maxlength="80" autocomplete="nickname"></label>
      <label>About your gallery <textarea id="gallery-bio" rows="3" maxlength="400"></textarea></label>
      <div class="library-fields">
        <label>Theme <select id="gallery-theme"><?php foreach(AZ_CREATIVE_GALLERY_THEMES as $theme=>$color): ?><option value="<?=az_h($theme)?>"><?=az_h(ucfirst($theme))?></option><?php endforeach; ?></select></label>
        <label>Gallery cover <select id="gallery-cover"><option value="">No cover image</option></select></label>
      </div>
      <label class="library-check"><input type="checkbox" id="gallery-enabled"> Enable my customized gallery</label>
      <p id="gallery-visibility-note"></p>
      <p>Only publicly published cards appear here. This does not change your AZHottie profile privacy, Club access or ordinary published card links.</p>
      <div class="library-actions"><button type="submit" id="gallery-save">Save gallery</button></div>
    </form>
    <div id="gallery-share" hidden>
      <label>Gallery share link <input type="url" id="gallery-url" readonly></label>
      <div class="library-actions" style="margin-top:8px"><button type="button" id="gallery-copy">Copy link</button><a id="gallery-open" class="library-button secondary" target="_blank" rel="noopener">View gallery</a></div>
      <p id="gallery-share-status" role="status"></p>
    </div>
  </section>
  <section id="gallery-groups-panel" class="library-panel" hidden>
    <div class="library-section-title"><h2>Themed collections</h2><button type="button" id="gallery-new-group">New collection</button></div>
    <p id="gallery-group-status" role="status"></p>
    <div id="gallery-group-editor" class="library-panel" hidden>
      <h3 id="gallery-group-heading">New collection</h3>
      <form id="gallery-group-form">
        <label>Name <input id="group-name" maxlength="80" required></label>
        <label>Description <textarea id="group-description" rows="2" maxlength="240"></textarea></label>
        <fieldset style="border:0;padding:0;margin:0;min-width:0"><legend>Published cards</legend><div id="group-card-choices" class="library-card-choices"></div></fieldset>
        <div class="library-actions"><button type="submit" id="group-save">Save collection</button><button type="button" id="group-cancel" class="secondary">Cancel</button></div>
        <p id="group-edit-status" role="status"></p>
      </form>
    </div>
    <div id="gallery-group-list" class="library-items"></div>
  </section>
<?php else: ?>
  <section id="greeting-editor" class="library-panel" hidden>
    <h2 id="greeting-heading">New digital card</h2>
    <form id="greeting-form">
      <label>Published card <select id="greeting-card" required></select></label>
      <p id="greeting-no-cards" hidden>Publish a card with a Public card link from My Cards first. Club-restricted cards cannot be shared as digital greetings.</p>
      <div class="library-fields">
        <label>To <input id="greeting-recipient" maxlength="80" placeholder="Recipient name (optional)" autocomplete="off"></label>
        <label>From <input id="greeting-sender" maxlength="80" placeholder="Your name (optional)" autocomplete="off"></label>
      </div>
      <label>Personal message <textarea id="greeting-message" rows="4" maxlength="2000" placeholder="Write something personal…"></textarea></label>
      <label>Opening animation <select id="greeting-animation"><option value="tap">Open on tap</option><option value="auto">Open automatically</option></select></label>
      <p>Anyone with the greeting link can see the personal message. It is not listed in your public gallery or shop. Republish the same public card to update its artwork. Video passwords still apply. Unpublishing or making a card Club-restricted revokes its greetings.</p>
      <div class="library-actions"><button type="submit" id="greeting-save">Create share link</button><button type="button" id="greeting-cancel" class="secondary" hidden>Cancel edit</button></div>
      <p id="greeting-edit-status" role="status"></p>
    </form>
  </section>
  <section id="greeting-shared" class="library-panel" hidden>
    <h2>Your greeting is ready</h2>
    <label>Greeting link <input type="url" id="greeting-url" readonly></label>
    <div class="library-actions" style="margin-top:8px"><button type="button" id="greeting-copy">Copy link</button><a id="greeting-open" class="library-button secondary" target="_blank" rel="noopener">Preview greeting</a></div>
    <p id="greeting-share-status" role="status"></p>
  </section>
  <section id="greeting-links" class="library-panel" hidden>
    <div class="library-section-title"><h2>Your share links</h2><button type="button" id="greeting-refresh" class="secondary">Refresh</button></div>
    <p id="greeting-list-status" role="status"></p>
    <div id="greeting-list" class="library-items"></div>
    <div class="library-actions" style="margin-top:10px"><button id="greeting-newest" type="button" class="secondary" hidden>Newest links</button><button id="greeting-older" type="button" class="secondary" hidden>Older links</button></div>
  </section>
<?php endif; ?>
</div>
<script src="assets/stillroom/studio-api.js?v=creative-library-1"></script>
<script src="assets/stillroom/library-manager.js?v=1"></script>
<?php az_shop_page_end(true); ?>
