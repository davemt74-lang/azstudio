<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        throw new AzHttpError(405, 'Use GET to view your cart.', 'method_not_allowed');
    }
    if (!az_is_installed()) throw new AzHttpError(503, 'The shop is not installed yet.', 'not_installed');
    $user = az_current_user();
    az_json(['ok' => true, 'authenticated' => $user !== null, 'cart' => az_header_cart_summary()]);
} catch (AzHttpError $error) {
    az_json(['ok' => false, 'error' => $error->getMessage()], $error->status);
} catch (Throwable $error) {
    az_log_exception($error);
    az_json(['ok' => false, 'error' => 'Your cart could not be loaded. Try again or open the cart page.'], 503);
}
