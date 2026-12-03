<?php
declare(strict_types=1);
function az_render_review_cards(array $listing): void
{
    ?><div class="azh-review-list" data-store-append-list><?php foreach($listing['items']as$review):?><article class="azh-review-card" data-store-item="<?=az_h($review['id'])?>"><p class="azh-review-stars" aria-label="<?=(int)$review['rating']?> out of 5 stars"><?=str_repeat('★',(int)$review['rating']).str_repeat('☆',5-(int)$review['rating'])?></p><?php if($review['title']!==''):?><h3><?=az_h($review['title'])?></h3><?php endif;?><p><?=nl2br(az_h($review['body']))?></p><p class="azh-review-byline"><?=az_h($review['public_name'])?> · <span class="azh-review-verified">Verified purchase</span></p></article><?php endforeach;?></div><?php
}
function az_render_product_reviews(array $product): void
{
    if(az_schema_version(az_db())<73)return;$listing=az_reviews_public($product['id'],1,3);
    ?><section class="azh-reviews" id="product-reviews"><div class="azh-review-heading"><div><p class="azh-review-eyebrow">FROM OUR CUSTOMERS</p><h2>Product reviews</h2><p><?=$listing['total']?number_format($listing['average'],1).' / 5 · '.$listing['total'].' verified '.($listing['total']===1?'review':'reviews'):'No published reviews yet.'?></p></div><a class="azh-store-button" href="<?=az_h(az_url('shop-reviews.php?product='.$product['id']))?>">Read or write a review</a></div><?php az_render_review_cards($listing);?></section><?php
}
