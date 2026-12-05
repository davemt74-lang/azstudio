<?php
declare(strict_types=1);
require_once __DIR__ . '/creative-card-links.php';

function az_news_composer_default(): array
{
    return ['id' => az_id(), 'revision' => 0, 'title' => '', 'body' => '', 'summary' => '',
        'state' => 'draft', 'kind' => 'post', 'media_id' => '', 'product_id' => '',
        'cover_storage_name' => null, 'cover_alt' => ''];
}

function az_render_news_composer(int $ownerId, array $form, array $cardFields = [], bool $fromFeed = false): void
{
    $media = az_personal_media_list($ownerId);
    if (!empty($form['media_id']) && !in_array($form['media_id'], array_column($media, 'id'), true)) {
        try { $media[] = az_personal_media_data(az_personal_media_row($form['media_id'], (int)$form['media_owner_id'])); }
        catch (AzHttpError $exception) { /* The saved selection remains visible as unavailable below. */ }
    }
    $choices = array_filter(az_shop_homepage_product_choices(az_db()), static fn(array $product): bool => !$product['demo']);
    $products = array_values(az_news_products(array_column($choices, 'id')));
    if (!empty($form['product_id']) && !in_array($form['product_id'], array_column($products, 'id'), true)) {
        $selected = az_news_product($form['product_id']);
        if ($selected) $products[] = $selected;
    }
    $published = $form['state'] === 'published';
    $cardsReady = az_post_cards_ready(az_db());
    $selection = $form['kind'] === 'card' && (int)$form['revision'] > 0 ? az_post_card_attachment(az_db(), 'news', $form['id']) : null;
    if (is_string($cardFields['card_id'] ?? null) && ($selection['card_id'] ?? '') !== $cardFields['card_id']) {
        $selection = $cardFields['card_id'] === '' ? null : ['card_id' => $cardFields['card_id'],
            'card_revision' => is_string($cardFields['card_revision'] ?? null) ? $cardFields['card_revision'] : 0, 'name' => 'Card selected'];
    }
    $postTypes = ['post' => 'Text', 'photo' => 'Photo', 'video' => 'Video', 'product' => 'Product'];
    if ($cardsReady || $form['kind'] === 'card') $postTypes['card'] = 'Card';
    ?>
    <form class="azh-post-composer" id="azh-post-composer" method="post" action="news-admin.php<?= (int)$form['revision'] > 0 ? '?edit=' . az_h($form['id']) : '' ?>" enctype="multipart/form-data" data-csrf="<?= az_h(az_csrf_token()) ?>"<?= $fromFeed ? ' data-feed-news-composer' : '' ?>>
      <?php if ($fromFeed): ?><input type="hidden" name="returnTo" value="feed"><p class="azh-news-error" data-feed-composer-error role="alert" hidden></p><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>">
      <input type="hidden" name="id" value="<?= az_h($form['id']) ?>">
      <input type="hidden" name="revision" value="<?= az_h((string)$form['revision']) ?>">
      <fieldset class="azh-post-type"><legend>Post type</legend>
        <?php foreach ($postTypes as $kind => $label): ?>
          <label><input type="radio" name="kind" value="<?= $kind ?>"<?= $form['kind'] === $kind ? ' checked' : '' ?>><span><?= $label ?></span></label>
        <?php endforeach; ?>
      </fieldset>
      <label class="azh-composer-field">Your post<textarea name="body" id="post-body" maxlength="6000" rows="6" placeholder="What’s happening at AZHottie?"><?= az_h($form['body']) ?></textarea></label>
      <label class="azh-composer-field">Headline (optional)<input name="title" maxlength="200" value="<?= az_h($form['title']) ?>"></label>
      <section class="azh-composer-attachment" data-post-kind="photo" aria-label="Post photo">
        <label class="azh-composer-field">Add a photo<input type="file" name="cover" accept="image/jpeg,image/png,image/webp"><small>JPG, PNG, or WebP up to 5 MB.</small></label>
        <label class="azh-composer-field">Photo description<input name="cover_alt" maxlength="240" value="<?= az_h($form['cover_alt']) ?>"></label>
        <?php if ($form['cover_storage_name']): ?><img class="azh-composer-photo" src="news-media.php?id=<?= az_h($form['id']) ?>&amp;preview=1&amp;v=<?= (int)$form['revision'] ?>" alt="<?= az_h($form['cover_alt']) ?>"><label class="azh-composer-check"><input type="checkbox" name="remove_cover" value="1"> Remove photo</label><?php endif; ?>
      </section>
      <section class="azh-composer-attachment" data-post-kind="video" aria-label="Post video">
        <label class="azh-composer-field">Choose a video<select name="media_id" id="post-media"><option value="">Choose from your media library</option><?php foreach ($media as $item): ?><option value="<?= az_h($item['id']) ?>"<?= $form['media_id'] === $item['id'] ? ' selected' : '' ?>><?= az_h($item['title']) ?></option><?php endforeach; ?><?php if ($form['media_id'] && !in_array($form['media_id'], array_column($media, 'id'), true)): ?><option value="<?= az_h($form['media_id']) ?>" selected>Saved video is unavailable</option><?php endif; ?></select></label>
        <label class="azh-composer-field">Or upload a video<input type="file" id="post-video-upload" accept="video/mp4,video/webm,video/quicktime,video/ogg"></label>
        <p id="post-upload-status" role="status" aria-live="polite"></p><button class="azh-news-button azh-news-button-quiet" type="button" id="post-upload-retry" hidden>Retry upload</button>
        <a class="azh-news-text-link" href="my-media.php" target="_blank" rel="noopener">Open media library</a>
      </section>
      <section class="azh-composer-attachment" data-post-kind="product" aria-label="Post product">
        <label class="azh-composer-field">Feature a product<select name="product_id"><option value="">Choose a shop product</option><?php foreach ($products as $product): ?><option value="<?= az_h($product['id']) ?>"<?= $form['product_id'] === $product['id'] ? ' selected' : '' ?>><?= az_h($product['title']) ?></option><?php endforeach; ?></select><small>Published product posts link to the current shop listing.</small></label>
      </section>
      <?php if (isset($postTypes['card'])): ?><section class="azh-composer-attachment" data-post-kind="card" aria-label="Post card">
        <?php if ($cardsReady): az_render_post_card_selection($selection); else: ?><p>Card attachments are temporarily unavailable.</p><?php endif; ?>
      </section><?php endif; ?>
      <div class="azh-composer-audience"><span class="azh-feed-source" data-module="news">Studio posts</span><span>Audience · All signed-in members</span></div>
      <div class="azh-post-actions">
        <?php if ($published): ?><button class="azh-news-button" type="submit" name="action" value="save">Update post</button><button class="azh-news-button azh-news-button-quiet" type="submit" name="action" value="unpublish">Unpublish</button><?php else: ?><button class="azh-news-button" type="submit" name="action" value="publish">Post</button><button class="azh-news-button azh-news-button-quiet" type="submit" name="action" value="save">Save draft</button><?php endif; ?>
        <?php if ((int)$form['revision'] > 0): ?><a class="azh-news-text-link" href="feed.php?preview=<?= az_h($form['id']) ?>" target="_blank" rel="noopener">Preview saved post</a><?php endif; ?>
      </div>
    </form>
    <?php
}
