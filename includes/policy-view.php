<?php
declare(strict_types=1);
require_once __DIR__.'/universal-header.php';

function az_policy_page_start(string $title, string $route): void
{
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $user = az_is_installed() ? az_current_user() : null;
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="description" content="<?= az_h($title) ?> for AZHottie’s community, creator features and shop."><title><?= az_h($title) ?> · AZHottie</title><link rel="icon" href="<?= az_h(az_url('assets/favicon.svg')) ?>"><link rel="stylesheet" href="<?= az_h(az_url('assets/universal-header.css?v=1.18.1')) ?>"><link rel="stylesheet" href="<?= az_h(az_url('assets/policies.css?v=1.73.0')) ?>"></head><body class="azh-policy-body"><?php az_render_universal_header($route, $user, az_is_installed()); ?><main class="azh-policy-page" id="main-content"><header class="azh-policy-heading"><p>AZHOTTIE STUDIO</p><h1><?= az_h($title) ?></h1><p>Last updated: <time datetime="2026-12-03">December 3, 2026</time></p></header><?php
}

function az_policy_contact(): void
{
    $email = az_site_footer_settings()['publicEmail'];
    ?><section id="contact"><h2>Contact AZHottie</h2><?php if ($email !== ''): ?><p>For questions about these policies, privacy requests, account support or content concerns, email <a href="mailto:<?= az_h($email) ?>"><?= az_h($email) ?></a>. Please include enough information to identify your request, but do not send passwords or full payment-card details.</p><?php else: ?><p>Our public contact email will be listed here and in the footer when available. Existing customers can also use the contact information provided with their order confirmation.</p><?php endif; ?></section><?php
}

function az_policy_page_end(): void
{
    ?></main><?php az_render_universal_footer(); ?></body></html><?php
}
