<?php
declare(strict_types=1);
function az_gift_local(int $epoch,string $zone,string $format='M j, Y · g:i a T'): string
{
    return (new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone($zone))->format($format);
}
function az_gift_status_label(array $job): string
{
    if ($job['status']==='queued')return (int)$job['due_epoch']>time()?'Scheduled':'Queued';
    return ['retry_wait'=>'Waiting for retry','blocked'=>'Delivery paused','accepted'=>'Sent · accepted by mail server','failed'=>'Failed',
        'uncertain'=>'Needs review · may have been accepted','cancelled'=>'Cancelled','suppressed'=>'Not sent · access or address unavailable',
        'expired'=>'Delivery window passed','sending'=>'Sending'][$job['status']]??'Unavailable';
}
function az_gift_zone_field(string $selected='America/Phoenix',bool $browserDefault=false): void
{
    ?><label>Time zone<select name="zone" aria-label="Time zone"<?= $browserDefault?' data-gift-browser-zone':'' ?>>
    <?php foreach(DateTimeZone::listIdentifiers(DateTimeZone::ALL) as $zone): ?><option value="<?= az_h($zone) ?>"<?= $selected===$zone?' selected':'' ?>><?= az_h($zone) ?></option><?php endforeach; ?></select></label><?php
}
function az_gift_send_fields(array $card,array $user,?array $job=null): void
{
    $zone=$job['zone']??'America/Phoenix';
    $scheduled=$job&&(int)$job['due_epoch']>time();
    $email=$card['mode']==='test'?(string)$user['email']:($job['email']??'');
    ?>
    <label class="azh-store-wide">Recipient email<input type="email" name="email" aria-label="Recipient email" maxlength="254" autocomplete="email" required value="<?= az_h($email) ?>"<?= $card['mode']==='test'?' readonly':'' ?>></label>
    <?php if($card['mode']==='test'): ?><p class="azh-store-wide azh-gift-help">Test greeting: only your own signed-in account email may receive it.</p><?php endif; ?>
    <fieldset class="azh-store-wide azh-gift-timing"><legend>Delivery timing</legend>
        <label><input type="radio" name="when" value="now"<?= !$scheduled?' checked':'' ?>> Send now</label>
        <label><input type="radio" name="when" value="schedule"<?= $scheduled?' checked':'' ?>> Schedule delivery</label>
    </fieldset>
    <div class="azh-store-wide azh-gift-date-fields" data-gift-schedule>
        <label>Delivery date and time<input type="datetime-local" name="localTime" aria-label="Delivery date and time" value="<?= $scheduled?az_h(az_gift_local((int)$job['due_epoch'],$zone,'Y-m-d\TH:i')):'' ?>"></label>
        <?php az_gift_zone_field($zone,$job===null); ?>
        <small>Choose the recipient’s local delivery time. The private worker sends due greetings when it next runs.</small>
    </div>
    <label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="confirm" value="1" required>I confirm this address may receive my personal greeting.</label>
    <?php
}
function az_gift_action_hidden(array $job,string $action): void
{
    az_shop_form_hidden($action);
    ?><input type="hidden" name="cardId" value="<?= az_h($job['delivery_id']) ?>"><input type="hidden" name="jobId" value="<?= az_h($job['id']) ?>"><input type="hidden" name="revision" value="<?= (int)$job['revision'] ?>"><?php
}
function az_gift_occasion_fields(?array $occasion=null): void
{
    ?><label class="azh-store-wide">Occasion name<input name="label" aria-label="Occasion name" maxlength="120" required value="<?= az_h($occasion['label']??'') ?>" placeholder="Sam’s birthday"></label>
    <label>Occasion type<select name="kind" aria-label="Occasion type"><?php foreach(['birthday'=>'Birthday','anniversary'=>'Anniversary','other'=>'Other occasion'] as $key=>$label): ?><option value="<?= $key ?>"<?= ($occasion['kind']??'birthday')===$key?' selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
    <label>Occasion date<input type="date" name="date" aria-label="Occasion date" required value="<?= az_h($occasion['occurrence_date']??'') ?>"></label>
    <?php az_gift_zone_field($occasion['zone']??'America/Phoenix',$occasion===null); ?>
    <label>Remind me this many days before<input name="leadDays" type="number" aria-label="Days before occasion" min="0" max="30" required value="<?= (int)($occasion['lead_days']??7) ?>"></label>
    <label class="azh-store-wide azh-store-checkbox"><input type="checkbox" name="annual" value="1"<?= ($occasion===null||(int)$occasion['annual'])?' checked':'' ?>> Repeat yearly</label>
    <?php
}
function az_gift_public_start(string $title): void
{
    az_digital_page_headers();
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'self'; form-action 'self'");
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= az_h($title) ?> · AZHottie</title><link rel="stylesheet" href="assets/creative-gifts.css?v=1.81.0"></head><body class="azh-gift-public"><main class="azh-gift-public-panel"><p class="azh-gift-brand">AZHOTTIE.</p><h1><?= az_h($title) ?></h1><?php
}
function az_gift_public_end(): void { ?></main></body></html><?php }
