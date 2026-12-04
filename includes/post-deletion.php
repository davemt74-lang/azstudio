<?php
declare(strict_types=1);

function az_can_delete_post(array $user, string $origin, int $owner): bool
{
    return (int)$user['id'] === $owner && match ($origin) {
        'news' => az_has_role($user, 'admin'),
        'club' => az_has_role($user, 'model'),
        default => false,
    };
}

function az_deletable_post(PDO $db, array $user, string $origin, string $id, bool $lock = false): array
{
    $source = match ($origin) {
        'news' => 'author_id AS owner_id, cover_storage_name AS photo FROM news_posts',
        'club' => 'creator_id AS owner_id, photo_storage_name AS photo FROM creator_club_posts',
    };
    $suffix = $lock && $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $query = $db->prepare("SELECT id,title,revision,$source WHERE id=? AND state<>'deleted'" . $suffix);
    $query->execute([$id]);
    $post = $query->fetch();
    if (!$post || !az_can_delete_post($user, $origin, (int)$post['owner_id'])) {
        throw new AzHttpError(404, 'This post is unavailable.', 'not_found');
    }
    return $post;
}

function az_delete_authored_post(array $user, string $origin, string $id, int $revision): array
{
    $db = az_db();
    $lock = az_community_lock();
    try {
        $post = az_creator_club_write($db, function () use ($db, $user, $origin, $id, $revision): array {
            $actor = (int)$user['id'];
            $db->prepare('UPDATE users SET status=status WHERE id=?')->execute([$actor]);
            $fresh = az_account_user($actor);
            if (!$fresh || $fresh['status'] !== 'active' || !az_can_delete_post($fresh, $origin, $actor)) {
                throw new AzHttpError(403, 'Your access changed. Sign in again.', 'role_required');
            }
            $post = az_deletable_post($db, $fresh, $origin, $id, true);
            if ((int)$post['revision'] !== $revision) {
                throw new AzHttpError(409, 'This post changed. Reopen the latest version before deleting it.', 'stale_post');
            }
            // Retain the identity and increment the revision so a stale editor cannot recreate the post.
            [$table, $fields] = match ($origin) {
                'news' => ['news_posts', "summary='',cover_storage_name=NULL,cover_mime_type=NULL,cover_alt='',product_id=NULL,media_owner_id=NULL"],
                'club' => ['creator_club_posts', "photo_storage_name=NULL,photo_mime_type=NULL,photo_alt='',publish_at=NULL,publish_error_code='',publish_error='',review_note=''"],
            };
            $query = $db->prepare("UPDATE $table SET state='deleted',title='',body='',published_at=NULL,media_id=NULL,media_revision=NULL,updated_at=?,revision=revision+1,$fields WHERE id=? AND revision=?");
            $query->execute([az_now(), $id, $revision]);
            if ($query->rowCount() !== 1) throw new AzHttpError(409, 'This post changed. Reopen the latest version before deleting it.', 'stale_post');
            az_post_card_save($db, $origin, $id, az_post_card_attachment($db, $origin, $id), null);
            if ($origin === 'club') az_creator_club_audit($db, 'post', $id, $actor, 'deleted');
            return $post;
        });
        if ($post['photo']) @unlink(az_media_path(['storage_name' => $post['photo']]));
        return $post;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
