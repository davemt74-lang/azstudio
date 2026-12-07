<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
$user=az_require_roles(['model', 'professional', 'editor', 'admin']);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: frame-ancestors 'self'");
$html=file_get_contents(__DIR__ . '/includes/creative-workspace.html');
echo str_replace('<!--AZ_CARD_CAMPAIGN_LINK-->',az_has_role($user,'model')||az_has_role($user,'admin')?'<a class="button" href="card-campaigns.php" target="_top">Card campaigns</a>':'',$html);
