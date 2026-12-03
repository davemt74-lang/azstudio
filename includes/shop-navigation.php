<?php
declare(strict_types=1);

/** Existing category IDs remain stable when their display names change. */
function az_shop_primary_category_labels(): array
{
    return ['apparel' => 'Clothing', 'fitness' => 'Fitness', 'swim-beachwear' => 'Swim & Beachwear',
        'accessories' => 'Accessories', 'lifestyle' => 'Bedroom', 'gifts' => 'Gifts'];
}

function az_upgrade_shop_navigation_schema(PDO $db): void
{
    if (az_schema_version($db) < 67 || az_schema_version($db) >= 68) return;
    az_prepare_storage(); $lock = fopen(AZ_STORAGE.'/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Shop navigation upgrade lock unavailable.');
    try {
        if (az_schema_version($db) >= 68) return;
        $db->beginTransaction();
        $q = $db->prepare('SELECT 1 FROM shop_categories WHERE slug=?'); $q->execute(['swim-beachwear']);
        $created = !$q->fetchColumn();
        if ($created) $db->prepare('INSERT INTO shop_categories(slug,name,active,sort_order,updated_at) VALUES(?,?,1,2,?)')->execute(['swim-beachwear', 'Swim & Beachwear', az_now()]);
        $renamed = [];
        foreach (['lifestyle' => ['Adult Lifestyle', 'Bedroom'], 'gifts' => ['Gift Cards', 'Gifts']] as $slug => [$old, $new]) {
            $q = $db->prepare('UPDATE shop_categories SET name=?,revision=revision+1,updated_at=? WHERE slug=? AND name=?');
            $q->execute([$new, az_now(), $slug, $old]); if ($q->rowCount()) $renamed[$slug] = [$old, $new];
        }
        $home = az_shop_homepage_state($db);
        foreach (['draft_json', 'published_json'] as $key) {
            foreach ($renamed as $slug => [$old, $new]) {
                if (($home[$key]['categoryCards'][$slug]['title'] ?? '') === $old) $home[$key]['categoryCards'][$slug]['title'] = $new;
            }
            if ($created) {
                $home[$key]['categories']['swim-beachwear'] = true;
                $home[$key]['categoryCards']['swim-beachwear'] = ['title' => 'Swim & Beachwear', 'image' => 'none'];
            }
            if (!in_array('swim-beachwear', $home[$key]['categoryOrder'], true)) {
                $position = array_search('fitness', $home[$key]['categoryOrder'], true);
                array_splice($home[$key]['categoryOrder'], $position === false ? count($home[$key]['categoryOrder']) : $position + 1, 0, ['swim-beachwear']);
            }
        }
        $db->prepare('UPDATE shop_homepage_settings SET draft_json=?,published_json=?,revision=revision+1,updated_at=? WHERE id=1')
            ->execute([json_encode($home['draft_json'], JSON_THROW_ON_ERROR), json_encode($home['published_json'], JSON_THROW_ON_ERROR), az_now()]);
        $db->exec('UPDATE studio_schema SET version=68 WHERE id=1'); $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { flock($lock, LOCK_UN); fclose($lock); }
}

function az_shop_primary_categories(array $layout): array
{
    if (!$layout['storeEnabled']) return [];
    $names = az_shop_categories(); $links = [];
    foreach (az_shop_primary_category_labels() as $slug => $fallback) {
        if (isset($names[$slug]) && az_shop_category_enabled($slug, $layout)) $links[$slug] = $names[$slug];
    }
    return $links;
}

/** Three landing-page destinations, following the storefront header image. */
function az_render_shop_features(int $sectionOrder): void
{
    $installed = az_is_installed();
    $signedIn = $installed && az_current_user() !== null;
    ?>
<nav id="azh-header-features" aria-label="Featured AZHottie links" style="order:<?= $sectionOrder ?>">
  <div class="azh-header-features__inner">
    <a href="<?= az_h(az_url($installed ? 'watch.php' : 'install.php')) ?>">
      <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="9"/><path d="m10 8 6 4-6 4Z"/></svg>
      <span>Watch Episode</span>
    </a>
    <a href="<?= az_h(az_url(!$installed ? 'install.php' : ($signedIn ? 'live.php' : 'login.php?return=live.php'))) ?>">
      <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="2"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4m8.4-8.4a6 6 0 0 1 0 8.4M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14"/></svg>
      <span>Watch Live</span>
    </a>
    <a href="<?= az_h(az_url($installed ? 'apply.php' : 'install.php')) ?>">
      <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="12" cy="7" r="4"/><path d="M5 21v-2a7 7 0 0 1 14 0v2M3 11v4m-2-2h4m16-9v4m-2-2h4"/></svg>
      <span>Model Casting</span>
    </a>
  </div>
</nav>
<?php
}
