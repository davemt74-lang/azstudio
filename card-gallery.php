<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/shop-store-view.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
$viewer = az_current_user();
$gallery = null;
try {
    if (!az_is_installed()) throw new AzHttpError(404,'Gallery unavailable.','creative_missing');
    $owner = az_integer($_GET['user']??0,1,PHP_INT_MAX,'Creator');
    $page = az_integer($_GET['page']??1,1,100000,'Page');
    $collection = az_text($_GET['collection']??'',32,'Collection');
    $gallery = az_creative_public_gallery($owner,$viewer,$collection,$page);
} catch (AzHttpError $error) {
    http_response_code($error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    http_response_code(503);
}
$title = $gallery ? $gallery['displayName'] : 'Gallery unavailable';
az_shop_page_start($title,$viewer,'user');
?>
<link rel="stylesheet" href="assets/stillroom/library.css?v=1">
<section class="azh-public-gallery" style="--gallery-accent:<?=az_h($gallery ? AZ_CREATIVE_GALLERY_THEMES[$gallery['theme']] : AZ_CREATIVE_GALLERY_THEMES['rose'])?>">
<?php if (!$gallery): ?>
    <h1>Gallery unavailable</h1><p>This gallery is not shared with your current account.</p>
    <a class="library-button secondary" href="<?=az_h(az_url('shop.php'))?>">Browse AZHottie</a>
<?php else: ?>
    <header class="gallery-hero">
      <?php if ($cover=$gallery['coverCard']): ?><img class="gallery-cover" src="<?=az_h(az_url($cover['cover']))?>" alt="" width="200" height="280"><?php endif; ?>
      <div><p style="margin:0 0 6px">AZHottie · Card gallery</p><h1><?=az_h($gallery['displayName'])?></h1>
        <?php if ($gallery['bio']!==''): ?><p class="gallery-description"><?=az_h($gallery['bio'])?></p><?php endif; ?>
        <div class="library-actions">
          <a class="library-button secondary" href="<?=az_h(az_url('user.php?id='.$owner))?>">Creator profile</a>
          <?php if ($viewer&&(int)$viewer['id']===$owner): ?><a class="library-button secondary" href="<?=az_h(az_url('creative-library.php?view=gallery'))?>">Manage gallery</a><?php endif; ?>
        </div>
      </div>
    </header>
    <?php if ($gallery['collections']): ?>
      <nav class="gallery-collections" aria-label="Card collections">
        <a href="<?=az_h($gallery['url'])?>"<?=$collection===''?' aria-current="page"':''?>>All cards</a>
        <?php foreach($gallery['collections'] as $group): ?><a href="<?=az_h($group['url'])?>"<?=$collection===$group['id']?' aria-current="page"':''?>><?=az_h($group['name'])?></a><?php endforeach; ?>
      </nav>
    <?php endif; ?>
    <?php if ($group=$gallery['selected']): ?><h2><?=az_h($group['name'])?></h2><p class="gallery-description"><?=az_h($group['description'])?></p><?php endif; ?>
    <?php if ($gallery['cards']): ?>
      <div class="gallery-card-grid" aria-label="Published cards">
        <?php foreach($gallery['cards'] as $card): ?>
          <a class="gallery-card-link" href="<?=az_h(az_url($card['url']))?>"><img src="<?=az_h(az_url($card['cover']))?>" loading="lazy" alt="" width="200" height="280"><strong><?=az_h($card['name'])?></strong></a>
        <?php endforeach;?>
      </div>
    <?php else: ?><p>No published cards on this page.</p><?php endif; ?>
    <?php if ($page>1 || $gallery['hasMore']): $base=$gallery['url'].($collection!==''?'&collection='.$collection:''); ?>
      <nav class="gallery-pages" aria-label="Gallery pages">
        <?php if ($page>1):?><a href="<?=az_h($base.'&page='.($page-1))?>">Previous cards</a><?php endif; ?>
        <?php if ($gallery['hasMore']):?><a href="<?=az_h($base.'&page='.($page+1))?>">More cards</a><?php endif; ?>
      </nav>
    <?php endif; ?>
<?php endif; ?>
</section>
<?php az_shop_page_end(); ?>
