<?php
declare(strict_types=1);
// Run from the host's private CLI scheduler; there is no public runner endpoint.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/bootstrap.php';
try{
    if(!az_is_installed())throw new RuntimeException('Installation unavailable.');
    $limit=20;foreach(array_slice($argv,1) as $argument){if(!preg_match('/\A--limit=([1-9][0-9]?)\z/D',$argument,$m)||(int)$m[1]>50)throw new InvalidArgumentException('Use --limit=1 through --limit=50.');$limit=(int)$m[1];}
    $result=az_shop_mail_run($limit);$result['gifts']=az_gift_worker_safe($limit);$result['bell']=az_commerce_dispatch(100);
    $ok=empty($result['gifts']['error']);echo json_encode(['ok'=>$ok]+$result,JSON_UNESCAPED_SLASHES).PHP_EOL;
    if(!$ok)exit(1);
}catch(Throwable $e){error_log('AZHottie order mail worker failed: '.get_class($e));fwrite(STDERR,"Order email worker did not finish. Review its saved status in Shop email.\n");exit(1);}
