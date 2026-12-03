<?php
declare(strict_types=1);
require_once __DIR__.'/includes/bootstrap.php';
header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff');
$json=($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='fetch';
try {
    if (($_SERVER['REQUEST_METHOD']??'GET')!=='POST') throw new AzHttpError(405,'Use a wishlist save form.','method_not_allowed');
    $user=az_require_auth(true);az_require_csrf();
    $result=az_wishlist_mutate($user,az_text($_POST['action']??'',12,'Wishlist action'),$_POST);
    if ($json) az_json(['ok'=>true,'data'=>$result]);
    az_redirect('wishlist.php?list='.$result['list'].'&saved=1');
} catch (AzHttpError $exception) {
    if ($json) az_json(['ok'=>false,'error'=>['code'=>$exception->errorCode,'message'=>$exception->getMessage()]],$exception->status);
    if ($exception->status===401) az_redirect('login.php?return=wishlist.php');
    http_response_code($exception->status);
    require_once __DIR__.'/includes/shop-store-view.php';
    az_shop_page_start('Wishlist',az_current_user(),'wishlist');
    ?><h1>Wishlist could not be updated.</h1><p class="azh-store-error" role="alert"><?=az_h($exception->getMessage())?></p><a href="wishlist.php">Return to my wishlist</a><?php az_shop_page_end();
} catch (Throwable $exception) {
    az_log_exception($exception);
    if ($json) az_json(['ok'=>false,'error'=>['code'=>'server_error','message'=>'Your wishlist could not be saved. Retry the same request.']],503);
    http_response_code(503);echo 'Your wishlist could not be saved. Please retry.';
}
