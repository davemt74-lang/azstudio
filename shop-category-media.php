<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
header('Cache-Control: private, no-store, max-age=0'); header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow'); header("Content-Security-Policy: default-src 'none'; sandbox");
try {
    $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
    $row = az_shop_category_image_access($id, az_is_installed() ? az_current_user() : null);
    if (!preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp)\z/D', $row['storage_name'] ?? '')) throw new AzHttpError(404, 'Image unavailable.', 'not_found');
    $path = az_shop_category_images_dir().'/'.$row['storage_name'];
    if (!is_file($path) || !is_readable($path)) throw new AzHttpError(404, 'Image unavailable.', 'not_found');
    $bytes = filesize($path);
    if (!$bytes || $bytes > 4194304 || !in_array($row['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) throw new AzHttpError(404, 'Image unavailable.', 'not_found');
    header('Content-Type: '.$row['mime_type']); header('Content-Length: '.$bytes);
    session_write_close(); readfile($path);
} catch (Throwable $error) {
    http_response_code($error instanceof AzHttpError ? $error->status : 500);
    if (!$error instanceof AzHttpError) az_log_exception($error);
    header('Content-Type: text/plain; charset=utf-8'); echo 'Image unavailable.';
}
