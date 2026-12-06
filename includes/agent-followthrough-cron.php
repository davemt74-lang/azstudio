<?php
declare(strict_types=1);
// Private cPanel cron entry point. Directory access is denied by includes/.htaccess.
if (PHP_SAPI !== 'cli') {http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
try {
    if (!az_is_installed()) throw new RuntimeException('AZHottie installation is not configured.');
    az_db();
    $clubPublishing=az_creator_club_publish_due(az_db(),50,'cron');
    $result=az_agent_followthrough_run();
    $result['creatorClubs']=$clubPublishing;
    // Shared private hourly cron; failure in one specialist is reported, not silently ignored.
    $result['casting']=az_agent_casting_scan();
    $result['scheduling']=az_agent_schedule_scan();
    $result['video']=az_video_agent_scan();
    $result['publishing']=az_publishing_scan();
    $result['commerce']=az_commerce_scan();
    $result['commerceAgent']=az_commerce_agent_scan();
    $result['management']=az_admin_intelligence_scan();
    $result['actionCenter']=az_admin_action_scan();
    $result['localCommerce']=az_local_scan();
    $result['shipping']=az_fulfillment_scan();
    $result['returns']=az_returns_scan();
    $result['settlements']=az_payout_scan();
    // The dedicated five-minute worker is preferred; keep a small fallback
    // for hosts already running this private hourly task.
    $result['orderMail']=az_shop_mail_run(5);
    $result['giftMail']=az_gift_worker_safe(5);
    try{az_commerce_dispatch(100);}catch(Throwable $giftDispatch){error_log('AZHottie gift notifications deferred.');}
    // Best-effort health-data retention; never roll back assignment reminders.
    try {$result['liveDiagnosticsPruned']=az_live_agent_prune();}
    catch (Throwable $healthError){error_log('Live Agent retention failed: '.$healthError->getMessage());}
    $result['truncated']=!empty($result['truncated'])||!empty($clubPublishing['truncated']);
    echo json_encode(['ok'=>$clubPublishing['errors']===0]+$result,JSON_UNESCAPED_SLASHES).PHP_EOL;
    if($clubPublishing['errors']>0)exit(1);
    exit($result['truncated']?2:0);
} catch (Throwable $e) {
    error_log('AZHottie follow-through check failed: '.$e->getMessage());
    fwrite(STDERR,"AZHottie assignment check failed; inspect your PHP error log.\n");
    exit(1);
}
