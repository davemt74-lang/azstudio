<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/creative-print-pdf.php';
az_require_admin();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
try {
    $id = az_creative_project_id($_GET['id'] ?? null);
    $query = az_creative_db(70)->prepare("SELECT e.* FROM creative_print_orders p
        JOIN commerce_orders o ON o.id=p.order_id JOIN creative_print_editions e ON e.id=p.edition_id
        WHERE o.id=? AND o.state IN ('paid','partially_refunded')");
    $query->execute([$id]);
    $edition = $query->fetch();
    if (!$edition) throw new AzHttpError(404, 'Order print file unavailable.', 'print_order_missing');
    $images = json_decode($edition['images'], true, 8, JSON_THROW_ON_ERROR);
    $owner = (int)$edition['owner_id'];
    $pdf = az_print_pdf(['outside' => az_creative_asset($images['outside'], $owner),
        'inside' => az_creative_asset($images['inside'], $owner)]);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="Card-' . substr($id, 0, 8) . '-' . $edition['print_size'] . '.pdf"');
    header('Content-Length: ' . fstat($pdf)['size']);
    fpassthru($pdf);
    fclose($pdf);
} catch (AzHttpError $error) {
    http_response_code($error->status);
    echo 'Order print file unavailable.';
} catch (Throwable $error) {
    az_log_exception($error);
    http_response_code(500);
    echo 'Order print file unavailable.';
}
