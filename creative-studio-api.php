<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/recordings.php';
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
try {
    $user = az_creative_require_author();
    $owner = (int)$user['id'];
    $action = az_text($_GET['action'] ?? '', 24, 'Studio action');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        if ($action === 'settings') az_json(['ok' => true, 'data' => [
            'csrf' => az_csrf_token(), 'chunkBytes' => az_limits()['chunkBytes'],
            'clubPosts' => az_has_role($user, 'model') ? az_creative_club_draft_posts($owner) : [],
            'clubUrl' => az_has_role($user, 'model') ? az_url('creator-club.php#club-new-post') : null,
        ]]);
        if ($action === 'list') {
            $kind = az_enum($_GET['kind'] ?? '', ['photo', 'card'], 'Project type');
            $page = az_integer($_GET['page'] ?? 1, 1, 100000, 'Page');
            az_json(['ok' => true, 'data' => az_creative_project_list($owner, $kind, $page)]);
        }
        if ($action === 'project') {
            $project = az_creative_project(az_creative_project_id($_GET['id'] ?? null), $owner);
            az_json(['ok' => true, 'data' => az_creative_project_summary($project) + [
                'data' => json_decode($project['payload'], true, 64, JSON_THROW_ON_ERROR),
            ]]);
        }
        throw new AzHttpError(404, 'Creative Studio action unavailable.', 'unknown_action');
    }
    if ($method !== 'POST') throw new AzHttpError(405, 'Use POST to change Creative Studio projects.', 'invalid_method');
    az_require_csrf();
    $body = $action === 'chunk' ? $_POST : az_json_body();
    $lock = az_community_lock();
    try {
        $data = match ($action) {
            'begin' => az_creative_begin_upload($body, $owner),
            'chunk' => az_creative_upload_chunk(az_creative_project_id($body['id'] ?? null), az_integer($body['offset'] ?? -1, 0, PHP_INT_MAX, 'Upload position'), az_uploaded_file('chunk')['tmp_name'], $owner),
            'save' => az_creative_save($body, $owner),
            'publish' => az_creative_publish($user, $body),
            'list-card' => az_print_submit($user, $body),
            'create-print-job' => az_print_job_create($user, $body),
            'withdraw-listing' => az_print_withdraw($user, $body),
            'delete', 'unpublish' => az_creative_remove_publication(
                az_creative_project_id($body['id'] ?? null), $owner,
                az_integer($body['revision'] ?? 0, 1, PHP_INT_MAX, 'Project revision'), $action === 'delete'
            ),
            default => throw new AzHttpError(404, 'Creative Studio action unavailable.', 'unknown_action'),
        };
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    az_json(['ok' => true, 'data' => $data]);
} catch (AzHttpError $error) {
    az_json(['ok' => false, 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    az_json(['ok' => false, 'error' => ['code' => 'creative_error', 'message' => 'Creative Studio could not complete this request. Please retry.']], 500);
}
