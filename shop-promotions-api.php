<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';ini_set('display_errors','0');header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
try{
    $user=az_current_user();if(!$user)throw new AzHttpError(401,'Sign in as an administrator.','authentication_required');az_commerce_admin(az_feed_engagement_actor($user));
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')throw new AzHttpError(405,'Product search requires GET.','method_not_allowed');
    az_json(['ok'=>true,'data'=>az_sale_search_products(az_text($_GET['q']??'',100,'Product search'),az_integer($_GET['page']??1,1,100000,'Page'))]);
}catch(AzHttpError $e){az_json(['ok'=>false,'error'=>['code'=>$e->errorCode,'message'=>$e->getMessage()]],$e->status);}
catch(Throwable $e){az_log_exception($e);az_json(['ok'=>false,'error'=>['code'=>'search_unavailable','message'=>'Product search is temporarily unavailable.']],503);}
