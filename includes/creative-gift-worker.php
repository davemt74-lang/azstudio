<?php
declare(strict_types=1);

/** A queued instruction is not authority to send: recheck payment, membership,
 * account status, recipient consent and exact private link immediately before SMTP. */
function az_gift_send_target(PDO $db,array $job): ?array
{
    if(!az_gift_ready($db))throw new AzHttpError(503,'Digital gifting is temporarily unavailable.','gift_pending');
    try {
        $owner=(int)$job['owner_id'];$card=az_gift_card_row($db,$owner,$job['delivery_id']);
        if (!az_gift_card_available($db,$card)||$card['mode']!==$job['mode']||
            !hash_equals($job['share_fingerprint'],az_gift_share_fingerprint($card)))return null;
        $email=az_gift_email(az_gift_open('email',$job['id'],$job['recipient_ciphertext'])['email']??'');
        if (!hash_equals($job['recipient_key'],az_gift_email_key($email))||az_gift_blocked($db,$job['recipient_key']))return null;
        $buyer=az_account_user($owner);
        if (!$buyer||$buyer['status']!=='active'||($job['mode']==='test'&&strtolower($email)!==strtolower($buyer['email'])))return null;
        return ['email'=>$email,'href'=>'digital-card.php?delivery='.$card['share_token'],'optout'=>'digital-gift-optout.php?token='.$job['optout_token']];
    } catch (AzHttpError $e) {
        if (in_array($e->status,[400,401,403,404,409],true))return null;
        throw $e;
    }
}
function az_gift_message(array $job,array $target,array $cfg): array
{
    $base=rtrim($cfg['base'],'/');$url=$base.'/'.$target['href'];$optout=$base.'/'.$target['optout'];
    $subject=$job['mode']==='test'?'AZHottie digital greeting · Test delivery':'A digital greeting for you';
    $intro=$job['mode']==='test'?'You requested this test greeting for your own account email.':'An AZHottie member sent you a personal digital card.';
    // No recipient name, personal note, buyer email, payment info or artwork in
    // the email itself. The recipient opens the still-authorized private URL.
    $html='<!doctype html><html lang="en"><body><h1>'.az_h($subject).'</h1><p>'.az_h($intro).'</p><p><a href="'.az_h($url).'">Open your digital card</a></p><p>No account or payment details are required. Anyone you share this private link with can open the greeting while it is available.</p><p><a href="'.az_h($optout).'">Stop receiving digital gift emails</a></p><p>'.az_h($cfg['fromName']).'</p></body></html>';
    $plain=$subject."\n\n".$intro."\n\nOpen your card: ".$url."\n\nNo account or payment details are required.\nStop receiving digital gift emails: ".$optout;
    return ['subject'=>$subject,'html'=>$html,'plain'=>$plain];
}
function az_gift_transport(array $job,array $target,array $cfg): array
{
    $message=az_gift_message($job,$target,$cfg);
    if (PHP_SAPI==='cli'&&isset($GLOBALS['az_gift_test_transport'])&&is_callable($GLOBALS['az_gift_test_transport']))
        return ($GLOBALS['az_gift_test_transport'])($job,$target,$cfg,$message);
    return az_shop_smtp_send($job['id'],$target['email'],$cfg,$message['subject'],$message['html'],$message['plain']);
}
function az_gift_worker_status(PDO $db,array $job,string $status,string $code,int $next): void
{
    $q=$db->prepare('UPDATE creative_gift_jobs SET status=?,result_code=?,next_epoch=?,lease_epoch=NULL,revision=revision+1,updated_at=? WHERE id=? AND revision=?');
    $q->execute([$status,$code,$next,az_now(),$job['id'],$job['revision']]);
    if ($q->rowCount()!==1)az_gift_conflict();
}
function az_gift_claim(PDO $db,array $candidate,array $cfg,int $now): array
{
    $owner=(int)$candidate['owner_id'];
    return az_gift_write($db,$owner,function()use($db,$candidate,$cfg,$owner,$now):array {
        $job=az_gift_job($db,$owner,$candidate['id']);
        if (!in_array($job['status'],AZ_GIFT_PENDING,true)||(int)$job['next_epoch']>$now)return [];
        if ($now>(int)$job['due_epoch']+86400) {
            az_gift_worker_status($db,$job,'expired','delivery_window_passed',$now);return ['skipped'=>'expired'];
        }
        try {$target=az_gift_send_target($db,$job);}
        catch(Throwable $e) {
            // Do not reveal provider replies or addresses in logs or status.
            az_gift_worker_status($db,$job,'blocked','access_check_pending',$now+300);
            return ['skipped'=>'blocked'];
        }
        if (!$target) {
            az_gift_worker_status($db,$job,'suppressed','access_or_recipient_unavailable',$now);return ['skipped'=>'suppressed'];
        }
        if (!$cfg['ready']||!$cfg['giftsEnabled']) {
            az_gift_worker_status($db,$job,'blocked','gift_email_paused',$now+300);return ['skipped'=>'blocked'];
        }
        // Creation quotas alone are insufficient for jobs scheduled on
        // different days but due at the same time. Bound actual accepted or
        // possibly accepted copies in a rolling window as well.
        foreach([['owner_id',$owner,12],['delivery_id',$job['delivery_id'],3],['recipient_key',$job['recipient_key'],6]] as [$field,$value,$limit]){
            $q=$db->prepare("SELECT COUNT(*) FROM creative_gift_attempts a JOIN creative_gift_jobs j ON j.id=a.job_id
                WHERE j.$field=? AND a.status IN ('sending','accepted','uncertain') AND a.started_at>=?");
            $q->execute([$value,gmdate('Y-m-d\TH:i:s\Z',$now-86400)]);
            if((int)$q->fetchColumn()>=$limit){
                az_gift_worker_status($db,$job,'blocked','delivery_rate_limit',$now+3600);return ['skipped'=>'blocked'];
            }
        }
        $number=(int)$job['attempts']+1;$attempt=az_id();
        $q=$db->prepare("UPDATE creative_gift_jobs SET status='sending',attempts=?,lease_epoch=?,revision=revision+1,updated_at=? WHERE id=? AND revision=?");
        $q->execute([$number,$now,az_now(),$job['id'],$job['revision']]);
        if ($q->rowCount()!==1)az_gift_conflict();
        $db->prepare("INSERT INTO creative_gift_attempts(id,job_id,attempt_number,status,started_at) VALUES(?,?,?,'sending',?)")
            ->execute([$attempt,$job['id'],$number,az_now()]);
        $job['status']='sending';$job['attempts']=$number;$job['revision']=(int)$job['revision']+1;$job['lease_epoch']=$now;
        return ['job'=>$job,'attempt'=>$attempt,'target'=>$target];
    });
}
function az_gift_finish(PDO $db,array $claim,string $status,string $code,int $now): string
{
    $job=$claim['job'];$owner=(int)$job['owner_id'];
    return az_gift_write($db,$owner,function()use($db,$job,$claim,$owner,$status,$code,$now):string {
        $fresh=az_gift_job($db,$owner,$job['id']);
        if ($fresh['status']!=='sending'||(int)$fresh['attempts']!==(int)$job['attempts'])az_gift_conflict('Send outcome must be reconciled before retrying.');
        $final=$status==='failed'&&(int)$fresh['attempts']<5?'retry_wait':$status;
        $delay=[1=>60,2=>300,3=>900,4=>3600][(int)$fresh['attempts']]??0;
        $q=$db->prepare("UPDATE creative_gift_attempts SET status=?,result_code=?,finished_at=? WHERE id=? AND status='sending'");
        $q->execute([$status,$code,az_now(),$claim['attempt']]);if($q->rowCount()!==1)az_gift_conflict('Send attempt changed.');
        $q=$db->prepare("UPDATE creative_gift_jobs SET status=?,result_code=?,next_epoch=?,lease_epoch=NULL,accepted_at=?,revision=revision+1,updated_at=? WHERE id=? AND status='sending' AND attempts=?");
        $q->execute([$final,$code,$now+$delay,$status==='accepted'?az_now():null,az_now(),$job['id'],$job['attempts']]);
        if ($q->rowCount()!==1)az_gift_conflict();
        return $final;
    });
}
function az_gift_recover_worker(PDO $db,int $now): int
{
    return az_gift_write($db,0,function()use($db,$now):int {
        $q=$db->prepare("UPDATE creative_gift_attempts SET status='uncertain',result_code='worker_interrupted',finished_at=? WHERE status='sending'
            AND job_id IN(SELECT id FROM creative_gift_jobs WHERE status='sending' AND lease_epoch<?)");
        $q->execute([az_now(),$now-120]);
        $q=$db->prepare("UPDATE creative_gift_jobs SET status='uncertain',result_code='worker_interrupted',lease_epoch=NULL,revision=revision+1,updated_at=? WHERE status='sending' AND lease_epoch<?");
        $q->execute([az_now(),$now-120]);return $q->rowCount();
    });
}
/** Same private scheduler as receipts, independent queue/lock and bounded batch. */
function az_gift_worker_run(int $limit=20,?int $clock=null): array
{
    $db=az_db();$stats=['ready'=>false,'busy'=>false,'accepted'=>0,'failed'=>0,'retry_wait'=>0,'uncertain'=>0,'blocked'=>0,
        'suppressed'=>0,'expired'=>0,'reminders'=>0];
    if (!az_gift_ready($db))return $stats;
    $stats['ready']=true;$now=$clock??time();
    az_prepare_storage();$lock=@fopen(AZ_STORAGE.'/gift-mail-worker.lock','c+b');
    if (!$lock||!flock($lock,LOCK_EX|LOCK_NB)) {
        if ($lock)fclose($lock);$stats['busy']=true;return $stats;
    }
    try {
        $db->prepare('UPDATE creative_gift_health SET last_started=? WHERE id=1')->execute([az_now()]);
        $stats['uncertain']+=az_gift_recover_worker($db,$now);
        $stats['reminders']=az_gift_reminders_run($db,$limit,$now);
        for($i=0;$i<max(1,min(50,$limit));$i++) {
            $q=$db->prepare("SELECT id,owner_id FROM creative_gift_jobs WHERE status IN ('queued','retry_wait','blocked') AND next_epoch<=? ORDER BY next_epoch,id LIMIT 1");
            $q->execute([$now]);$candidate=$q->fetch();$q->closeCursor();if(!$candidate)break;
            $cfg=az_shop_mail_settings();$claim=az_gift_claim($db,$candidate,$cfg,$now);
            if (!$claim)continue;
            if (isset($claim['skipped'])) {$stats[$claim['skipped']]++;continue;}
            // Re-check immediately before the irreversible SMTP operation. An
            // in-flight message cannot be recalled; link revocation still wins.
            try {
                $target=az_gift_send_target($db,$claim['job']);
                $currentCfg=az_shop_mail_settings();
                if (!$target) $result=['status'=>'suppressed','code'=>'access_or_recipient_unavailable'];
                elseif (!$currentCfg['ready']||!$currentCfg['giftsEnabled'])$result=['status'=>'blocked','code'=>'gift_email_paused'];
                else $result=az_gift_transport($claim['job'],$target,$currentCfg);
            } catch(Throwable $e) {
                // A transport exception may have occurred after SMTP DATA.
                $result=['status'=>'uncertain','code'=>'smtp_uncertain'];
            }
            $allowed=['accepted','failed','uncertain','suppressed','blocked'];
            $status=in_array($result['status']??null,$allowed,true)?$result['status']:'uncertain';
            $codes=['accepted','smtp_rejected','smtp_unavailable','smtp_uncertain','access_or_recipient_unavailable','gift_email_paused'];
            $code=in_array($result['code']??null,$codes,true)?$result['code']:'smtp_uncertain';
            // A configuration pause between claim and transport gets a later
            // eligibility check, not a rapid repeat inside this batch.
            $final=az_gift_finish($db,$claim,$status,$code,$status==='blocked'?$now+300:$now);
            $stats[$final]++;
        }
        $db->prepare('UPDATE creative_gift_health SET last_finished=?,result_json=? WHERE id=1')
            ->execute([az_now(),json_encode($stats,JSON_THROW_ON_ERROR)]);
        return $stats;
    } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function az_gift_worker_safe(int $limit=20): array
{
    try {return az_gift_worker_run($limit);}
    catch(Throwable $e){error_log('AZHottie gift worker failed: '.get_class($e));return ['ready'=>false,'error'=>'gift_worker_unavailable'];}
}
function az_gift_admin_stats(PDO $db): array
{
    if (!az_gift_ready($db))return ['ready'=>false,'counts'=>[],'health'=>[]];
    $counts=array_column($db->query('SELECT status,COUNT(*) AS total FROM creative_gift_jobs GROUP BY status')->fetchAll(),'total','status');
    $health=$db->query('SELECT last_started,last_finished,result_json FROM creative_gift_health WHERE id=1')->fetch()?:[];
    return ['ready'=>true,'counts'=>$counts,'health'=>$health];
}
