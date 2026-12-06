<?php
declare(strict_types=1);

/** Optional gifting data; no migration runs on the public storefront or viewer. */
const AZ_GIFT_TABLES = ['creative_gift_jobs','creative_gift_attempts','creative_gift_requests',
    'creative_gift_occasions','creative_gift_thanks','creative_gift_blocks','creative_gift_health'];
const AZ_GIFT_PENDING = ['queued','retry_wait','blocked'];

function az_gift_ready(PDO $db): bool
{
    if(az_schema_version($db)<73||!az_creative_tables_ready($db,AZ_GIFT_TABLES))return false;
    try{
        if(!$db->query('SELECT 1 FROM creative_gift_health WHERE id=1')->fetchColumn())return false;
        // Fail closed if a MySQL DDL interruption recreated an empty
        // preference table but has not yet restored the opt-out markers.
        return !$db->query('SELECT 1 FROM creative_gift_jobs j WHERE j.opted_out_at IS NOT NULL
            AND NOT EXISTS(SELECT 1 FROM creative_gift_blocks b WHERE b.recipient_key=j.recipient_key) LIMIT 1')->fetchColumn();
    }
    catch(PDOException $e){az_log_exception($e);return false;}
}
function az_gift_db(): PDO
{
    $db=az_digital_db();
    if (az_gift_ready($db)) return $db;
    $lock=null;
    try {
        if ($db->inTransaction()) throw new RuntimeException('Gift schema cannot be initialized during a transaction.');
        az_prepare_storage();$lock=@fopen(AZ_STORAGE.'/schema-migration.lock','c+b');
        if (!$lock||!flock($lock,LOCK_EX)) throw new RuntimeException('Gift schema lock unavailable.');
        if (az_gift_ready($db)) return $db;
        $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $uid=$mysql?'BIGINT UNSIGNED':'INTEGER';$text=$mysql?'LONGTEXT':'TEXT';
        $suffix=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
        if (!$mysql) $db->beginTransaction();
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_jobs (
            id CHAR(32) PRIMARY KEY,owner_id $uid NOT NULL,delivery_id CHAR(32) NOT NULL,
            parent_id CHAR(32) NULL,creation_request_key CHAR(64) NOT NULL UNIQUE,creation_fingerprint CHAR(64) NOT NULL,
            share_fingerprint CHAR(64) NOT NULL,recipient_key CHAR(64) NOT NULL,
            recipient_ciphertext $text NOT NULL,optout_token CHAR(32) NOT NULL UNIQUE,mode VARCHAR(8) NOT NULL,
            status VARCHAR(16) NOT NULL,result_code VARCHAR(40) NOT NULL DEFAULT '',
            zone VARCHAR(80) NOT NULL,due_epoch BIGINT NOT NULL,next_epoch BIGINT NOT NULL,
            lease_epoch BIGINT NULL,opted_out_at VARCHAR(32) NULL,attempts INTEGER NOT NULL DEFAULT 0,revision INTEGER NOT NULL DEFAULT 1,
            created_epoch BIGINT NOT NULL,created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            accepted_at VARCHAR(32) NULL,
            FOREIGN KEY(owner_id) REFERENCES users(id),FOREIGN KEY(delivery_id) REFERENCES creative_digital_deliveries(id),
            FOREIGN KEY(parent_id) REFERENCES creative_gift_jobs(id)
            ".($mysql?', INDEX gift_jobs_due (status,next_epoch), INDEX gift_jobs_owner (owner_id,created_epoch), INDEX gift_jobs_recipient (recipient_key,created_epoch)':'').")$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_attempts (
            id CHAR(32) PRIMARY KEY,job_id CHAR(32) NOT NULL,attempt_number INTEGER NOT NULL,
            status VARCHAR(16) NOT NULL,result_code VARCHAR(40) NOT NULL DEFAULT '',
            started_at VARCHAR(32) NOT NULL,finished_at VARCHAR(32) NULL,
            UNIQUE(job_id,attempt_number),FOREIGN KEY(job_id) REFERENCES creative_gift_jobs(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_requests (
            request_key CHAR(64) PRIMARY KEY,owner_id $uid NOT NULL,fingerprint CHAR(64) NOT NULL,
            action VARCHAR(24) NOT NULL,target_id CHAR(32) NOT NULL,created_epoch BIGINT NOT NULL,
            FOREIGN KEY(owner_id) REFERENCES users(id)".($mysql?', INDEX gift_requests_owner (owner_id,created_epoch)':'').")$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_occasions (
            id CHAR(32) PRIMARY KEY,owner_id $uid NOT NULL,creation_request_key CHAR(64) NOT NULL UNIQUE,creation_fingerprint CHAR(64) NOT NULL,
            label VARCHAR(120) NOT NULL,kind VARCHAR(16) NOT NULL,
            month_day CHAR(5) NOT NULL,occurrence_date CHAR(10) NOT NULL,zone VARCHAR(80) NOT NULL,
            lead_days INTEGER NOT NULL,annual INTEGER NOT NULL,active INTEGER NOT NULL DEFAULT 1,
            next_epoch BIGINT NOT NULL,last_notified_date CHAR(10) NULL,revision INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL,updated_at VARCHAR(32) NOT NULL,
            FOREIGN KEY(owner_id) REFERENCES users(id)".($mysql?', INDEX gift_occasions_due (active,next_epoch)':'').")$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_thanks (
            id CHAR(32) PRIMARY KEY,owner_id $uid NOT NULL,delivery_id CHAR(32) NOT NULL,
            share_fingerprint CHAR(64) NOT NULL,response_ciphertext $text NOT NULL,created_at VARCHAR(32) NOT NULL,
            UNIQUE(delivery_id,share_fingerprint),FOREIGN KEY(owner_id) REFERENCES users(id),
            FOREIGN KEY(delivery_id) REFERENCES creative_digital_deliveries(id))$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_blocks (
            recipient_key CHAR(64) PRIMARY KEY,created_at VARCHAR(32) NOT NULL)$suffix");
        $db->exec("CREATE TABLE IF NOT EXISTS creative_gift_health (
            id INTEGER PRIMARY KEY,last_started VARCHAR(32) NULL,last_finished VARCHAR(32) NULL,result_json $text NOT NULL)$suffix");
        if (!$mysql) {
            foreach (['gift_jobs_due'=>'creative_gift_jobs(status,next_epoch)','gift_jobs_owner'=>'creative_gift_jobs(owner_id,created_epoch)',
                      'gift_jobs_recipient'=>'creative_gift_jobs(recipient_key,created_epoch)','gift_requests_owner'=>'creative_gift_requests(owner_id,created_epoch)',
                      'gift_occasions_due'=>'creative_gift_occasions(active,next_epoch)'] as $name=>$table)
                $db->exec("CREATE INDEX IF NOT EXISTS $name ON $table");
        } else $db->beginTransaction();
        // An independently lost preference table must not forget a recipient's
        // explicit opt-out when the corresponding job history still exists.
        $q=$db->query('SELECT recipient_key,MIN(opted_out_at) AS blocked_at FROM creative_gift_jobs WHERE opted_out_at IS NOT NULL GROUP BY recipient_key');
        $insert=$db->prepare('INSERT INTO creative_gift_blocks(recipient_key,created_at) VALUES(?,?)');
        foreach($q->fetchAll() as $blocked)if(!az_gift_blocked($db,$blocked['recipient_key']))$insert->execute([$blocked['recipient_key'],$blocked['blocked_at']]);
        if (!$db->query('SELECT 1 FROM creative_gift_health WHERE id=1')->fetchColumn())
            $db->exec("INSERT INTO creative_gift_health(id,result_json) VALUES(1,'{}')");
        $db->commit();
        if (!az_gift_ready($db)) throw new RuntimeException('Gift tables incomplete.');
        return $db;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        az_log_exception($error);
        throw new AzHttpError(503,'Digital gifting is temporarily unavailable. Your cards and orders are unchanged.','gift_pending');
    } finally {
        if (is_resource($lock)) {flock($lock,LOCK_UN);fclose($lock);}
    }
}
function az_gift_missing(): never
{
    throw new AzHttpError(404,'This greeting or delivery is unavailable.','gift_missing');
}
function az_gift_conflict(string $message='This delivery changed. Refresh before continuing.'): never
{
    throw new AzHttpError(409,$message,'gift_conflict');
}
function az_gift_write(PDO $db,int $owner,callable $fn): mixed
{
    $lock=az_community_lock();
    try {
        return az_creator_club_write($db,function()use($db,$owner,$fn){
            // Take the owner lock before a consistent read, including on MySQL.
            if ($owner>0) az_creative_library_owner_lock($db,$owner);
            return $fn();
        });
    } finally {flock($lock,LOCK_UN);fclose($lock);}
}
function az_gift_key(string $kind,string $value): string
{
    return hash_hmac('sha256','digital-gift-v1|'.$kind.'|'.$value,az_local_secret());
}
function az_gift_email(mixed $value): string
{
    $email=az_text($value,254,'Recipient email');
    if ($email===''||preg_match('/[\r\n\0]/',$email)||filter_var($email,FILTER_VALIDATE_EMAIL)===false)
        throw new AzHttpError(400,'Enter one valid recipient email address.','gift_email_invalid');
    return $email;
}
function az_gift_email_key(string $email): string
{
    return az_gift_key('recipient',strtolower($email));
}
function az_gift_seal(string $kind,string $id,array $data): string
{
    return az_local_encrypt(['scope'=>'digital-gift-'.$kind,'id'=>$id,'data'=>$data]);
}
function az_gift_open(string $kind,string $id,string $ciphertext): array
{
    $data=az_local_decrypt($ciphertext);
    if (($data['scope']??null)!=='digital-gift-'.$kind||($data['id']??null)!==$id||!is_array($data['data']??null))
        throw new RuntimeException('Private gift record could not be verified.');
    return $data['data'];
}
function az_gift_zone(mixed $value): DateTimeZone
{
    $name=az_text($value,80,'Time zone');
    if (!in_array($name,DateTimeZone::listIdentifiers(DateTimeZone::ALL),true))
        throw new AzHttpError(400,'Choose a valid time zone.','gift_zone_invalid');
    return new DateTimeZone($name);
}
/** An explicit wall-clock minute maps to exactly one UTC instant. Reject DST gaps/folds. */
function az_gift_wall_epoch(string $local,DateTimeZone $zone): int
{
    $utc=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$local,new DateTimeZone('UTC'));
    if (!$utc||$utc->format('Y-m-d\TH:i')!==$local)
        throw new AzHttpError(400,'Choose a valid delivery date and time.','gift_time_invalid');
    $wall=$utc->getTimestamp();$matches=[];
    foreach ($zone->getTransitions($wall-172800,$wall+172800)?:[] as $transition) {
        $candidate=$wall-(int)$transition['offset'];
        if ((new DateTimeImmutable('@'.$candidate))->setTimezone($zone)->format('Y-m-d\TH:i')===$local)
            $matches[$candidate]=true;
    }
    if (count($matches)!==1) throw new AzHttpError(400,'That local time is skipped or repeated by a time-zone change. Choose another time or UTC.','gift_time_ambiguous');
    return (int)array_key_first($matches);
}
function az_gift_schedule(array $body,int $now): array
{
    $when=az_enum($body['when']??'now',['now','schedule'],'Delivery timing');
    $zone=az_gift_zone($body['zone']??'America/Phoenix');
    $epoch=$when==='now'?$now:az_gift_wall_epoch(az_text($body['localTime']??'',16,'Delivery time'),$zone);
    if ($when==='schedule'&&($epoch<=$now||$epoch>$now+366*86400))
        throw new AzHttpError(400,'Schedule a greeting in the next 366 days.','gift_time_invalid');
    return ['epoch'=>$epoch,'zone'=>$zone->getName()];
}
function az_gift_card_row(PDO $db,int $owner,string $id): array
{
    if (!az_digital_ready($db))throw new AzHttpError(503,'Digital card access is temporarily unavailable.','gift_access_pending');
    $q=$db->prepare('SELECT d.*,e.title FROM creative_digital_deliveries d JOIN creative_digital_editions e ON e.id=d.edition_id
        WHERE d.id=? AND d.owner_id=? AND (d.order_id IS NOT NULL OR d.source=\'reward\')');
    $q->execute([az_creative_project_id($id),$owner]);
    $row=$q->fetch();if(!$row)az_gift_missing();
    return $row;
}
function az_gift_card_available(PDO $db,array $card): bool
{
    return is_string($card['share_token'])&&az_valid_id($card['share_token'])
        &&az_digital_delivery_available($db,$card,az_digital_edition($db,$card['edition_id']));
}
function az_gift_share_fingerprint(array $card): string
{
    return az_gift_key('link',(string)$card['share_token']);
}
function az_gift_job(PDO $db,int $owner,string $id): array
{
    $q=$db->prepare('SELECT * FROM creative_gift_jobs WHERE id=? AND owner_id=?');
    $q->execute([az_creative_project_id($id),$owner]);return $q->fetch()?:az_gift_missing();
}
function az_gift_blocked(PDO $db,string $key): bool
{
    $q=$db->prepare('SELECT 1 FROM creative_gift_blocks WHERE recipient_key=?');$q->execute([$key]);return (bool)$q->fetchColumn();
}
function az_gift_requested_email(array $actor,array $card,mixed $value): string
{
    $email=az_gift_email($value);
    if ($card['mode']==='test'&&strtolower($email)!==strtolower((string)$actor['email']))
        throw new AzHttpError(400,'Test greetings can only be emailed to your own account address.','gift_test_recipient');
    return $email;
}
function az_gift_request(PDO $db,int $owner,string $action,array $body,callable $fn): string
{
    $token=az_creative_project_id($body['requestToken']??null);
    unset($body['csrf'],$body['requestToken']);
    ksort($body);
    $key=az_gift_key('request',$owner.'|'.$token);
    $fingerprint=az_gift_key('fingerprint',json_encode([$action,$body],JSON_THROW_ON_ERROR));
    $q=$db->prepare('SELECT fingerprint,target_id FROM creative_gift_requests WHERE request_key=? AND owner_id=?');
    $q->execute([$key,$owner]);
    if ($old=$q->fetch()) {
        if (!hash_equals($old['fingerprint'],$fingerprint)) az_gift_conflict('This request was already used for a different change.');
        return $old['target_id'];
    }
    // Creation identity is also part of the durable job/reminder row. If the
    // optional request table needed repair, a lost-response replay still
    // cannot enqueue a second gift or occasion.
    $table=match($action){'queue','resend'=>'creative_gift_jobs','occasionCreate'=>'creative_gift_occasions',default=>null};
    if($table!==null){
        $q=$db->prepare("SELECT id,creation_fingerprint FROM $table WHERE owner_id=? AND creation_request_key=?");
        $q->execute([$owner,$key]);
        if($prior=$q->fetch()){
            if(!hash_equals($prior['creation_fingerprint'],$fingerprint))az_gift_conflict('This request was already used for a different change.');
            return $prior['id'];
        }
    }
    $q=$db->prepare('SELECT COUNT(*) FROM creative_gift_requests WHERE owner_id=? AND created_epoch>=?');$q->execute([$owner,time()-86400]);
    if ((int)$q->fetchColumn()>=100) throw new AzHttpError(429,'Too many gift changes today. Please try again tomorrow.','gift_rate');
    $id=$fn($key,$fingerprint);
    $db->prepare('INSERT INTO creative_gift_requests(request_key,owner_id,fingerprint,action,target_id,created_epoch) VALUES(?,?,?,?,?,?)')
        ->execute([$key,$owner,$fingerprint,$action,$id,time()]);
    return $id;
}
function az_gift_rate(PDO $db,int $owner,string $card,string $recipientKey,int $now,?string $exclude=null): void
{
    foreach ([['owner_id',$owner,12],['delivery_id',$card,3],['recipient_key',$recipientKey,6]] as [$field,$value,$limit]) {
        $q=$db->prepare("SELECT COUNT(*) FROM creative_gift_jobs WHERE $field=? AND created_epoch>=?".($exclude?' AND id<>?':''));
        $q->execute($exclude?[$value,$now-86400,$exclude]:[$value,$now-86400]);
        if ((int)$q->fetchColumn()>=$limit)throw new AzHttpError(429,'Gift email limit reached. Use your private card link instead, or try again tomorrow.','gift_rate');
    }
}
function az_gift_insert(PDO $db,int $owner,array $card,string $email,array $schedule,string $requestKey,string $fingerprint,?string $parent=null): string
{
    $key=az_gift_email_key($email);
    az_gift_rate($db,$owner,$card['id'],$key,time());
    $id=az_id();$now=az_now();
    $blocked=az_gift_blocked($db,$key);
    $db->prepare('INSERT INTO creative_gift_jobs(id,owner_id,delivery_id,parent_id,creation_request_key,creation_fingerprint,share_fingerprint,recipient_key,recipient_ciphertext,optout_token,mode,
        status,result_code,zone,due_epoch,next_epoch,created_epoch,created_at,updated_at,opted_out_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id,$owner,$card['id'],$parent,$requestKey,$fingerprint,az_gift_share_fingerprint($card),$key,az_gift_seal('email',$id,['email'=>$email]),az_id(),$card['mode'],
            $blocked?'suppressed':'queued',$blocked?'recipient_unavailable':'',$schedule['zone'],$schedule['epoch'],$schedule['epoch'],time(),$now,$now,$blocked?$now:null]);
    return $id;
}
function az_gift_manage(array $actor,array $body): string
{
    $db=az_gift_db();$owner=(int)$actor['id'];az_creator_club_require_active($actor,$db);
    $action=az_enum($body['action']??'',['queue','edit','cancel','retry','resend'],'Gift action');
    $cardId=az_creative_project_id($body['cardId']??null);
    return az_gift_write($db,$owner,function()use($db,$actor,$owner,$action,$cardId,$body):string {
        return az_gift_request($db,$owner,$action,$body,function(string $requestKey,string $fingerprint)use($db,$actor,$owner,$action,$cardId,$body):string {
            $card=az_gift_card_row($db,$owner,$cardId);
            if ($action==='queue') {
                if (!az_gift_card_available($db,$card)) az_gift_missing();
                if (az_integer($body['cardRevision']??0,1,PHP_INT_MAX,'Greeting revision')!==(int)$card['revision'])az_gift_conflict();
                if (!az_bool($body['confirm']??false,'Confirm email'))throw new AzHttpError(400,'Confirm that this recipient may receive your personal greeting.','gift_confirmation');
                $email=az_gift_requested_email($actor,$card,$body['email']??'');
                $schedule=az_gift_schedule($body,time());
                $q=$db->prepare("SELECT 1 FROM creative_gift_jobs WHERE delivery_id=? AND share_fingerprint=? AND status NOT IN ('cancelled','suppressed') LIMIT 1");
                $q->execute([$cardId,az_gift_share_fingerprint($card)]);
                if ($q->fetchColumn())az_gift_conflict('This private link already has a delivery. Manage or explicitly resend it from its history.');
                return az_gift_insert($db,$owner,$card,$email,$schedule,$requestKey,$fingerprint);
            }
            $job=az_gift_job($db,$owner,az_creative_project_id($body['jobId']??null));
            if ($job['delivery_id']!==$cardId)az_gift_missing();
            if ((int)$job['revision']!==az_integer($body['revision']??0,1,PHP_INT_MAX,'Delivery revision'))az_gift_conflict();
            $safe=in_array($job['status'],[...AZ_GIFT_PENDING,'failed','expired'],true);
            if ($action==='cancel') {
                if (!$safe)az_gift_conflict('An email already sending or possibly received cannot be recalled. You can disable its private card link.');
                $db->prepare("UPDATE creative_gift_jobs SET status='cancelled',result_code='cancelled_by_owner',revision=revision+1,updated_at=? WHERE id=?")
                    ->execute([az_now(),$job['id']]);return $job['id'];
            }
            if (!az_gift_card_available($db,$card)||!hash_equals($job['share_fingerprint'],az_gift_share_fingerprint($card)))az_gift_missing();
            $email=$action==='edit'?az_gift_requested_email($actor,$card,$body['email']??'')
                :az_gift_requested_email($actor,$card,az_gift_open('email',$job['id'],$job['recipient_ciphertext'])['email']??'');
            if ($action==='resend') {
                if (!in_array($job['status'],['accepted','uncertain'],true)||!az_bool($body['confirm']??false,'Confirm another copy'))
                    az_gift_conflict('Confirm that another copy may reach the recipient.');
                $q=$db->prepare("SELECT 1 FROM creative_gift_jobs WHERE delivery_id=? AND share_fingerprint=? AND status IN ('queued','retry_wait','blocked','sending') LIMIT 1");
                $q->execute([$cardId,$job['share_fingerprint']]);
                if ($q->fetchColumn())az_gift_conflict('Another copy is already scheduled or sending.');
                return az_gift_insert($db,$owner,$card,$email,['zone'=>$job['zone'],'epoch'=>time()],$requestKey,$fingerprint,$job['id']);
            }
            if (!$safe)az_gift_conflict('Only an unsent or confirmed failed delivery can be changed.');
            $q=$db->prepare("SELECT 1 FROM creative_gift_jobs WHERE delivery_id=? AND share_fingerprint=? AND id<>? AND status IN ('queued','retry_wait','blocked','sending') LIMIT 1");
            $q->execute([$cardId,$job['share_fingerprint'],$job['id']]);
            if($q->fetchColumn())az_gift_conflict('Another copy is already scheduled or sending.');
            if ($action==='edit') {
                if (!az_bool($body['confirm']??false,'Confirm email'))throw new AzHttpError(400,'Confirm the recipient email.','gift_confirmation');
                $email=az_gift_requested_email($actor,$card,$body['email']??'');
                $schedule=az_gift_schedule($body,time());
                az_gift_rate($db,$owner,$cardId,az_gift_email_key($email),time(),$job['id']);
            } else {
                // A controlled manual retry is allowed after a known failure or expiration.
                if (!(in_array($job['status'],['failed','expired','retry_wait','blocked'],true)))az_gift_conflict('Only a failed or blocked delivery needs retrying.');
                $q=$db->prepare("SELECT COUNT(*) FROM creative_gift_requests WHERE owner_id=? AND target_id=? AND action='retry' AND created_epoch>=?");
                $q->execute([$owner,$job['id'],time()-86400]);
                if ((int)$q->fetchColumn()>=3)throw new AzHttpError(429,'Manual retry limit reached. Use the private link instead.','gift_rate');
                $schedule=['zone'=>$job['zone'],'epoch'=>time()];
            }
            // Changing the email address invalidates any previous opt-out token associated with it.
            $key=az_gift_email_key($email);$blocked=az_gift_blocked($db,$key);
            $db->prepare('UPDATE creative_gift_jobs SET recipient_key=?,recipient_ciphertext=?,optout_token=?,opted_out_at=?,zone=?,due_epoch=?,next_epoch=?,status=?,result_code=?,revision=revision+1,updated_at=? WHERE id=?')
                ->execute([$key,az_gift_seal('email',$job['id'],['email'=>$email]),$key===$job['recipient_key']?$job['optout_token']:az_id(),$blocked?az_now():null,
                    $schedule['zone'],$schedule['epoch'],$schedule['epoch'],$blocked?'suppressed':'queued',$blocked?'recipient_unavailable':'',az_now(),$job['id']]);
            return $job['id'];
        });
    });
}
/** Best-effort immediate UI cancellation. The worker independently checks link identity. */
function az_gift_cancel_link_jobs(PDO $db,string $cardId): void
{
    if (!az_gift_ready($db)) return;
    $db->prepare("UPDATE creative_gift_jobs SET status='cancelled',result_code='link_changed',revision=revision+1,updated_at=?
        WHERE delivery_id=? AND status IN ('queued','retry_wait','blocked','failed','expired')")->execute([az_now(),$cardId]);
}
function az_gift_history(PDO $db,int $owner,?string $cardId,int $page=1): array
{
    if ($cardId!==null) az_gift_card_row($db,$owner,$cardId);
    $sql='SELECT j.*,e.title FROM creative_gift_jobs j JOIN creative_digital_deliveries d ON d.id=j.delivery_id AND d.owner_id=j.owner_id
        JOIN creative_digital_editions e ON e.id=d.edition_id WHERE j.owner_id=?'.($cardId?' AND j.delivery_id=?':'').
        ' ORDER BY j.created_epoch DESC,j.id DESC LIMIT 25 OFFSET '.(($page-1)*24);
    $q=$db->prepare($sql);$q->execute($cardId?[$owner,$cardId]:[$owner]);$rows=$q->fetchAll();$more=count($rows)>24;
    foreach ($rows as &$row) {
        try {$row['email']=az_gift_open('email',$row['id'],$row['recipient_ciphertext'])['email']??'';}
        catch(Throwable $e){$row['email']='Unavailable';}
        $card=az_gift_card_row($db,$owner,$row['delivery_id']);
        $row['current']=az_gift_card_available($db,$card)&&hash_equals($row['share_fingerprint'],az_gift_share_fingerprint($card));
    }
    unset($row);return ['items'=>array_slice($rows,0,24),'more'=>$more];
}
function az_gift_optout(string $token,bool $submit): bool
{
    $db=az_db();if (!az_gift_ready($db))az_gift_missing();
    $q=$db->prepare('SELECT recipient_key FROM creative_gift_jobs WHERE optout_token=?');
    $q->execute([az_creative_project_id($token)]);$key=$q->fetchColumn();if(!$key)az_gift_missing();
    if (!$submit)return az_gift_blocked($db,$key);
    return az_gift_write($db,0,function()use($db,$token):bool {
        $q=$db->prepare('SELECT recipient_key FROM creative_gift_jobs WHERE optout_token=?');$q->execute([$token]);$key=$q->fetchColumn();if(!$key)az_gift_missing();
        if (!az_gift_blocked($db,$key))$db->prepare('INSERT INTO creative_gift_blocks(recipient_key,created_at) VALUES(?,?)')->execute([$key,az_now()]);
        $db->prepare('UPDATE creative_gift_jobs SET opted_out_at=COALESCE(opted_out_at,?) WHERE recipient_key=?')->execute([az_now(),$key]);
        $db->prepare("UPDATE creative_gift_jobs SET status='suppressed',result_code='recipient_unavailable',revision=revision+1,updated_at=?
            WHERE recipient_key=? AND status IN ('queued','retry_wait','blocked','failed','expired')")->execute([az_now(),$key]);
        return true;
    });
}
