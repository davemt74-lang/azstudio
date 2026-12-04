<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/creative-print-pdf.php';
$actor = az_require_roles(['model', 'professional', 'editor', 'admin']);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
try {
    $source = isset($_GET['job']) ? 'job' : 'order';
    $id = az_creative_project_id($_GET[$source === 'job' ? 'job' : 'id'] ?? null);
    $job = az_print_job_row(az_creative_db($source === 'job' ? 71 : 70), $source, $id, $actor);
    if (!az_print_job_available($job)) {
        throw new AzHttpError(404, 'Print file unavailable.', 'print_file_missing');
    }
    if (!az_print_job_can_print($job, $actor)) throw new AzHttpError(403, 'This job is assigned to another printer.', 'print_access');
    if ($job['print_state'] === 'batched') {
        http_response_code(409);
        echo 'Download this job from its print batch.';
        exit;
    }
    $images = az_print_job_artwork($job);
    $owner = (int)$job['owner_id'];
    $pdf = az_print_pdf(['outside' => az_creative_asset($images['outside'], $owner),
        'inside' => az_creative_asset($images['inside'], $owner)]);
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="Card-' . substr($id, 0, 8) . '-' . $job['print_size'] . '.pdf"');
    header('Content-Length: ' . fstat($pdf)['size']);
    fpassthru($pdf);
    fclose($pdf);
} catch (AzHttpError $error) {
    http_response_code($error->status);
    echo 'Print file unavailable.';
} catch (Throwable $error) {
    az_log_exception($error);
    http_response_code(500);
    echo 'Print file unavailable.';
}
