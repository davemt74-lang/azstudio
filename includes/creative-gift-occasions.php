<?php
declare(strict_types=1);

function az_gift_date(mixed $value): string
{
    $date=az_text($value,10,'Occasion date');
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));
    if (!$d||$d->format('Y-m-d')!==$date)throw new AzHttpError(400,'Choose a valid occasion date.','gift_date_invalid');
    return $date;
}
function az_gift_occurrence_epoch(string $date,DateTimeZone $zone,int $lead): int
{
    // A local in-account reminder at 9am. Calendar subtraction preserves the
    // intended local day across daylight-saving transitions.
    $d=new DateTimeImmutable($date.'T09:00:00',$zone);
    return $d->modify('-'.$lead.' days')->getTimestamp();
}
function az_gift_annual_date(string $monthDay,int $year): string
{
    [$month,$day]=array_map('intval',explode('-',$monthDay));
    if ($month===2&&$day===29&&!checkdate(2,29,$year))$day=28;
    return sprintf('%04d-%02d-%02d',$year,$month,$day);
}
function az_gift_occasion(PDO $db,int $owner,string $id): array
{
    $q=$db->prepare('SELECT * FROM creative_gift_occasions WHERE id=? AND owner_id=?');$q->execute([az_creative_project_id($id),$owner]);
    return $q->fetch()?:az_gift_missing();
}
function az_gift_occasion_manage(array $actor,array $body): string
{
    $db=az_gift_db();$owner=(int)$actor['id'];az_creator_club_require_active($actor,$db);
    $action=az_enum($body['action']??'',['occasionCreate','occasionEdit','occasionPause','occasionDelete'],'Occasion action');
    return az_gift_write($db,$owner,function()use($db,$owner,$action,$body):string {
        return az_gift_request($db,$owner,$action,$body,function(string $requestKey,string $fingerprint)use($db,$owner,$action,$body):string {
            $old=null;
            if ($action!=='occasionCreate') {
                $old=az_gift_occasion($db,$owner,az_creative_project_id($body['occasionId']??null));
                if ((int)$old['revision']!==az_integer($body['revision']??0,1,PHP_INT_MAX,'Reminder revision'))az_gift_conflict('This occasion changed. Refresh before editing.');
                if ($action==='occasionDelete') {
                    $db->prepare('DELETE FROM creative_gift_occasions WHERE id=? AND owner_id=?')->execute([$old['id'],$owner]);return $old['id'];
                }
                if ($action==='occasionPause') {
                    $db->prepare('UPDATE creative_gift_occasions SET active=0,revision=revision+1,updated_at=? WHERE id=? AND owner_id=?')
                        ->execute([az_now(),$old['id'],$owner]);return $old['id'];
                }
            } else {
                $q=$db->prepare('SELECT COUNT(*) FROM creative_gift_occasions WHERE owner_id=?');$q->execute([$owner]);
                if ((int)$q->fetchColumn()>=100)throw new AzHttpError(400,'Save up to 100 occasions. Remove an old reminder first.','gift_occasion_limit');
            }
            $label=az_creative_library_text($body['label']??'',120,'an occasion name',true);
            $kind=az_enum($body['kind']??'',['birthday','anniversary','other'],'Occasion type');
            $zone=az_gift_zone($body['zone']??'America/Phoenix');$date=az_gift_date($body['date']??'');
            $today=(new DateTimeImmutable('now',$zone))->format('Y-m-d');
            if ($date<$today||$date>(new DateTimeImmutable('now',$zone))->modify('+2 years')->format('Y-m-d'))
                throw new AzHttpError(400,'Choose an occasion from today through the next two years.','gift_date_invalid');
            $annual=az_bool($body['annual']??false,'Repeat yearly');$lead=az_integer($body['leadDays']??7,0,30,'Days before occasion');
            // Keep the original February 29 for an unchanged yearly reminder in a non-leap year.
            $monthDay=$old&&$annual&&$date===$old['occurrence_date']&&(int)$old['annual']===1?$old['month_day']:substr($date,5);
            $last=$old['last_notified_date']??null;
            // Editing an already-notified occurrence never sends a duplicate reminder.
            if ($last===$date) {
                if ($annual)$date=az_gift_annual_date($monthDay,(int)substr($date,0,4)+1);
                else throw new AzHttpError(409,'This one-time occasion has already been reminded. Choose a new date.','gift_occasion_notified');
            }
            $due=az_gift_occurrence_epoch($date,$zone,$lead);
            $id=$old['id']??az_id();$now=az_now();
            if ($old)$db->prepare('UPDATE creative_gift_occasions SET label=?,kind=?,month_day=?,occurrence_date=?,zone=?,lead_days=?,annual=?,active=1,next_epoch=?,revision=revision+1,updated_at=? WHERE id=? AND owner_id=?')
                ->execute([$label,$kind,$monthDay,$date,$zone->getName(),$lead,$annual?1:0,$due,$now,$id,$owner]);
            else $db->prepare('INSERT INTO creative_gift_occasions(id,owner_id,creation_request_key,creation_fingerprint,label,kind,month_day,occurrence_date,zone,lead_days,annual,next_epoch,created_at,updated_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$owner,$requestKey,$fingerprint,$label,$kind,$monthDay,$date,$zone->getName(),$lead,$annual?1:0,$due,$now,$now]);
            return $id;
        });
    });
}
function az_gift_occasion_rows(PDO $db,int $owner): array
{
    $q=$db->prepare('SELECT * FROM creative_gift_occasions WHERE owner_id=? ORDER BY active DESC,next_epoch,id LIMIT 100');
    $q->execute([$owner]);return $q->fetchAll();
}
function az_gift_reminders_run(PDO $db,int $limit,int $now): int
{
    $q=$db->prepare('SELECT id,owner_id FROM creative_gift_occasions WHERE active=1 AND next_epoch<=? ORDER BY next_epoch,id LIMIT '.max(1,min(50,$limit)));
    $q->execute([$now]);$count=0;
    foreach ($q->fetchAll() as $candidate) {
        $owner=(int)$candidate['owner_id'];
        $count+=az_gift_write($db,$owner,function()use($db,$candidate,$owner,$now):int {
            $q=$db->prepare('SELECT * FROM creative_gift_occasions WHERE id=? AND owner_id=?');$q->execute([$candidate['id'],$owner]);$row=$q->fetch();
            if (!$row||!(int)$row['active']||(int)$row['next_epoch']>$now)return 0;
            $user=az_account_user($owner);
            if (!$user||$user['status']!=='active') {
                $db->prepare('UPDATE creative_gift_occasions SET active=0,revision=revision+1,updated_at=? WHERE id=?')->execute([az_now(),$row['id']]);
                return 0;
            }
            $zone=new DateTimeZone($row['zone']);$today=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('Y-m-d');
            $date=$row['occurrence_date'];$sent=0;$last=$row['last_notified_date'];
            // Do not surprise the user with old occasions after downtime. Roll
            // an annual reminder forward, or archive a missed one-time event.
            if ($date>=$today&&$last!==$date) {
                $title=ucfirst($row['kind']).' reminder';
                az_commerce_queue('gift-occasion:'.$row['id'].':'.$date,$owner,$owner,'gift_occasion',$title,
                    $row['label'].' · '.(new DateTimeImmutable($date,$zone))->format('M j, Y').'. Choose a greeting when you are ready.',
                    'digital-gifts.php?view=occasions',true,$db);
                $last=$date;$sent=1;
            }
            if ((int)$row['annual']) {
                $year=max((int)substr($date,0,4)+1,(int)substr($today,0,4));
                $next=az_gift_annual_date($row['month_day'],$year);
                if ($next<$today)$next=az_gift_annual_date($row['month_day'],$year+1);
                $due=az_gift_occurrence_epoch($next,$zone,(int)$row['lead_days']);
                $db->prepare('UPDATE creative_gift_occasions SET occurrence_date=?,next_epoch=?,last_notified_date=?,revision=revision+1,updated_at=? WHERE id=?')
                    ->execute([$next,$due,$last,az_now(),$row['id']]);
            } else $db->prepare('UPDATE creative_gift_occasions SET active=0,last_notified_date=?,revision=revision+1,updated_at=? WHERE id=?')
                ->execute([$last,az_now(),$row['id']]);
            return $sent;
        });
    }
    return $count;
}
const AZ_GIFT_REACTIONS=['thanks'=>'Thank you!','loved'=>'I loved it!','thoughtful'=>'That was so thoughtful.'];
function az_gift_thanks_exists(PDO $db,array $card): bool
{
    $q=$db->prepare('SELECT 1 FROM creative_gift_thanks WHERE delivery_id=? AND share_fingerprint=?');
    $q->execute([$card['id'],az_gift_share_fingerprint($card)]);return (bool)$q->fetchColumn();
}
function az_gift_thanks_send(string $token,array $body): void
{
    $db=az_db();if (!az_gift_ready($db))az_gift_missing();
    $reaction=az_enum($body['reaction']??'',array_keys(AZ_GIFT_REACTIONS),'Your reply');
    $message=az_creative_library_text($body['message']??'',300,'a thank-you note');
    $prior=az_digital_delivery_public($token)['greeting'];$owner=(int)$prior['owner_id'];
    az_gift_write($db,$owner,function()use($db,$token,$owner,$reaction,$message):void {
        // Only someone with the current, still-viewable bearer link can reply.
        $card=az_digital_delivery_public($token)['greeting'];
        if ((int)$card['owner_id']!==$owner)az_gift_missing();
        if (az_gift_thanks_exists($db,$card))return;
        $id=az_id();
        $db->prepare('INSERT INTO creative_gift_thanks(id,owner_id,delivery_id,share_fingerprint,response_ciphertext,created_at) VALUES(?,?,?,?,?,?)')
            ->execute([$id,$owner,$card['id'],az_gift_share_fingerprint($card),az_gift_seal('thanks',$id,['reaction'=>$reaction,'message'=>$message]),az_now()]);
        az_commerce_queue('gift-thanks:'.$id,$owner,$owner,'gift_thanks','A digital card thank-you',
            'Someone with your private greeting link sent an optional thank-you. View it in your delivery history.','digital-gifts.php?card='.$card['id'],true,$db);
    });
}
function az_gift_thanks_rows(PDO $db,int $owner,?string $cardId,int $page=1): array
{
    $q=$db->prepare('SELECT t.*,e.title FROM creative_gift_thanks t JOIN creative_digital_deliveries d ON d.id=t.delivery_id AND d.owner_id=t.owner_id
        JOIN creative_digital_editions e ON e.id=d.edition_id WHERE t.owner_id=?'.($cardId?' AND t.delivery_id=?':'').
        ' ORDER BY t.created_at DESC,t.id DESC LIMIT 25 OFFSET '.(($page-1)*24));
    $q->execute($cardId?[$owner,$cardId]:[$owner]);$rows=$q->fetchAll();$more=count($rows)>24;
    foreach($rows as &$row) {
        try {$row['reply']=az_gift_open('thanks',$row['id'],$row['response_ciphertext']);}
        catch(Throwable $e){$row['reply']=['reaction'=>'','message'=>'Reply unavailable.'];}
    }
    unset($row);return ['items'=>array_slice($rows,0,24),'more'=>$more];
}
