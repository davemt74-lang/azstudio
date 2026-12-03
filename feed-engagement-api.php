<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
try {
    $user = az_require_auth(true);
    $action = az_text($_GET['action'] ?? 'state', 20, 'Action');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        throw new AzHttpError(405, 'Use GET or POST.', 'method_not_allowed');
    }
    if ($method === 'GET') {
        session_write_close();
        $user = az_feed_engagement_actor($user);
        if ($action === 'summaries') {
            try { $targets = json_decode(az_text($_GET['targets'] ?? '', 4096, 'Posts'), true, 8, JSON_THROW_ON_ERROR); }
            catch (JsonException $error) { throw new AzHttpError(400, 'Choose valid posts.', 'invalid_posts'); }
            if (!is_array($targets) || !array_is_list($targets) || count($targets) < 1 || count($targets) > 24) throw new AzHttpError(400, 'Choose up to 24 posts.', 'invalid_posts');
            $items = [];
            foreach ($targets as $target) {
                if (!is_array($target)) throw new AzHttpError(400, 'Choose valid posts.', 'invalid_posts');
                [$origin, $id] = az_feed_engagement_identity($target);
                try {
                    az_feed_engagement_source($user, $origin, $id);
                    $items[] = az_feed_engagement_summary($user, $origin, $id);
                } catch (AzHttpError $error) {
                    if ($error->status !== 404) throw $error;
                    $items[] = ['key' => $origin . '/' . $id, 'unavailable' => true];
                }
            }
            az_json(['ok' => true, 'data' => ['items' => $items]]);
        }
        if ($action !== 'state') throw new AzHttpError(404, 'This discussion action was not found.', 'unknown_action');
        [$origin, $id] = az_feed_engagement_identity($_GET);
        az_json(['ok' => true, 'data' => az_feed_engagement_read($user, $origin, $id, $_GET)]);
    }
    az_require_csrf();
    $body = az_json_body();
    session_write_close();
    $lock = az_community_lock();
    try {
        $fresh = az_current_user();
        if (!$fresh) throw new AzHttpError(401, 'Sign in again to continue.', 'authentication_required');
        $receipt = az_feed_engagement_mutate($fresh, $action, $body);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    if (in_array($action, ['moderate', 'dismiss'], true)) az_json(['ok' => true, 'data' => ['receipt' => $receipt]]);
    [$origin, $id] = az_feed_engagement_identity($body);
    $fresh = az_feed_engagement_actor($fresh);
    az_feed_engagement_source($fresh, $origin, $id);
    $result = az_feed_engagement_summary($fresh, $origin, $id) + ['receipt' => $receipt];
    if (isset($receipt['commentId'])) $result['changedComment'] = az_feed_comment_data(az_feed_comment_row($receipt['commentId'], $origin, $id), $fresh);
    az_json(['ok' => true, 'data' => $result]);
} catch (AzHttpError $error) {
    az_json(['ok' => false, 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    az_json(['ok' => false, 'error' => ['code' => 'engagement_error', 'message' => 'The discussion could not be updated. Your entered text is still available to retry.']], 500);
}
