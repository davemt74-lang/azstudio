<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
az_require_roles(['model', 'professional', 'editor', 'admin']);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: frame-ancestors 'self'");
readfile(__DIR__ . '/includes/creative-workspace.html');
