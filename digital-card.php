<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; frame-src https://www.youtube-nocookie.com https://player.vimeo.com; media-src 'self' https:; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
try {
    if (!az_is_installed()) throw new AzHttpError(404,'Digital card unavailable.','creative_missing');
    $purchased=isset($_GET['delivery']);
    $id=az_creative_project_id($purchased?$_GET['delivery']:($_GET['id']??null));
    $parameter=$purchased?'delivery':'greeting';
    $result=$purchased?az_digital_delivery_public($id):az_creative_digital_public($id,az_current_user());
    $card=$result['card'];
    $greeting=$result['greeting'];
    $faces=[];
    foreach(['front','left','right','back'] as $side) {
        $faces[$side]=az_url('creative-media.php?'.$parameter.'='.$id.'&face='.$side.'&v='.$card['version_id']);
    }
    $view=['name'=>$card['name'],'size'=>$card['content']['size'],'defaultView'=>'front',
        'faces'=>$faces,'hotspots'=>$card['content']['hotspots'],'protectedVideos'=>!az_creative_card_is_unlocked($card),
        'clipEndpoint'=>az_url('creative-card-video.php?'.$parameter.'='.$id),
        'greeting'=>['recipient'=>$greeting['recipient'],'sender'=>$greeting['sender'],'message'=>$greeting['message'],'animation'=>$greeting['animation']]];
    $links=$purchased&&$greeting['mode']==='test'?'<p class="studio-public-links">Test digital greeting · No live purchase.</p>':'';
    // New gifting tools are optional; legacy and purchased viewers still load
    // when the host has not yet initialized their separate tables.
    if($purchased&&az_gift_ready(az_db())){
        $links.='<nav class="studio-public-links" aria-label="Optional greeting response"><a class="button" href="'.az_h(az_url('digital-card-thanks.php?delivery='.$id)).'">Thank the sender</a></nav>';
    }
    echo strtr(file_get_contents(__DIR__.'/assets/stillroom/card-viewer.html'),[
        '__PROFILE_DATA__'=>json_encode($view,JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_UNESCAPED_SLASHES),
        '<!--CARD_LINKS-->'=>$links,
    ]);
} catch (Throwable $error) {
    if (!$error instanceof AzHttpError) az_log_exception($error);
    http_response_code($error instanceof AzHttpError ? $error->status : 503);
    ?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Digital card unavailable · AZHottie</title><style>body{max-width:36rem;margin:12vh auto;padding:20px;font:16px system-ui,sans-serif;background:#fcfafb;color:#37252f}</style><main><h1>Digital card unavailable</h1><p>This greeting link is no longer available.</p><p><a href="<?=az_h(az_url('shop.php'))?>">Browse AZHottie</a></p></main></html><?php
}
