<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/creative-card-commerce.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try {
    if (!az_is_installed()) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    $viewer = az_current_user();
    $id = az_creative_project_id($_GET['post'] ?? $_GET['print'] ?? $_GET['id'] ?? null);
    $origin = isset($_GET['post']) ? az_enum($_GET['origin'] ?? '', ['news', 'club'], 'Post source') : null;
    $preview = ($_GET['preview'] ?? '') === '1';
    $attachment = $origin ? az_post_card_view($origin, $id, $viewer, $preview) : null;
    $print = !$attachment && isset($_GET['print'])
        ? az_print_public_edition($id, az_print_expected_edition($_GET['printEdition'] ?? '')) : null;
    $card = $print || $attachment ? null : az_creative_card($id, $viewer);
} catch (AzHttpError $error) {
    http_response_code($error->status);
    header('X-Robots-Tag: noindex, nofollow');
    ?><!doctype html><html lang="en"><meta charset="utf-8"><title>Card unavailable · AZHottie</title><main><h1>Card unavailable</h1><a href="<?= az_h(az_url('shop.php')) ?>">Browse AZHottie</a></main></html><?php
    exit;
}
$clubPostId = $card['post_id'] ?? null;
if ($clubPostId !== null || $attachment) header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; frame-src https://www.youtube-nocookie.com https://player.vimeo.com; media-src 'self' https:; frame-ancestors 'self'; base-uri 'none'");
$faces = [];
$shop = '';
$printShop = '';
if ($attachment) {
    foreach (['front','left','right','back'] as $side) {
        $faces[$side] = az_url('creative-media.php?post=' . $id . '&origin=' . $origin . '&face=' . $side
            . '&v=' . $attachment['id'] . ($preview ? '&preview=1' : ''));
    }
    $view = ['name' => $attachment['name'], 'size' => $attachment['print_size'], 'defaultView' => 'front',
        'faces' => $faces, 'hotspots' => [], 'protectedVideos' => false, 'clipEndpoint' => ''];
} elseif ($print) {
    foreach (['front','left','right','back'] as $side) $faces[$side] = az_url(az_print_face_path($id, $print['id'], $side));
    $view = ['name' => $print['title'], 'size' => $print['print_size'], 'defaultView' => 'front', 'faces' => $faces,
        'hotspots' => [], 'protectedVideos' => false, 'clipEndpoint' => ''];
    $shop = az_url('shop-product.php?' . http_build_query(['id' => $id, 'printEdition' => $print['id']]));
} else {
    foreach (array_keys($card['content']['faces']) as $side) {
        $faces[$side] = az_url('creative-media.php?card=' . $id . '&face=' . $side . '&v=' . $card['version_id']);
    }
    $view = [
        'name' => $card['name'], 'size' => $card['content']['size'], 'defaultView' => $card['content']['defaultView'],
        'faces' => $faces, 'hotspots' => $card['content']['hotspots'], 'protectedVideos' => !az_creative_card_is_unlocked($card),
        'clipEndpoint' => az_url('creative-card-video.php?card=' . $id),
    ];
}
if (!$print && !$attachment && $clubPostId === null) {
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
    $offer = az_card_shop_offer($id, (int)$card['draft_revision'], (int)$card['owner_id'],
        $card['content']['size'], $card['content']['faces']);
    if ($offer) $printShop = az_card_shop_offer_path($offer);
}
$back = $clubPostId !== null ? az_url('creator-club.php?creator=' . $card['owner_id'] . '#club-posts') : az_url('shop.php');
$links = '<nav class="studio-public-links" aria-label="Card links"><a class="button" href="' . az_h($back) . '">'
    . ($clubPostId !== null ? 'Back to Creator Club' : 'AZHottie Shop') . '</a>';
if ($shop !== '') $links .= ' <a class="button primary" href="' . az_h($shop) . '">Shop this card</a>';
if ($printShop !== '') $links .= ' <a class="button primary" href="' . az_h($printShop) . '">Shop print edition</a>';
$links .= '</nav>';
$template = file_get_contents(__DIR__ . '/assets/stillroom/card-viewer.html');
if ($attachment || ($_GET['embed'] ?? '') === '1') {
    $template = str_replace('<body>', '<body data-shop-card>', $template);
    $links = '';
}
echo strtr($template, [
    '__PROFILE_DATA__' => json_encode($view, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES),
    '<!--CARD_LINKS-->' => $links,
]);
