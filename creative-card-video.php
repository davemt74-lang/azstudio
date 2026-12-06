<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') throw new AzHttpError(405, 'Use POST to open a card video.', 'invalid_method');
    if (!az_is_installed()) throw new AzHttpError(404, 'Card unavailable.', 'creative_missing');
    $delivery = isset($_GET['delivery']);
    $digital = isset($_GET['greeting']);
    $parameter = $delivery ? 'delivery' : ($digital ? 'greeting' : 'card');
    $id = az_creative_project_id($_GET[$parameter] ?? null);
    $clipId = az_creative_project_id($_GET['clip'] ?? null);
    $body = az_json_body();
    $card = $delivery ? az_digital_delivery_public($id)['card']
        : ($digital ? az_creative_digital_public($id, az_current_user())['card'] : az_creative_card($id, az_current_user()));
    $clip = $card['content']['clips'][$clipId] ?? null;
    if (!$clip) throw new AzHttpError(404, 'Card video unavailable.', 'creative_media_missing');
    if ($card['password_hash'] && !az_creative_card_is_unlocked($card)) {
        $lock = az_community_lock();
        try {
            az_creative_card_unlock($card, $body['password'] ?? '');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
    if ($clip['kind'] === 'upload') {
        $clip = ['kind' => 'direct', 'url' => az_url('creative-media.php?' . $parameter . '=' . $id . '&clip=' . $clipId)];
    }
    az_json($clip);
} catch (AzHttpError $error) {
    az_json(['error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    az_json(['error' => 'This card video could not be opened.'], 500);
}
