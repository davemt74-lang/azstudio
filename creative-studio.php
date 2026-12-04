<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/universal-header.php';
$user = az_require_roles(['model', 'professional', 'editor', 'admin']);
header('Cache-Control: private, no-store');
$unavailable = null;
try {
    az_creative_db();
} catch (AzHttpError $error) {
    http_response_code($error->status);
    $unavailable = $error->getMessage();
}
$tool = match ($_GET['tool'] ?? '') {
    'card' => 'card-maker',
    'cards' => 'my-cards',
    default => 'editor',
};
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Photo Editor &amp; Card Builder · AZHottie</title>
    <link rel="stylesheet" href="assets/style.css">
    <link rel="stylesheet" href="assets/universal-header.css?v=1.18.1">
    <link rel="stylesheet" href="assets/stillroom/shell.css?v=1.71.0">
</head>
<body class="azh-creative-shell">
<?php az_render_universal_header('creative-studio', $user); ?>
<main class="azh-creative-shell-main" id="main-content">
    <?php if ($unavailable): ?>
        <p role="status"><?= az_h($unavailable) ?></p>
    <?php else: ?>
        <iframe src="<?= az_h(az_url('creative-workspace.php#' . $tool)) ?>" title="Photo Editor and Card Builder"></iframe>
    <?php endif; ?>
</main>
</body>
</html>
