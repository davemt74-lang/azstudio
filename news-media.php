<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
ini_set('display_errors', '0');
try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        throw new AzHttpError(405, 'Use GET or HEAD to view an image.', 'method_not_allowed');
    }
    $user = az_require_auth(true);
    $preview = ($_GET['preview'] ?? '') === '1';
    $post = az_news_read(az_text($_GET['id'] ?? '', 32, 'Post'), $user, $preview);
    $type = az_enum($_GET['type'] ?? 'cover', ['cover', 'video'], 'Media type');
    if ($type === 'video' || ($post['kind'] === 'video' && $type === 'cover')) {
        if (!$post['media_id']) throw new AzHttpError(404, 'This video is unavailable.', 'not_found');
        $media = az_personal_media_row($post['media_id'], (int)$post['media_owner_id']);
        $storage = $type === 'cover' ? $media['cover_storage_name'] : $media['storage_name'];
        $mime = $type === 'cover' ? $media['cover_mime_type'] : $media['mime_type'];
    } else {
        $storage = $post['cover_storage_name'];
        $mime = $post['cover_mime_type'];
    }
    if (!$storage) throw new AzHttpError(404, 'This attachment is unavailable.', 'not_found');
    $path = az_media_path(['storage_name' => $storage]);
    $handle = @fopen($path, 'rb');
    if (!$handle) throw new AzHttpError(404, 'This image is unavailable.', 'not_found');
    $size = (int)(fstat($handle)['size'] ?? 0);
    if ($size < 1) {
        fclose($handle);
        throw new AzHttpError(404, 'This attachment is unavailable.', 'not_found');
    }
    session_write_close();
    $start = 0;
    $end = $size - 1;
    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/D', trim((string)$_SERVER['HTTP_RANGE']), $range) || ($range[1] === '' && $range[2] === '')) {
            fclose($handle); header('Content-Range: bytes */' . $size); http_response_code(416); exit;
        }
        if ($range[1] === '') $start = $size - min($size, (int)$range[2]);
        else {
            $start = (int)$range[1];
            if ($range[2] !== '') $end = min($end, (int)$range[2]);
        }
        if ($start >= $size || $end < $start) {
            fclose($handle); header('Content-Range: bytes */' . $size); http_response_code(416); exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . ($end - $start + 1));
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: inline; filename="studio-post-media"');
    @ini_set('zlib.output_compression', '0');
    if ($method !== 'HEAD') {
        fseek($handle, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($handle) && !connection_aborted()) {
            $chunk = fread($handle, min(262144, $remaining));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            $remaining -= strlen($chunk);
        }
    }
    fclose($handle);
} catch (AzHttpError $error) {
    az_json(['ok' => false, 'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    az_json(['ok' => false, 'error' => ['code' => 'media_error', 'message' => 'This image could not be loaded.']], 500);
}
