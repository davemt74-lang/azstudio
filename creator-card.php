<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try {
    if (!az_is_installed()) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    $viewer = az_current_user();
    $id = az_creative_project_id($_GET['id'] ?? null);
    $card = az_creative_card($id, $viewer);
} catch (AzHttpError $error) {
    http_response_code($error->status);
    header('X-Robots-Tag: noindex, nofollow');
    ?><!doctype html><html lang="en"><meta charset="utf-8"><title>Card unavailable · AZHottie</title><main><h1>Card unavailable</h1><a href="<?= az_h(az_url('shop.php')) ?>">Browse AZHottie</a></main></html><?php
    exit;
}
if ($card['post_id'] !== null) header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; frame-src https://www.youtube-nocookie.com https://player.vimeo.com; media-src 'self' https:; frame-ancestors 'self'; base-uri 'none'");
$faces = [];
foreach (array_keys($card['content']['faces']) as $side) {
    $faces[$side] = az_url('creative-media.php?card=' . $id . '&face=' . $side . '&v=' . $card['version_id']);
}
$view = [
    'name' => $card['name'], 'size' => $card['content']['size'], 'defaultView' => $card['content']['defaultView'],
    'faces' => $faces, 'hotspots' => $card['content']['hotspots'], 'protectedVideos' => !az_creative_card_is_unlocked($card),
    'clipEndpoint' => az_url('creative-card-video.php?card=' . $id),
];
$shop = '';
if ($card['post_id'] === null) {
    $query = az_db()->prepare('SELECT product_id FROM creative_card_products WHERE card_id=?');
    $query->execute([$id]);
    if ($productId = $query->fetchColumn()) {
        try {
            az_shop_product_available($productId);
            $shop = az_url('shop-product.php?id=' . $productId);
        } catch (AzHttpError $error) {
            if ($error->status !== 404) throw $error;
        }
    }
}
$back = $card['post_id'] !== null ? az_url('creator-club.php?creator=' . $card['owner_id'] . '#club-posts') : az_url('shop.php');
$links = '<nav class="studio-public-links" aria-label="Card links"><a class="button" href="' . az_h($back) . '">'
    . ($card['post_id'] !== null ? 'Back to Creator Club' : 'AZHottie Shop') . '</a>';
if ($shop !== '') $links .= ' <a class="button primary" href="' . az_h($shop) . '">Shop this card</a>';
$links .= '</nav>';
$template = file_get_contents(__DIR__ . '/assets/stillroom/card-viewer.html');
echo strtr($template, [
    '__PROFILE_DATA__' => json_encode($view, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES),
    '<!--CARD_LINKS-->' => $links,
]);
