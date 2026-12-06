<?php
declare(strict_types=1);

function az_digital_personalization_fields(array $greeting=[]): void
{
    ?><div class="azh-digital-personalization azh-store-form azh-store-wide">
      <label>To (recipient)<input name="recipient" aria-label="To (recipient)" maxlength="80" value="<?= az_h($greeting['recipient']??'') ?>"></label>
      <label>From (sender)<input name="sender" aria-label="From (sender)" maxlength="80" value="<?= az_h($greeting['sender']??'') ?>"></label>
      <label class="azh-store-wide">Personal message<textarea name="message" aria-label="Personal message" maxlength="2000" rows="4"><?= az_h($greeting['message']??'') ?></textarea></label>
      <label class="azh-store-wide">Opening animation<select name="animation" aria-label="Opening animation"><option value="tap"<?= ($greeting['animation']??'tap')==='tap'?' selected':'' ?>>Open when tapped</option><option value="auto"<?= ($greeting['animation']??'tap')==='auto'?' selected':'' ?>>Open automatically</option></select></label>
    </div><?php
}
function az_digital_page_headers(): void
{
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}
function az_digital_page_error(Throwable $error): string
{
    if (!$error instanceof AzHttpError) {
        az_log_exception($error);
        http_response_code(503);
        return 'Digital cards are temporarily unavailable. Your existing projects and orders are unchanged.';
    }
    http_response_code($error->status);
    return $error->getMessage();
}
function az_digital_edition_hidden(array $edition,string $action): void
{
    az_shop_form_hidden($action);
    ?><input type="hidden" name="id" value="<?= az_h($edition['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$edition['revision'] ?>"><?php
}
function az_digital_edition_status(PDO $db,array $row): string
{
    if ($row['state']!=='approved') return ucfirst($row['state']);
    if (empty($row['product_id'])) return 'Previous approved edition';
    if ($row['product_state']!=='active') return 'Paused';
    if (!az_digital_product_edition($db,$row['product_id'])) return 'Source changed · submit updated edition';
    if (!az_digital_retail_enabled($row['product_id'])) return 'Hidden by Shop settings';
    return 'Listed in Shop';
}
function az_digital_edition_rows(PDO $db,?int $creator,int $page,bool $pendingOnly=false): array
{
    $where=[];$args=[];
    if ($creator!==null) {$where[]='e.creator_id=?';$args[]=$creator;}
    if ($pendingOnly) $where[]="e.state='pending'";
    $q=$db->prepare("SELECT e.id,e.card_id,e.creator_id,e.title,e.description,e.price_cents,e.state,e.revision,e.review_note,e.created_at,
        u.name AS creator_name,b.product_id,p.state AS product_state
        FROM creative_digital_editions e JOIN users u ON u.id=e.creator_id LEFT JOIN creative_digital_products b ON b.edition_id=e.id
        LEFT JOIN commerce_products p ON p.id=b.product_id WHERE ".($where?implode(' AND ',$where):'1=1').
        " ORDER BY CASE WHEN e.state='pending' THEN 0 ELSE 1 END,e.created_at DESC,e.id DESC LIMIT 25 OFFSET ".(($page-1)*24));
    $q->execute($args);$rows=$q->fetchAll();
    return ['items'=>array_slice($rows,0,24),'more'=>count($rows)>24];
}
function az_digital_creator_totals(PDO $db,int $creator): array
{
    $q=$db->prepare("SELECT d.mode,COUNT(*) AS orders,
        COALESCE(SUM(o.amount_cents),0) AS paid_cents,COALESCE(SUM(o.refunded_cents),0) AS refunded_cents,
        COALESCE(SUM(CASE WHEN o.state='disputed' THEN o.amount_cents-o.refunded_cents ELSE 0 END),0) AS disputed_cents
        FROM creative_digital_deliveries d JOIN creative_digital_editions e ON e.id=d.edition_id
        JOIN commerce_orders o ON o.id=d.order_id AND o.provider='stripe'
        WHERE e.creator_id=? GROUP BY d.mode");
    $q->execute([$creator]);return $q->fetchAll();
}
