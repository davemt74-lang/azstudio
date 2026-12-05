<?php
declare(strict_types=1);

const AZ_CREATIVE_PRINT_TABLES = [
    'creative_print_editions', 'creative_print_asset_refs', 'creative_print_products',
    'creative_print_checkouts', 'creative_print_orders',
];

function az_upgrade_creative_print_schema(PDO $db): void
{
    if (az_schema_version($db) < 69 || az_creative_schema_ready($db, 70)) return;
    az_prepare_storage();
    $lock = @fopen(AZ_STORAGE . '/schema-migration.lock', 'c+b');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Print listing upgrade unavailable.');
    try {
        if (az_creative_schema_ready($db, 70)) return;
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $uid = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $suffix = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_editions (
            id CHAR(32) PRIMARY KEY, card_id CHAR(32) NOT NULL, owner_id $uid NOT NULL,
            card_revision INTEGER NOT NULL, title VARCHAR(160) NOT NULL, description VARCHAR(1000) NOT NULL,
            price_cents BIGINT NOT NULL, print_size VARCHAR(6) NOT NULL, images TEXT NOT NULL,
            request_hash CHAR(64) NOT NULL, state VARCHAR(12) NOT NULL, review_note VARCHAR(500) NOT NULL DEFAULT '',
            reviewer_id $uid NULL, reviewed_at VARCHAR(32) NULL, created_at VARCHAR(32) NOT NULL)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_asset_refs (
            asset_id CHAR(32) NOT NULL, edition_id CHAR(32) NOT NULL, PRIMARY KEY(asset_id,edition_id),
            FOREIGN KEY(asset_id) REFERENCES creative_assets(id) ON DELETE RESTRICT,
            FOREIGN KEY(edition_id) REFERENCES creative_print_editions(id) ON DELETE CASCADE)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_products (
            product_id CHAR(32) PRIMARY KEY, card_id CHAR(32) NOT NULL UNIQUE, edition_id CHAR(32) NOT NULL UNIQUE,
            FOREIGN KEY(product_id) REFERENCES commerce_products(id) ON DELETE CASCADE,
            FOREIGN KEY(edition_id) REFERENCES creative_print_editions(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_checkouts (
            attempt_id CHAR(32) PRIMARY KEY, edition_id CHAR(32) NOT NULL,
            FOREIGN KEY(attempt_id) REFERENCES commerce_checkout_attempts(id) ON DELETE CASCADE,
            FOREIGN KEY(edition_id) REFERENCES creative_print_editions(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_print_orders (
            order_id CHAR(32) PRIMARY KEY, edition_id CHAR(32) NOT NULL,
            FOREIGN KEY(order_id) REFERENCES commerce_orders(id) ON DELETE CASCADE,
            FOREIGN KEY(edition_id) REFERENCES creative_print_editions(id))$suffix");
        if ($mysql) {
            $index = $db->query("SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE()
                AND table_name='creative_print_editions' AND index_name='creative_print_card_requests'");
            if (!$index->fetchColumn()) $db->exec('CREATE INDEX creative_print_card_requests ON creative_print_editions(card_id,state,created_at)');
            $db->beginTransaction();
        } else {
            $db->exec('CREATE INDEX IF NOT EXISTS creative_print_card_requests ON creative_print_editions(card_id,state,created_at)');
        }
        $db->exec('UPDATE studio_schema SET version=70 WHERE id=1 AND version=69');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function az_print_edition(string $id): array
{
    $query = az_creative_db(70)->prepare('SELECT * FROM creative_print_editions WHERE id=?');
    $query->execute([az_creative_project_id($id)]);
    $row = $query->fetch();
    if (!$row) throw new AzHttpError(404, 'Print listing unavailable.', 'print_listing_missing');
    return $row;
}

function az_print_card_listing(string $cardId): ?array
{
    $db = az_db();
    if (!az_creative_schema_ready($db, 70)) return null;
    $query = $db->prepare("SELECT * FROM creative_print_editions WHERE card_id=?
        ORDER BY CASE WHEN state='pending' THEN 0 ELSE 1 END,created_at DESC,id DESC LIMIT 1");
    $query->execute([$cardId]);
    $request = $query->fetch();
    if (!$request) return null;
    $query = $db->prepare('SELECT e.*,p.id AS product_id,p.state AS product_state FROM creative_print_products l
        JOIN commerce_products p ON p.id=l.product_id JOIN creative_print_editions e ON e.id=l.edition_id WHERE l.card_id=?');
    $query->execute([$cardId]);
    $product = $query->fetch();
    return [
        'id' => $request['id'], 'state' => $request['state'], 'note' => $request['review_note'],
        'printMethod' => $request['print_method'] ?? 'azhottie',
        'approvedRevision' => $product ? (int)$product['card_revision'] : null,
        'approvedListing' => $product ? [
            'title' => $product['title'], 'description' => $product['description'],
            'price' => number_format((int)$product['price_cents'] / 100, 2, '.', ''),
            'printMethod' => $product['print_method'] ?? 'azhottie',
        ] : null,
        'productState' => $product['product_state'] ?? null, 'productId' => $product['product_id'] ?? null,
        'productUrl' => ($product['product_state'] ?? '') === 'active' ? az_url('shop-product.php?id=' . $product['product_id']) : null,
    ];
}

/** The Card Builder renders each US Letter sheet at 300 DPI. */
function az_print_sheet_file(array $asset): string
{
    $path = az_creative_asset_path($asset['id']);
    $image = is_file($path) ? @getimagesize($path) : false;
    if (($asset['mime'] ?? '') !== 'image/jpeg' || !($asset['ready'] ?? false) || (int)$asset['byte_count'] > 25165824
        || !$image || $image[0] !== 3300 || $image[1] !== 2550 || $image[2] !== IMAGETYPE_JPEG
        || ($image['bits'] ?? 0) !== 8 || ($image['channels'] ?? 0) !== 3) {
        throw new AzHttpError(409, 'Render both print sheets in Card Builder before submitting.', 'invalid_print_sheet');
    }
    return $path;
}

function az_print_submit(array $actor, array $body): array
{
    if (!az_creative_can_author($actor)) throw new AzHttpError(403, 'Creator access is required.', 'role_required');
    $db = az_creative_db(71);
    $owner = (int)$actor['id'];
    $id = az_creative_project_id($body['requestId'] ?? null);
    $cardId = az_creative_project_id($body['cardId'] ?? null);
    $revision = az_integer($body['revision'] ?? 0, 1, PHP_INT_MAX, 'Card revision');
    $title = az_text($body['title'] ?? '', 160, 'Listing title');
    $description = az_text($body['description'] ?? '', 1000, 'Listing description');
    $price = az_shop_price_input($body['price'] ?? '');
    $method = az_enum($body['printMethod'] ?? 'azhottie', array_keys(AZ_PRINT_METHODS), 'Printer');
    if ($title === '') throw new AzHttpError(400, 'Enter a title for the listing.', 'invalid_title');
    az_integer($price, 50, 100000000, 'Print price in cents');
    $outside = az_creative_project_id($body['outside'] ?? null);
    $inside = az_creative_project_id($body['inside'] ?? null);
    $request = [$cardId,$revision,$title,$description,$price,$outside,$inside];
    // The default keeps prior listing retry tokens valid across the upgrade.
    if ($method !== 'azhottie') $request[] = $method;
    $hash = hash('sha256', json_encode($request, JSON_THROW_ON_ERROR));
    return az_creator_club_write($db, function () use ($db,$id,$cardId,$owner,$revision,$title,$description,$price,$outside,$inside,$method,$hash): array {
        $query = $db->prepare('SELECT owner_id,request_hash,state FROM creative_print_editions WHERE id=?');
        $query->execute([$id]);
        if ($old = $query->fetch()) {
            if ((int)$old['owner_id'] !== $owner || !hash_equals($old['request_hash'], $hash)) {
                throw new AzHttpError(409, 'This submission was already used. Reopen the listing form.', 'request_conflict');
            }
            return ['id' => $id, 'state' => $old['state']];
        }
        $card = az_creative_project($cardId, $owner);
        if ($card['kind'] !== 'card' || (int)$card['revision'] !== $revision) {
            throw new AzHttpError(409, 'Reopen the latest saved card before submitting it.', 'revision_conflict');
        }
        $listing = az_print_card_listing($cardId);
        $approvedRevision = $listing['approvedRevision'] ?? 0;
        $approvedMethod = $listing['approvedListing']['printMethod'] ?? null;
        if (($listing['state'] ?? '') === 'pending' || $approvedRevision > $revision
            || ($approvedRevision === $revision && $approvedMethod === $method)) {
            throw new AzHttpError(409, 'This design is already submitted or approved.', 'print_listing_exists');
        }
        $project = json_decode($card['payload'], true, 64, JSON_THROW_ON_ERROR);
        $snapshot = az_creative_card_snapshot($project, az_creative_project_assets($project, $owner));
        az_print_sheet_file(az_creative_asset($outside, $owner));
        az_print_sheet_file(az_creative_asset($inside, $owner));
        $images = ['faces' => $snapshot['faces'], 'outside' => $outside, 'inside' => $inside];
        $submittedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        $db->prepare("INSERT INTO creative_print_editions(id,card_id,owner_id,card_revision,title,description,price_cents,
            print_size,images,request_hash,print_method,state,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'pending',?)")
            ->execute([$id,$cardId,$owner,$revision,$title,$description,$price,$snapshot['size'],json_encode($images, JSON_THROW_ON_ERROR),$hash,$method,$submittedAt]);
        $link = $db->prepare('INSERT INTO creative_print_asset_refs(asset_id,edition_id) VALUES(?,?)');
        foreach (array_unique([$outside,$inside,...array_values($snapshot['faces'])]) as $asset) $link->execute([$asset,$id]);
        return ['id' => $id, 'state' => 'pending'];
    });
}

function az_print_withdraw(array $actor, array $body): array
{
    $row = az_print_edition(az_creative_project_id($body['id'] ?? null));
    if ((int)$row['owner_id'] !== (int)$actor['id']) throw new AzHttpError(404, 'Print listing unavailable.', 'print_listing_missing');
    $query = az_db()->prepare("UPDATE creative_print_editions SET state='withdrawn',reviewed_at=? WHERE id=? AND state='pending'");
    $query->execute([az_now(),$row['id']]);
    if ($query->rowCount() !== 1 && $row['state'] !== 'withdrawn') {
        throw new AzHttpError(409, 'This listing has already been reviewed.', 'print_listing_reviewed');
    }
    return ['id' => $row['id'], 'state' => 'withdrawn'];
}

function az_print_review(array $actor, array $body): array
{
    az_commerce_admin($actor);
    $id = az_creative_project_id($body['id'] ?? null);
    $decision = az_enum($body['decision'] ?? '', ['approved','declined'], 'Listing decision');
    $note = az_text($body['note'] ?? '', 500, 'Review note');
    if ($decision === 'declined' && $note === '') throw new AzHttpError(400, 'Explain what the creator should revise.', 'review_note_required');
    $db = az_db();
    return az_creator_club_write($db, function () use ($db,$actor,$id,$decision,$note): array {
        $row = az_print_edition($id);
        $query = $db->prepare('SELECT product_id FROM creative_print_products WHERE card_id=?');
        $query->execute([$row['card_id']]);
        $productId = $query->fetchColumn() ?: null;
        if ($row['state'] === $decision) return ['id' => $id, 'state' => $decision, 'productId' => $productId];
        $query = $db->prepare("UPDATE creative_print_editions SET state=?,review_note=?,reviewer_id=?,reviewed_at=? WHERE id=? AND state='pending'");
        $query->execute([$decision,$note,$actor['id'],az_now(),$id]);
        if ($query->rowCount() !== 1) throw new AzHttpError(409, 'This listing has already been reviewed.', 'print_listing_reviewed');
        if ($decision === 'approved') {
            $creator = az_account_user((int)$row['owner_id']);
            if (!$creator || !az_creative_can_author($creator)) throw new AzHttpError(409, 'The creator account is unavailable.', 'creator_unavailable');
            $product = $productId ? az_commerce_row($productId) : null;
            $details = ['title' => $row['title'], 'description' => $row['description'], 'priceCents' => (int)$row['price_cents'],
                'checkoutMode' => 'stripe', 'state' => $product['state'] ?? 'draft', 'commissionBps' => (int)($product['commission_bps'] ?? 0)];
            if ($product) {
                az_commerce_product_save($actor, $details + ['id' => $productId, 'revision' => (int)$product['revision']]);
                $db->prepare('UPDATE creative_print_products SET edition_id=? WHERE product_id=?')->execute([$id,$productId]);
            } else {
                $category = array_key_exists('gifts', az_shop_categories()) ? 'gifts' : 'other';
                $productId = az_shop_admin_product_save($actor, $details + [
                    'category' => $category, 'tagline' => $row['print_size'] . ' printed card',
                    'fulfillmentSettings' => ['stockMode' => 'tracked', 'stockOnHand' => 0],
                ])['id'];
                $db->prepare('INSERT INTO creative_print_products(product_id,card_id,edition_id) VALUES(?,?,?)')
                    ->execute([$productId,$row['card_id'],$id]);
            }
        }
        return ['id' => $id, 'state' => $decision, 'productId' => $productId];
    });
}

function az_print_product_edition(string $productId): ?array
{
    $db = az_db();
    if (az_schema_version($db) < 70) return null;
    $query = $db->prepare('SELECT e.* FROM creative_print_products p JOIN creative_print_editions e ON e.id=p.edition_id WHERE p.product_id=?');
    $query->execute([$productId]);
    return $query->fetch() ?: null;
}

function az_print_public_edition(string $productId, string $expected = ''): array
{
    az_shop_product_available($productId);
    $edition = az_print_product_edition($productId);
    if (!$edition || $edition['state'] !== 'approved') throw new AzHttpError(404, 'Print listing unavailable.', 'print_listing_missing');
    if ($expected !== '' && $edition['id'] !== $expected) az_print_edition_changed();
    return $edition;
}

function az_print_expected_edition(mixed $value): string
{
    $edition = az_text($value, 32, 'Card edition');
    if ($edition !== '' && !az_valid_id($edition)) throw new AzHttpError(400, 'Invalid card edition.', 'invalid_print_edition');
    return $edition;
}

function az_print_edition_changed(): never
{
    throw new AzHttpError(409, 'This card edition has changed. Review the current listing before purchasing.', 'print_listing_changed');
}

function az_print_product_edition_id(array $product): string
{
    $card = $product['creativeCard'] ?? [];
    return !empty($card['print']) && is_string($card['id'] ?? null) && az_valid_id($card['id']) ? $card['id'] : '';
}

/** Check the exact edition shown by the canonical product view. */
function az_print_product_matches_edition(array $product, string $editionId): bool
{
    return az_valid_id($editionId) && az_print_product_edition_id($product) === $editionId;
}

function az_print_face_path(string $productId, string $edition, string $face): string
{
    return 'card-print-proof.php?product=' . $productId . '&edition=' . $edition . '&face=' . $face;
}

function az_print_product_cards(array $ids): array
{
    $db = az_db();
    if (!$ids || az_schema_version($db) < 70) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $query = $db->prepare("SELECT p.product_id,e.title,e.id FROM creative_print_products p
        JOIN creative_print_editions e ON e.id=p.edition_id WHERE p.product_id IN ($marks) AND e.state='approved'");
    $query->execute($ids);
    $cards = [];
    foreach ($query->fetchAll() as $row) {
        $product = $row['product_id'];
        $cards[$product] = ['id' => $row['id'], 'name' => $row['title'], 'print' => true,
            'url' => 'creator-card.php?print=' . $product . '&printEdition=' . $row['id'],
            'cover' => az_print_face_path($product, $row['id'], 'front')];
    }
    return $cards;
}

function az_print_purchase_edition(PDO $db, string $productId, int $revision, string $expected = ''): ?string
{
    $query = $db->prepare('SELECT l.edition_id,p.revision,e.state FROM creative_print_products l
        JOIN commerce_products p ON p.id=l.product_id JOIN creative_print_editions e ON e.id=l.edition_id WHERE p.id=?');
    $query->execute([$productId]);
    $edition = $query->fetch();
    if ($edition && ((int)$edition['revision'] !== $revision || $edition['state'] !== 'approved')) {
        throw new AzHttpError(409, 'This print listing changed. Review the current product and try again.', 'print_listing_changed');
    }
    if ($expected !== '' && ($edition['edition_id'] ?? null) !== $expected) az_print_edition_changed();
    return $edition ? $edition['edition_id'] : null;
}

function az_print_pin_checkout(PDO $db, string $attemptId, string $productId, int $revision, string $expected = ''): void
{
    if (az_schema_version($db) < 70) {
        if ($expected !== '') az_print_edition_changed();
        return;
    }
    $edition = az_print_purchase_edition($db,$productId,$revision,$expected);
    if ($edition) $db->prepare('INSERT INTO creative_print_checkouts(attempt_id,edition_id) VALUES(?,?)')->execute([$attemptId,$edition]);
}

function az_print_check_checkout_retry(PDO $db, string $attemptId, string $expected): void
{
    if ($expected === '') return;
    if (az_schema_version($db) < 70) az_print_edition_changed();
    $query = $db->prepare('SELECT edition_id FROM creative_print_checkouts WHERE attempt_id=?');
    $query->execute([$attemptId]);
    if ($query->fetchColumn() !== $expected) az_print_edition_changed();
}

function az_print_pin_paid_order(PDO $db, string $orderId, string $attemptId): void
{
    if (az_schema_version($db) < 70) return;
    $tracking = az_stripe_has_column($db, 'creative_print_orders', 'print_state');
    $columns = $tracking ? 'order_id,edition_id,print_state' : 'order_id,edition_id';
    $values = $tracking ? "?,edition_id,'queued'" : '?,edition_id';
    $db->prepare("INSERT INTO creative_print_orders($columns)
        SELECT $values FROM creative_print_checkouts WHERE attempt_id=?")->execute([$orderId,$attemptId]);
}

function az_print_pin_direct_order(PDO $db, string $orderId, array $product, string $expected = ''): void
{
    if (az_schema_version($db) < 70) {
        if ($expected !== '') az_print_edition_changed();
        return;
    }
    $edition = az_print_purchase_edition($db,$product['id'],(int)$product['revision'],$expected);
    if (!$edition) return;
    $sql = az_stripe_has_column($db, 'creative_print_orders', 'print_state')
        ? "INSERT INTO creative_print_orders(order_id,edition_id,print_state) VALUES(?,?,'queued')"
        : 'INSERT INTO creative_print_orders(order_id,edition_id) VALUES(?,?)';
    $db->prepare($sql)->execute([$orderId,$edition]);
}

function az_print_order_paths(PDO $db, array $ids, array $actor): array
{
    if (!$ids || !az_creative_schema_ready($db, 70)) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $method = az_stripe_has_column($db, 'creative_print_editions', 'print_method') ? 'e.print_method' : "'azhottie'";
    $query = $db->prepare("SELECT p.order_id,e.owner_id,$method AS print_method,o.state AS order_state
        FROM creative_print_orders p JOIN commerce_orders o ON o.id=p.order_id JOIN creative_print_editions e ON e.id=p.edition_id
        WHERE o.state IN ('paid','partially_refunded') AND p.order_id IN ($marks)");
    $query->execute($ids);
    $paths = [];
    foreach ($query->fetchAll() as $job) {
        if (az_print_job_can_print($job + ['print_state' => 'previous'], $actor)) {
            $paths[$job['order_id']] = az_url('shop-print-order.php?id=' . $job['order_id']);
        }
    }
    return $paths;
}
