<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php'; require_once __DIR__ . '/includes/shop-store-view.php';
$user = az_require_admin(); header('Cache-Control: private, no-store'); $error = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf(); $lock = az_community_lock();
        try { $fresh = az_current_user(); if (!$fresh) throw new AzHttpError(401, 'Sign in again.', 'authentication_required');
            az_shop_admin_mutate($fresh, 'category', ['requestToken' => $_POST['requestToken'] ?? '', 'slug' => $_POST['slug'] ?? '', 'name' => $_POST['name'] ?? '',
                'revision' => az_integer($_POST['revision'] ?? 0, 0, PHP_INT_MAX, 'Revision'), 'sortOrder' => az_integer($_POST['sortOrder'] ?? 0, 0, 1000, 'Order'), 'active' => isset($_POST['active'])]);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
        az_redirect('shop-categories.php?saved=1');
    }
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
az_shop_page_start('Categories', $user, 'shop-categories', true);
?><h1>Categories.</h1><p>Create and rename collections, arrange their order, or hide them from shoppers.</p><?php az_shop_admin_navigation('shop-categories.php'); ?>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?><?php if (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Category saved.</p><?php endif; ?>
<?php $rows = az_shop_category_rows(); $rows[] = ['slug' => '', 'name' => '', 'active' => 1, 'revision' => 0, 'sort_order' => count($rows)]; foreach ($rows as $category): ?>
<section class="azh-store-panel"><h2><?= $category['revision'] ? az_h($category['name']) : 'Add category' ?></h2><form method="post" class="azh-store-form"><?php az_shop_form_hidden('category'); ?><input type="hidden" name="revision" value="<?= (int)$category['revision'] ?>"><label>Category name<input name="name" maxlength="60" value="<?= az_h($category['name']) ?>" required></label><label>URL name<input name="slug" maxlength="24" value="<?= az_h($category['slug']) ?>"<?= $category['revision'] ? ' readonly' : '' ?> pattern="[a-z][a-z0-9-]{0,23}" required></label><label>Display order<input type="number" name="sortOrder" min="0" max="1000" value="<?= (int)$category['sort_order'] ?>" required></label><label class="azh-store-checkbox"><input type="checkbox" name="active"<?= $category['active'] ? ' checked' : '' ?>>Visible in shop</label><button type="submit" class="azh-store-button">Save category</button></form></section><?php endforeach; ?>
<?php az_shop_page_end(true); ?>
