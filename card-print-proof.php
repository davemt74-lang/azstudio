<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
try {
    $id = az_creative_project_id($_GET['edition'] ?? null);
    if (isset($_GET['product'])) {
        $product = az_creative_project_id($_GET['product']);
        $edition = az_print_public_edition($product);
        if ($edition['id'] !== $id) throw new AzHttpError(404, 'Print proof unavailable.', 'print_proof_missing');
        $face = az_enum($_GET['face'] ?? '', ['front','left','right','back'], 'Card face');
        $images = json_decode($edition['images'], true, 8, JSON_THROW_ON_ERROR);
        $asset = az_creative_asset($images['faces'][$face], (int)$edition['owner_id']);
        $path = az_creative_asset_path($asset['id']);
    } else {
        $edition = az_print_edition($id);
        $viewer = az_current_user();
        if (!$viewer || (!az_has_role($viewer, 'admin') && (int)$viewer['id'] !== (int)$edition['owner_id'])) {
            throw new AzHttpError(404, 'Print proof unavailable.', 'print_proof_missing');
        }
        $side = az_enum($_GET['sheet'] ?? '', ['outside','inside'], 'Print sheet');
        $images = json_decode($edition['images'], true, 8, JSON_THROW_ON_ERROR);
        $asset = az_creative_asset($images[$side], (int)$edition['owner_id']);
        $path = az_print_sheet_file($asset);
    }
    if (!is_file($path)) throw new AzHttpError(404, 'Print proof unavailable.', 'print_proof_missing');
    header('Content-Type: ' . $asset['mime']);
    header('Content-Length: ' . filesize($path));
    readfile($path);
} catch (AzHttpError $error) {
    http_response_code($error->status);
    echo 'Print proof unavailable.';
} catch (Throwable $error) {
    az_log_exception($error);
    http_response_code(500);
    echo 'Print proof unavailable.';
}
