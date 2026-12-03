<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php'; require_once __DIR__ . '/includes/shop-store-view.php';
$user = az_require_admin(); header('Cache-Control: private, no-store'); $error = '';
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        az_require_csrf(); $lock = az_community_lock();
        try { $fresh = az_current_user(); if (!$fresh) throw new AzHttpError(401, 'Sign in again.', 'authentication_required');
            $action = az_text($_POST['action'] ?? 'category', 24, 'Action');
            if (in_array($action, ['uploadHeader', 'saveHeader', 'removeHeader'], true)) az_shop_category_header_save($fresh, $action, $_POST, $_FILES['headerImage'] ?? []);
            else az_shop_admin_mutate($fresh, 'category', ['requestToken' => $_POST['requestToken'] ?? '', 'slug' => $_POST['slug'] ?? '', 'name' => $_POST['name'] ?? '',
                'revision' => az_integer($_POST['revision'] ?? 0, 0, PHP_INT_MAX, 'Revision'), 'sortOrder' => az_integer($_POST['sortOrder'] ?? 0, 0, 1000, 'Order'), 'active' => isset($_POST['active'])]);
        } finally { flock($lock, LOCK_UN); fclose($lock); }
        az_redirect('shop-categories.php?saved=1');
    }
} catch (AzHttpError $exception) { $error = $exception->getMessage(); http_response_code($exception->status); }
catch (Throwable $exception) { az_log_exception($exception); $error = 'This category could not be saved. Reload and try again.'; http_response_code(503); }
az_shop_page_start('Categories', $user, 'shop-categories', true);
?><link rel="stylesheet" href="assets/shop-category.css?v=1.74.0"><h1>Categories.</h1><p>Create and rename collections, arrange their order, or hide them from shoppers. Each collection opens its own category page.</p><?php az_shop_admin_navigation('shop-categories.php'); ?>
<?php if ($error): ?><p class="azh-store-error" role="alert"><?= az_h($error) ?></p><?php endif; ?><?php if (isset($_GET['saved'])): ?><p class="azh-store-success" role="status">Category saved.</p><?php endif; ?>
<?php $rows = az_shop_category_rows(); $rows[] = ['slug' => '', 'name' => '', 'active' => 1, 'revision' => 0, 'sort_order' => count($rows)]; foreach ($rows as $category): ?>
<section class="azh-store-panel" id="category-<?= az_h($category['slug'] ?: 'new') ?>" data-category-editor="<?= az_h($category['slug']) ?>"><h2><?= $category['revision'] ? az_h($category['name']) : 'Add category' ?></h2><div class="azh-category-admin-columns"><form method="post" class="azh-store-form"><?php az_shop_form_hidden('category'); ?><input type="hidden" name="revision" value="<?= (int)$category['revision'] ?>"><label>Category name<input name="name" maxlength="60" value="<?= az_h($category['name']) ?>" required></label><label>URL name<input name="slug" maxlength="24" value="<?= az_h($category['slug']) ?>"<?= $category['revision'] ? ' readonly' : '' ?> pattern="[a-z][a-z0-9-]{0,23}" required></label><label>Display order<input type="number" name="sortOrder" min="0" max="1000" value="<?= (int)$category['sort_order'] ?>" required></label><label class="azh-store-checkbox"><input type="checkbox" name="active"<?= $category['active'] ? ' checked' : '' ?>>Visible in shop</label><button type="submit" class="azh-store-button">Save category</button></form>
<?php if ($category['revision']): $details = az_shop_category_details($category['slug'], false); ?>
<div class="azh-category-admin-header"><h3>Category page header</h3><p>Save a description or upload a wide JPEG, PNG or WebP, up to 4 MB. Recommended: 1600 × 600 px. Saved changes appear on this category page immediately.</p>
<?php if ($details['image_id']): ?><img src="<?= az_h(az_url('shop-category-media.php?id='.$details['image_id'])) ?>" alt="<?= az_h($details['alt_text']) ?>"><?php endif; ?>
<form method="post" enctype="multipart/form-data" class="azh-store-form"><input type="hidden" name="csrf" value="<?= az_h(az_csrf_token()) ?>"><input type="hidden" name="slug" value="<?= az_h($category['slug']) ?>"><input type="hidden" name="revision" value="<?= (int)$category['revision'] ?>"><label>Category description<textarea name="description" aria-label="Category description" maxlength="600" rows="3"><?= az_h($details['description']) ?></textarea></label><label>Image description<input name="altText" maxlength="180" value="<?= az_h($details['alt_text'] ?: $category['name']) ?>"></label><label>Category header image<input type="file" name="headerImage" accept="image/jpeg,image/png,image/webp"></label><div class="azh-category-header-buttons"><button class="azh-store-button azh-store-button-primary" type="submit" name="action" value="uploadHeader">Upload category header image</button><button class="azh-store-button" type="submit" name="action" value="saveHeader">Save header text</button><?php if ($details['image_id']): ?><button class="azh-store-button" type="submit" name="action" value="removeHeader">Remove header image</button><?php endif; ?></div></form>
<?php if ($category['active']): ?><p><a href="<?= az_h(az_shop_category_url($category['slug'])) ?>">View category page →</a></p><?php endif; ?></div>
<?php else: ?><p>Create the category to add its header image and description.</p><?php endif; ?></div></section><?php endforeach; ?>
<?php az_shop_page_end(true); ?>
