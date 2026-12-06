<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) throw new AzHttpError(405, 'Use GET or HEAD to open creative media.', 'invalid_method');
    if (isset($_GET['digitalEdition'])) {
        if (isset($_GET['clip'])) az_digital_missing();
        $edition=az_digital_preview($_GET,az_current_user());
        $card=az_digital_content($edition,$edition['id']);
        $side=az_enum($_GET['face']??'',['front','left','right','back'],'Card face');
        $owner=(int)$card['owner_id'];$assetId=$card['content']['faces'][$side];
    } elseif (isset($_GET['post'])) {
        $origin = az_enum($_GET['origin'] ?? '', ['news', 'club'], 'Post source');
        $id = az_creative_project_id($_GET['post']);
        $card = az_post_card_view($origin, $id, az_current_user(), ($_GET['preview'] ?? '') === '1');
        if (($_GET['v'] ?? '') !== $card['id']) throw new AzHttpError(404, 'Card artwork unavailable.', 'creative_media_missing');
        $side = az_enum($_GET['face'] ?? '', ['front', 'left', 'right', 'back'], 'Card face');
        $owner = (int)$card['owner_id'];
        $assetId = $card[$side . '_asset'];
    } elseif (array_key_exists('card', $_GET) || array_key_exists('greeting', $_GET) || array_key_exists('delivery', $_GET)) {
        if (!az_is_installed()) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
        $delivery = array_key_exists('delivery', $_GET);
        $digital = $delivery || array_key_exists('greeting', $_GET);
        $card = $delivery ? az_digital_delivery_public(az_creative_project_id($_GET['delivery']))['card']
            : ($digital ? az_creative_digital_public(az_creative_project_id($_GET['greeting']), az_current_user())['card']
            : az_creative_card(az_creative_project_id($_GET['card']), az_current_user()));
        $owner = (int)$card['owner_id'];
        if (isset($_GET['clip'])) {
            $clip = $card['content']['clips'][az_creative_project_id($_GET['clip'])] ?? null;
            if (($clip['kind'] ?? null) !== 'upload' || !az_creative_card_is_unlocked($card)) {
                throw new AzHttpError(404, 'Card video unavailable.', 'creative_media_missing');
            }
            $assetId = $clip['asset'];
        } else {
            if ($digital && ($_GET['v'] ?? '') !== $card['version_id']) throw new AzHttpError(404, 'Reopen the greeting to view its current artwork.', 'creative_media_missing');
            $side = az_enum($_GET['face'] ?? '', ['front', 'left', 'right', 'back'], 'Card face');
            $assetId = $card['content']['faces'][$side];
        }
    } else {
        $owner = (int)az_creative_require_author()['id'];
        $assetId = az_creative_project_id($_GET['id'] ?? null);
    }
    $asset = az_creative_asset($assetId, $owner);
    $handle = @fopen(az_creative_asset_path($assetId), 'rb');
    if (!$handle) throw new AzHttpError(404, 'Creative media unavailable.', 'creative_media_missing');
    session_write_close();
    $size = (int)fstat($handle)['size'];
    if ($size !== (int)$asset['byte_count']) {
        fclose($handle);
        throw new AzHttpError(404, 'Creative media unavailable.', 'creative_media_missing');
    }
    header('Content-Type: ' . $asset['mime']);
    header('Accept-Ranges: bytes');
    header('Cross-Origin-Resource-Policy: same-origin');
    $start = 0;
    $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE'])) {
        $range = trim($_SERVER['HTTP_RANGE']);
        $valid = preg_match('/\Abytes=(\d*)-(\d*)\z/D', $range, $match) && ($match[1] !== '' || $match[2] !== '');
        if ($valid) {
            $start = $match[1] === '' ? $size - min($size, (int)$match[2]) : (int)$match[1];
            if ($match[1] !== '' && $match[2] !== '') $end = min($end, (int)$match[2]);
        }
        if (!$valid || $start > $end || $start >= $size) {
            fclose($handle);
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    $remaining = $end - $start + 1;
    header('Content-Length: ' . $remaining);
    if ($method !== 'HEAD') {
        fseek($handle, $start);
        while ($remaining > 0 && !connection_aborted()) {
            $bytes = fread($handle, min(262144, $remaining));
            if ($bytes === false || $bytes === '') break;
            echo $bytes;
            $remaining -= strlen($bytes);
        }
    }
    fclose($handle);
} catch (AzHttpError $error) {
    az_json(['ok' => false, 'error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    az_json(['ok' => false, 'error' => 'Creative media unavailable.'], 503);
}
