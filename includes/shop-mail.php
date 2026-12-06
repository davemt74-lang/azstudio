<?php
declare(strict_types=1);
require_once AZ_ROOT.'/third-party/phpmailer/Exception.php';
require_once AZ_ROOT.'/third-party/phpmailer/SMTP.php';
require_once AZ_ROOT.'/third-party/phpmailer/PHPMailer.php';

final class AzShopSMTP extends \PHPMailer\PHPMailer\SMTP
{
    public bool $dataStarted=false;
    public bool $accepted=false;
    public bool $rejected=false;
    public function data($msg_data)
    {
        $this->dataStarted=true;
        try{$ok=parent::data($msg_data);$this->accepted=$ok;$this->rejected=!$ok&&preg_match('/\A[45][0-9]{2}/',$this->getLastReply())===1;return $ok;}
        catch(Throwable $e){$this->rejected=preg_match('/\A[45][0-9]{2}/',$this->getLastReply())===1;throw $e;}
    }
}
function az_shop_mail_settings(): array
{
    $stored=is_file(AZ_STORAGE.'/mail-settings.php')?require AZ_STORAGE.'/mail-settings.php':[];if(!is_array($stored))$stored=[];
    $keys=['enabled'=>'AZH_SMTP_ENABLED','giftsEnabled'=>'AZH_GIFT_EMAIL_ENABLED','host'=>'AZH_SMTP_HOST','port'=>'AZH_SMTP_PORT','username'=>'AZH_SMTP_USERNAME','password'=>'AZH_SMTP_PASSWORD','fromEmail'=>'AZH_SMTP_FROM_EMAIL','fromName'=>'AZH_SMTP_FROM_NAME','base'=>'AZH_MAIL_SITE_URL'];
    $out=array_replace(['revision'=>0,'enabled'=>false,'giftsEnabled'=>false,'host'=>'','port'=>465,'username'=>'','password'=>'','fromEmail'=>'','fromName'=>'AZHottie','base'=>az_stripe_config()['base']],$stored);$overrides=[];
    foreach($keys as $key=>$env){$value=getenv($env);if($value!==false&&$value!==''){$out[$key]=$value;$overrides[]=$env;}}
    $out['enabled']=filter_var($out['enabled'],FILTER_VALIDATE_BOOLEAN);$out['giftsEnabled']=filter_var($out['giftsEnabled'],FILTER_VALIDATE_BOOLEAN);$out['port']=(int)$out['port'];$out['overrides']=$overrides;
    $out['ready']=$out['enabled']&&az_shop_mail_valid_config($out);return $out;
}
function az_shop_mail_valid_config(array $cfg): bool
{
    $url=parse_url((string)$cfg['base']);
    return is_string($cfg['host'])&&preg_match('/\A(?=.{1,253}\z)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/iD',$cfg['host'])===1
        &&in_array((int)$cfg['port'],[465,587],true)&&is_string($cfg['username'])&&$cfg['username']!==''&&is_string($cfg['password'])&&$cfg['password']!==''
        &&!preg_match('/[\r\n\0]/',$cfg['username'].$cfg['password'].$cfg['fromEmail'].$cfg['fromName'])
        &&filter_var($cfg['fromEmail'],FILTER_VALIDATE_EMAIL)!==false&&is_array($url)&&($url['scheme']??'')==='https'&&!empty($url['host'])
        &&!isset($url['user'])&&!isset($url['pass'])&&!isset($url['query'])&&!isset($url['fragment']);
}
function az_shop_mail_audit(int $actor,?string $mail,string $action,string $detail): void
{
    az_db()->prepare('INSERT INTO shop_mail_audit(id,actor_id,mail_id,action,detail,created_at) VALUES(?,?,?,?,?,?)')->execute([az_id(),$actor,$mail,$action,mb_safe_trim($detail,240),az_now()]);
}
function az_shop_mail_settings_save(array $user,array $body): void
{
    $user=az_feed_engagement_actor($user);az_commerce_admin($user);$lock=az_community_lock();
    try{
        $old=az_shop_mail_settings();$revision=az_integer($body['revision']??0,0,PHP_INT_MAX,'Settings revision');
        if($revision!==(int)$old['revision'])throw new AzHttpError(409,'Email settings changed. Reload before saving.','revision_conflict');
        $stored=is_file(AZ_STORAGE.'/mail-settings.php')?require AZ_STORAGE.'/mail-settings.php':[];if(!is_array($stored))$stored=[];
        $password=az_text($body['password']??'',1000,'SMTP password');if($password==='')$password=(string)($stored['password']??'');
        if(az_bool($body['clearPassword']??false,'Clear password'))$password='';
        $cfg=['revision'=>$revision+1,'enabled'=>az_bool($body['enabled']??false,'Order emails'),'giftsEnabled'=>az_bool($body['giftsEnabled']??false,'Gift emails'),'host'=>az_text($body['host']??'',253,'SMTP host'),
            'port'=>az_integer($body['port']??465,1,65535,'SMTP port'),'username'=>az_text($body['username']??'',254,'SMTP username'),'password'=>$password,
            'fromEmail'=>az_text($body['fromEmail']??'',254,'Sender email'),'fromName'=>az_text($body['fromName']??'AZHottie',120,'Sender name'),'base'=>rtrim(az_text($body['base']??'',300,'Public site URL'),'/')];
        // Incomplete settings may be saved while disabled; configured values
        // still reject header injection and unsafe URL/transport schemes.
        if(!in_array($cfg['port'],[465,587],true)||preg_match('/[\r\n\0]/',implode('',array_filter($cfg,'is_string'))))throw new AzHttpError(400,'Use SMTP TLS port 465 or STARTTLS port 587 and single-line settings.','invalid_mail_settings');
        $effective=$cfg;foreach(['host'=>'AZH_SMTP_HOST','port'=>'AZH_SMTP_PORT','username'=>'AZH_SMTP_USERNAME','password'=>'AZH_SMTP_PASSWORD','fromEmail'=>'AZH_SMTP_FROM_EMAIL','fromName'=>'AZH_SMTP_FROM_NAME','base'=>'AZH_MAIL_SITE_URL','enabled'=>'AZH_SMTP_ENABLED','giftsEnabled'=>'AZH_GIFT_EMAIL_ENABLED'] as $key=>$env){$value=getenv($env);if($value!==false&&$value!=='')$effective[$key]=$value;}
        if(filter_var($effective['enabled'],FILTER_VALIDATE_BOOLEAN)&&!az_shop_mail_valid_config($effective))throw new AzHttpError(400,'Enter a valid SMTP host, login, sender and public HTTPS site URL before enabling email.','invalid_mail_settings');
        az_prepare_storage();$tmp=tempnam(AZ_STORAGE,'.mail-settings-');if(!$tmp)throw new RuntimeException('Email settings storage unavailable.');
        try{chmod($tmp,0600);if(file_put_contents($tmp,'<?php return '.var_export($cfg,true).";\n",LOCK_EX)===false||!rename($tmp,AZ_STORAGE.'/mail-settings.php'))throw new RuntimeException('Email settings could not be saved.');chmod(AZ_STORAGE.'/mail-settings.php',0600);if(function_exists('opcache_invalidate'))opcache_invalidate(AZ_STORAGE.'/mail-settings.php',true);}
        finally{if(is_file($tmp))unlink($tmp);}
        az_creator_club_write(az_db(),function()use($user):array{az_shop_mail_audit((int)$user['id'],null,'settings_saved','SMTP settings updated. Passwords and provider replies are omitted.');az_db()->prepare("UPDATE shop_order_mail SET status='pending',result_code='',next_epoch=0,revision=revision+1,updated_at=? WHERE status='blocked'")->execute([az_now()]);return [];});
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function az_shop_mail_status(): array
{
    $cfg=az_shop_mail_settings();unset($cfg['password']);$cfg['passwordConfigured']=az_shop_mail_settings()['password']!=='';
    $cfg['worker']=az_db()->query('SELECT last_started,last_finished,result_json FROM shop_mail_worker_health WHERE id=1')->fetch();return $cfg;
}
/** No raw exception/reply, SMTP credentials or recipient address leaves here. */
function az_shop_mail_transport(array $row,array $buyer,array $cfg): array
{
    if(PHP_SAPI==='cli'&&isset($GLOBALS['az_shop_mail_test_transport'])&&is_callable($GLOBALS['az_shop_mail_test_transport']))return ($GLOBALS['az_shop_mail_test_transport'])($row,$buyer,$cfg);
    $url=rtrim($cfg['base'],'/').'/'.$row['href'];
    $html='<!doctype html><html lang="en"><body><h1>'.az_h($row['subject']).'</h1><p>'.nl2br(az_h($row['detail'])).'</p><p><a href="'.az_h($url).'">View your order securely</a></p><p>Sign in to the account that placed the order. Payment details and shipping addresses are available only in your account.</p><p>'.az_h($cfg['fromName']).'</p></body></html>';
    $plain=$row['subject']."\n\n".$row['detail']."\n\nView securely: ".$url."\nSign in to the account that placed the order.";
    return az_shop_smtp_send($row['id'],$buyer['email'],$cfg,$row['subject'],$html,$plain);
}
/** Shared verified-TLS SMTP transport; each queue supplies its own trusted recipient and template. */
function az_shop_smtp_send(string $id,string $email,array $cfg,string $subject,string $html,string $plain): array
{
    $smtp=new AzShopSMTP();$mail=new \PHPMailer\PHPMailer\PHPMailer(true);
    try{
        $mail->isSMTP();$mail->setSMTPInstance($smtp);$mail->Host=$cfg['host'];$mail->Port=(int)$cfg['port'];$mail->SMTPAuth=true;$mail->Username=$cfg['username'];$mail->Password=$cfg['password'];
        $mail->SMTPSecure=(int)$cfg['port']===465?\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS:\PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPAutoTLS=false;$mail->Timeout=15;$smtp->Timelimit=20;$mail->SMTPDebug=0;$mail->SMTPKeepAlive=false;
        $mail->SMTPOptions=['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
        $mail->CharSet='UTF-8';$mail->Encoding='quoted-printable';$mail->setFrom($cfg['fromEmail'],$cfg['fromName']);$mail->addAddress($email);
        $host=(string)parse_url($cfg['base'],PHP_URL_HOST);$mail->MessageID='<azstudio-'.$id.'@'.$host.'>';$mail->Subject=$subject;
        $mail->isHTML(true);$mail->Body=$html;$mail->AltBody=$plain;
        $mail->send();return ['status'=>'accepted','code'=>'accepted','id'=>mb_safe_trim((string)($smtp->getLastTransactionID()?:$mail->getLastMessageID()),150)];
    }catch(Throwable $e){
        if($smtp->accepted)return ['status'=>'accepted','code'=>'accepted','id'=>''];
        return ['status'=>$smtp->dataStarted&&!$smtp->rejected?'uncertain':'failed','code'=>$smtp->dataStarted&&!$smtp->rejected?'smtp_uncertain':($smtp->rejected?'smtp_rejected':'smtp_unavailable'),'id'=>''];
    }finally{$mail->smtpClose();}
}
function az_shop_mail_run(int $limit=20,?string $onlyId=null): array
{
    if($onlyId!==null&&!az_valid_id($onlyId))throw new InvalidArgumentException('Invalid mail id.');
    az_prepare_storage();$worker=fopen(AZ_STORAGE.'/shop-mail-worker.lock','c+b');if(!$worker||!flock($worker,LOCK_EX|LOCK_NB)){if($worker)fclose($worker);return ['busy'=>true,'accepted'=>0,'failed'=>0,'uncertain'=>0,'blocked'=>0,'suppressed'=>0];}
    $stats=['busy'=>false,'accepted'=>0,'failed'=>0,'uncertain'=>0,'blocked'=>0,'suppressed'=>0];
    try{
        $lock=az_community_lock();try{$recovered=az_creator_club_write(az_db(),function():array{
            $old=time()-120;az_db()->prepare("UPDATE shop_order_mail_attempts SET status='uncertain',result_code='worker_interrupted',finished_at=? WHERE status='sending' AND mail_id IN(SELECT id FROM shop_order_mail WHERE status='sending' AND lease_epoch<?)")->execute([az_now(),$old]);
            $q=az_db()->prepare("UPDATE shop_order_mail SET status='uncertain',result_code='worker_interrupted',revision=revision+1,updated_at=? WHERE status='sending' AND lease_epoch<?");$q->execute([az_now(),$old]);$count=$q->rowCount();
            az_db()->prepare('UPDATE shop_mail_worker_health SET last_started=? WHERE id=1')->execute([az_now()]);return ['count'=>$count];
        });$stats['uncertain']+=(int)$recovered['count'];}finally{flock($lock,LOCK_UN);fclose($lock);}
        for($index=0;$index<max(1,min(50,$limit));$index++){
            $cfg=az_shop_mail_settings();
            $lock=az_community_lock();try{$claimed=az_creator_club_write(az_db(),function()use($cfg,$onlyId):array{
                $q=az_db()->prepare("SELECT * FROM shop_order_mail WHERE status IN ('pending','retry_wait') AND next_epoch<=?".($onlyId!==null?' AND id=?':'').' ORDER BY created_at,id LIMIT 1');$q->execute($onlyId!==null?[time(),$onlyId]:[time()]);$row=$q->fetch();if(!$row)return [];
                $buyer=az_account_user((int)$row['buyer_id']);$code='';$status='';
                if(!$buyer||$buyer['status']!=='active'||!filter_var($buyer['email'],FILTER_VALIDATE_EMAIL)){$status='suppressed';$code='recipient_unavailable';}
                elseif($row['kind']!=='test'&&!az_shop_order_preferences((int)$buyer['id'])['email_enabled']){$status='suppressed';$code='preferences_disabled';}
                elseif(!$cfg['ready']){$status='blocked';$code='config_missing';}
                if($status!==''){az_db()->prepare('UPDATE shop_order_mail SET status=?,result_code=?,revision=revision+1,updated_at=? WHERE id=?')->execute([$status,$code,az_now(),$row['id']]);return ['skipped'=>$status];}
                $number=(int)$row['attempts']+1;$attempt=az_id();
                az_db()->prepare("UPDATE shop_order_mail SET status='sending',attempts=?,lease_epoch=?,recipient_ciphertext=?,revision=revision+1,updated_at=? WHERE id=?")->execute([$number,time(),az_local_encrypt(['email'=>$buyer['email']]),az_now(),$row['id']]);
                az_db()->prepare("INSERT INTO shop_order_mail_attempts(id,mail_id,attempt_number,status,started_at) VALUES(?,?,?,'sending',?)")->execute([$attempt,$row['id'],$number,az_now()]);
                return ['row'=>$row,'buyer'=>$buyer,'number'=>$number,'attempt'=>$attempt];
            });}finally{flock($lock,LOCK_UN);fclose($lock);}
            if(!$claimed)break;if(isset($claimed['skipped'])){$stats[$claimed['skipped']]++;continue;}
            try{$result=az_shop_mail_transport($claimed['row'],$claimed['buyer'],$cfg);}catch(Throwable $e){$result=['status'=>'uncertain','code'=>'smtp_uncertain','id'=>''];}
            if(!in_array($result['status']??'', ['accepted','failed','uncertain'],true))$result=['status'=>'uncertain','code'=>'smtp_uncertain','id'=>''];
            $status=$result['status'];$final=$status==='failed'&&$claimed['number']<5?'retry_wait':$status;
            $delay=[1=>60,2=>300,3=>900,4=>3600][$claimed['number']]??21600;
            $code=in_array($result['code']??'',['accepted','smtp_rejected','smtp_unavailable','smtp_uncertain'],true)?$result['code']:'smtp_uncertain';
            $transport=isset($result['id'])&&is_string($result['id'])&&preg_match('/\A[^\x00-\x1f\x7f]{0,150}\z/D',$result['id'])?$result['id']:'';
            $lock=az_community_lock();try{az_creator_club_write(az_db(),function()use($claimed,$final,$status,$code,$transport,$delay):array{
                $now=az_now();az_db()->prepare('UPDATE shop_order_mail_attempts SET status=?,result_code=?,transport_id=?,finished_at=? WHERE id=?')->execute([$status,$code,$transport,$now,$claimed['attempt']]);
                az_db()->prepare("UPDATE shop_order_mail SET status=?,result_code=?,transport_id=?,next_epoch=?,lease_epoch=NULL,accepted_at=?,revision=revision+1,updated_at=? WHERE id=? AND status='sending'")->execute([$final,$code,$transport,time()+$delay,$status==='accepted'?$now:null,$now,$claimed['row']['id']]);return [];
            });}finally{flock($lock,LOCK_UN);fclose($lock);}
            $stats[$status]++;
        }
        az_db()->prepare('UPDATE shop_mail_worker_health SET last_finished=?,result_json=? WHERE id=1')->execute([az_now(),json_encode($stats,JSON_THROW_ON_ERROR)]);return $stats;
    }finally{flock($worker,LOCK_UN);fclose($worker);}
}
function az_shop_mail_row(string $id): array
{
    if(!az_valid_id($id))throw new AzHttpError(404,'Email not found.','not_found');$q=az_db()->prepare('SELECT * FROM shop_order_mail WHERE id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)throw new AzHttpError(404,'Email not found.','not_found');return $r;
}
function az_shop_mail_admin_action(array $user,string $action,array $body): string
{
    $user=az_feed_engagement_actor($user);az_commerce_admin($user);$action=az_enum($action,['test','retry','resend'],'Email action');
    $token=az_text($body['requestToken']??'',32,'Request token');if(!az_valid_id($token))throw new AzHttpError(400,'Refresh and retry this request.','invalid_token');
    $id=$action==='test'?'':az_text($body['mailId']??'',32,'Email');$revision=$action==='test'?0:az_integer($body['revision']??0,1,PHP_INT_MAX,'Email revision');
    $key=hash('sha256',$user['id'].'|'.$token);$fingerprint=hash('sha256',json_encode([$action,$id,$revision,($body['confirmResend']??false)===true],JSON_THROW_ON_ERROR));
    $lock=az_community_lock();try{return az_creator_club_write(az_db(),function()use($user,$action,$id,$revision,$key,$fingerprint,$body):array{
        $q=az_db()->prepare('SELECT * FROM shop_mail_admin_requests WHERE request_key=?');$q->execute([$key]);if($old=$q->fetch()){if($old['fingerprint']!==$fingerprint)throw new AzHttpError(409,'This request token was used for another action.','request_conflict');return ['id'=>$old['mail_id']];}
        if($action==='test'){
            if(!az_shop_mail_settings()['ready'])throw new AzHttpError(409,'Enable valid SMTP settings before sending a test.','mail_not_configured');
            az_account_throttle('shop-mail-test',5,900);
            $new=az_shop_mail_insert((int)$user['id'],'test','AZHottie email setup test','This test was requested from your admin account. Mail-server acceptance does not prove inbox delivery.','shop-notifications.php');
        }else{
            $old=az_shop_mail_row($id);if((int)$old['revision']!==$revision)throw new AzHttpError(409,'This email changed. Reload before acting.','revision_conflict');
            if($action==='retry'){
                if(!in_array($old['status'],['blocked','failed','retry_wait'],true))throw new AzHttpError(409,'Only a confirmed pre-acceptance failure can be retried.','retry_not_safe');
                az_db()->prepare("UPDATE shop_order_mail SET status='pending',next_epoch=0,result_code='',revision=revision+1,updated_at=? WHERE id=?")->execute([az_now(),$id]);$new=$id;
            }else{
                if(!in_array($old['status'],['accepted','uncertain'],true)||($body['confirmResend']??false)!==true)throw new AzHttpError(409,'Explicitly confirm that another copy may reach the customer.','resend_confirmation');
                $new=az_shop_mail_insert((int)$old['buyer_id'],$old['kind']==='test'?'test':'resend',$old['subject'],$old['detail'],$old['href'],null,$id);
            }
        }
        az_db()->prepare('INSERT INTO shop_mail_admin_requests(request_key,fingerprint,mail_id,created_at) VALUES(?,?,?,?)')->execute([$key,$fingerprint,$new,az_now()]);
        az_shop_mail_audit((int)$user['id'],$new,$action,$action==='resend'?'Staff confirmed another copy may reach the current account email.':'Staff requested '.$action.'.');return ['id'=>$new];
    })['id'];}finally{flock($lock,LOCK_UN);fclose($lock);}
}

function az_shop_mail_status_label(string $status): string
{
    return ['pending'=>'Queued','retry_wait'=>'Waiting for retry','blocked'=>'Email setup required','accepted'=>'Accepted by mail server','failed'=>'Failed','uncertain'=>'Needs review','suppressed'=>'Email not sent','sending'=>'Sending'][$status]??$status;
}
