<?php
declare(strict_types=1);
require_once __DIR__.'/shop-store-view.php';

function az_card_campaign_headers(): void
{
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
}
function az_card_campaign_error(Throwable $e): string
{
    if($e instanceof AzHttpError){http_response_code($e->status);return $e->getMessage();}
    az_log_exception($e);http_response_code(503);return 'Card campaigns are temporarily unavailable. Please retry shortly.';
}
function az_card_campaign_time(int $epoch,string $zone,bool $input=false): string
{
    return (new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone($zone))->format($input?'Y-m-d\TH:i':'M j, Y · g:i a T');
}
function az_card_campaign_status(array $c): string
{
    if($c['state']!=='approved')return ucfirst($c['state']);
    return time()<(int)$c['starts_epoch']?'Scheduled':(time()>=(int)$c['ends_epoch']?'Window ended':'Active');
}
function az_card_campaign_url(array $c,string $source='campaign'): string
{
    return 'card-campaign.php?'.http_build_query(['id'=>$c['id'],'from'=>$source]);
}
function az_card_campaign_product_url(array $p,string $source='profile',?string $campaign=null): string
{
    $query=['id'=>$p['id'],'cardFrom'=>$source];if($campaign)$query['cardCampaign']=$campaign;
    if($id=az_print_product_edition_id($p))$query['printEdition']=$id;
    if(!empty($p['digitalEdition']))$query['digitalEdition']=$p['digitalEdition'];
    return 'shop-product.php?'.http_build_query($query);
}
function az_render_card_campaign_notice(array $p,bool $compact=false): void
{
    $c=$p['cardCampaign']??null;if(!$c||(!$c['id']&&!$c['message']))return;
    ?><div class="az-card-launch-note" data-card-launch><strong><?= az_h($c['title']??'Card launch') ?></strong>
    <?php if($c['message']): ?><p><?= az_h($c['message']) ?></p><?php endif; ?>
    <?php if($c['kind']==='presale'&&$c['dispatchDate']): ?><p>Pre-sale · Estimated dispatch <?= az_h($c['dispatchDate']) ?>.<?= $compact?'':' Payment is collected at checkout; the card is printed or prepared for later fulfillment.' ?></p><?php endif; ?>
    <?php if($c['remaining']!==null): ?><p><?= (int)$c['remaining'] ?> of <?= (int)$c['quantityCap'] ?> campaign copies remaining<?= $c['mode']==='test'?' (test mode)':'' ?>.</p><?php endif; ?>
    <?php if(!$compact&&$c['id']&&$c['title']): ?><p><a href="card-campaign.php?id=<?= az_h($c['id']) ?>">View the campaign</a><?php if($c['creatorId']&&!$c['available']): ?> · <a href="creator-club.php?creator=<?= (int)$c['creatorId'] ?>">Creator Club</a><?php endif; ?></p><?php endif; ?></div><?php
}
function az_render_card_campaign_teasers(array $rows,string $source='profile'): void
{
    if(!$rows)return;
    ?><div class="az-card-campaign-grid" data-card-campaign-list>
    <?php foreach($rows as $c): ?><article class="az-card-campaign-tile" data-card-campaign="<?= az_h($c['id']) ?>"><p class="az-card-campaign-label"><?= az_h(AZ_CARD_CAMPAIGN_KINDS[$c['kind']]) ?> · <?= az_h(az_card_campaign_status($c)) ?></p>
    <h3><a href="<?= az_h(az_card_campaign_url($c,$source)) ?>"><?= az_h($c['title']) ?></a></h3>
    <?php if($c['available']): ?><p><?= az_h(mb_safe_trim($c['description'],220)) ?></p><?php else: ?><p><?= (int)$c['starts_epoch']>time()?'Starts ':'Club access · ' ?><?= az_h(az_card_campaign_time((int)$c['starts_epoch'],$c['zone'])) ?></p><?php endif; ?>
    <p>Until <?= az_h(az_card_campaign_time((int)$c['ends_epoch'],$c['zone'])) ?></p>
    <a class="azh-store-button" href="<?= az_h(az_card_campaign_url($c,$source)) ?>"><?= $c['available']?'Explore collection':'View launch details' ?></a></article><?php endforeach; ?></div><?php
}
function az_render_card_campaign_product(array $p,string $source,?string $campaign=null,?array $item=null): void
{
    $href=az_card_campaign_product_url($p,$source,$campaign);
    ?><article class="az-card-campaign-product" data-card-shop-product="<?= az_h($p['id']) ?>"><a class="az-card-campaign-cover" href="<?= az_h($href) ?>">
    <?php if($p['images']): ?><img src="<?= az_h($p['images'][0]['src']) ?>" alt="<?= az_h($p['images'][0]['alt']) ?>" loading="lazy"><?php else: ?><span>Card preview</span><?php endif; ?></a>
    <div><p class="az-card-campaign-label"><?= !empty($p['digitalEdition'])?'DIGITAL GREETING':'PRINTED CARD' ?></p><h3><a href="<?= az_h($href) ?>"><?= az_h($p['title']) ?></a></h3>
    <?php az_sale_badge($p); ?><p><strong>$<?= number_format($p['priceCents']/100,2) ?></strong> USD</p>
    <?php az_render_card_campaign_notice($p,true); ?>
    <?php if(empty($p['cardCampaign'])&&!$p['fulfillment']['inStock']): ?><p>Currently out of stock</p><?php endif; ?>
    <a class="azh-store-button" href="<?= az_h($href) ?>">View card in 3D</a>
    <?php if(!empty($item['reward_id'])): ?><p><a href="club-digital-card.php?id=<?= az_h($item['reward_id']) ?>">Claim included Club greeting</a></p><?php endif; ?></div></article><?php
}
function az_card_campaign_form_identity(array $c): void
{
    ?><input type="hidden" name="id" value="<?= az_h($c['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$c['revision'] ?>"><?php
}
