<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/shop-store-view.php';
if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Run badge tests in an uninstalled source checkout.');
session_id('azstudio-shop-badge-tests'); session_start(); $_SESSION = [];
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON'); $GLOBALS['az_database'] = $db;
$GLOBALS['az_config_cache'] = ['app_secret' => str_repeat('badge-fixture-', 8)]; az_create_schema($db);
foreach ([1=>'admin',2=>'customer',3=>'model'] as $id=>$role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,'Badge '.$id,'badge-'.$id.'@example.invalid',password_hash('fixture-password',PASSWORD_DEFAULT),az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$admin=az_account_user(1);$buyer=az_account_user(2);$checks=0;
function badge_ok(bool $ok,string $label):void { global $checks;if(!$ok)throw new RuntimeException($label);++$checks; }
function badge_error(callable $fn,int $status):void { try{$fn();}catch(AzHttpError $e){badge_ok($e->status===$status,'Expected '.$status.', got '.$e->status.': '.$e->getMessage());return;}throw new RuntimeException('Expected rejection '.$status); }
function badge_last_label(array $product,?array $config=null):string { $items=az_shop_badge_items($product,$config);return $items[array_key_last($items)]['label']??''; }
function badge_body(string $id,array $changes=[]):array {
    $p=az_commerce_row($id);$c=az_shop_catalog_row($id);
    return array_replace(['id'=>$id,'revision'=>(int)$p['revision'],'catalogRevision'=>(int)$c['revision'],'title'=>$p['title'],'description'=>$p['description'],'priceCents'=>(int)$p['price_cents'],'checkoutMode'=>$p['checkout_mode'],'checkoutUrl'=>$p['checkout_url'],'state'=>$p['state'],'category'=>$c['category'],'featured'=>(bool)$c['featured'],'tagline'=>$c['tagline'],'requestToken'=>az_id()],$changes);
}
function badge_sale(array $changes=[]):array { global $admin;return az_shop_admin_mutate($admin,'sale',array_replace(['title'=>'Badge sale','description'=>'Real promotion fixture','kind'=>'percent','valueAmount'=>2000,'scope'=>'store','state'=>'published','showBanner'=>false,'showFeed'=>false,'requestToken'=>az_id()],$changes)); }
function badge_sale_edit(string $id,array $changes):void { $s=az_sale_row($id);badge_sale(array_replace(['id'=>$id,'revision'=>(int)$s['revision'],'title'=>$s['title'],'kind'=>$s['kind'],'valueAmount'=>(int)$s['value_amount'],'scope'=>$s['scope'],'state'=>$s['state'],'startsEpoch'=>$s['starts_epoch']===null?null:(int)$s['starts_epoch'],'endsEpoch'=>$s['ends_epoch']===null?null:(int)$s['ends_epoch']],$changes)); }
badge_ok(az_schema_version($db)===73,'Fresh installations include product badge storage.');
$config=az_shop_badge_defaults();$config['position']='bottom-right';$config['items']=[['type'=>'best-seller','shape'=>'circle','color'=>'gold'],['type'=>'exclusive','shape'=>'square','color'=>'ink'],['type'=>'custom','text'=>'<b>VIP</b>','shape'=>'banner','color'=>'white']];
$body=['title'=>'Badge product','description'=>'Product badge acceptance','priceCents'=>10000,'checkoutMode'=>'stripe','state'=>'active','category'=>'apparel','catalogRevision'=>0,'requestToken'=>az_id(),'badges'=>$config,'fulfillmentSettings'=>['stockMode'=>'unlimited','stockOnHand'=>0,'stockRevision'=>0,'shippingEnabled'=>false]];
$created=az_shop_admin_mutate($admin,'product',$body);$id=$created['id'];
badge_ok(az_shop_admin_mutate($admin,'product',$body)===$created,'Retries return the original product and do not duplicate badges.');
badge_ok(az_shop_badge_settings($id)===az_shop_badge_config($config),'Labels, shapes, colors and position persist through the product save.');
$public=az_shop_product_available($id);$items=az_shop_badge_items($public);
badge_ok(array_column($items,'label')===['Best Seller','Exclusive','<b>VIP</b>'],'Only staff-selected labels appear before a sale.');
ob_start();az_render_shop_badges($public);$html=ob_get_clean();
badge_ok(str_contains($html,'bottom-right')&&str_contains($html,'--circle')&&str_contains($html,'--square')&&str_contains($html,'--banner'),'Saved shapes and corner are used consistently by the public renderer.');
badge_ok(str_contains($html,'&lt;b&gt;VIP&lt;/b&gt;')&&!str_contains($html,'<b>VIP</b>'),'Custom label markup is displayed as text.');
badge_error(fn()=>az_shop_admin_mutate($buyer,'product',badge_body($id,['badges'=>$config])),403);
badge_error(fn()=>az_shop_badges_save(array_replace($buyer,['roles'=>['admin']]),$id,$config),403);
foreach ([['position'=>'outside'],['size'=>[]],['saleShape'=>'javascript:evil'],['saleColor'=>'red;position:fixed'],['items'=>[[],[],[],[]]],['items'=>[['type'=>'sale']]],['items'=>[['type'=>'custom','text'=>'']]],['items'=>[['type'=>'custom','text'=>str_repeat('x',29)]]],['items'=>[['type'=>'custom','text'=>"line\nbreak"]]],['items'=>[['type'=>'best-seller'],['type'=>'best-seller']]]] as $bad) {
    badge_error(fn()=>az_shop_badge_config(array_replace($config,$bad)),400);
}
$oldPrice=(int)az_commerce_row($id)['price_cents'];$oldConfig=az_shop_badge_settings($id);$oldCatalog=az_shop_catalog_row($id);
badge_error(fn()=>az_shop_admin_mutate($admin,'product',badge_body($id,['priceCents'=>5555,'badges'=>array_replace($config,['saleShape'=>'invalid'])])),400);
badge_ok((int)az_commerce_row($id)['price_cents']===$oldPrice&&az_shop_badge_settings($id)===$oldConfig&&az_shop_catalog_row($id)===$oldCatalog,'Invalid badges roll back price and catalog changes in the same transaction.');
$stale=badge_body($id,['badges'=>$config]);
az_shop_admin_mutate($admin,'product',badge_body($id,['badges'=>array_replace($config,['position'=>'top-right'])]));
badge_error(fn()=>az_shop_admin_mutate($admin,'product',$stale),409);
badge_ok(az_shop_badge_settings($id)['position']==='top-right','A stale product form cannot overwrite newer badges.');
az_shop_admin_mutate($admin,'product',badge_body($id,['tagline'=>'Legacy product edit']));
badge_ok(az_shop_badge_settings($id)['position']==='top-right','Older product clients that omit badges preserve the saved settings.');
$sale=badge_sale();$public=az_shop_product_available($id);$items=az_shop_badge_items($public);
badge_ok($public['priceCents']===8000&&end($items)['label']==='Save 20%','Automatic savings use the same active promotion price as the catalog.');
$saleConfig=az_shop_badge_settings($id);$saleConfig['saleMode']='sale';
badge_ok(badge_last_label($public,$saleConfig)==='On Sale','On Sale mode uses the active promotion instead of a typed claim.');
$saleConfig['saleMode']='hidden';badge_ok(count(az_shop_badge_items($public,$saleConfig))===3,'Sale badges can be hidden independently of manual labels and prices.');
badge_sale_edit($sale['id'],['state'=>'paused']);
badge_ok(count(az_shop_badge_items(az_shop_product_available($id)))===3,'Pausing a sale removes its automatic badge immediately.');
badge_sale_edit($sale['id'],['state'=>'published','startsEpoch'=>time()+3600,'endsEpoch'=>time()+7200]);
badge_ok(count(az_shop_badge_items(az_shop_product_available($id)))===3,'A future promotion cannot advertise a saving now.');
badge_sale_edit($sale['id'],['startsEpoch'=>time()-7200,'endsEpoch'=>time()-3600]);
badge_ok(count(az_shop_badge_items(az_shop_product_available($id)))===3,'An ended promotion cannot leave a stale sale badge.');
badge_ok(az_shop_badge_savings([['regularCents'=>999,'unitCents'=>890,'sale'=>true]])['label']==='Save 10%','Fractional savings round down rather than exaggerating the discount.');
badge_ok(az_shop_badge_savings([['regularCents'=>10000,'unitCents'=>9999,'sale'=>true]])['label']==='Save <1%','Small real discounts do not get rounded up to one percent.');
$v1=az_variant_admin_save($admin,'variant',['productId'=>$id,'size'=>'Small','color'=>'Rose','sku'=>'BADGE-S','priceCents'=>1000,'stockMode'=>'tracked','onHand'=>2,'active'=>true,'stockReason'=>'Opening stock'])['id'];
$v2=az_variant_admin_save($admin,'variant',['productId'=>$id,'size'=>'Large','color'=>'Rose','sku'=>'BADGE-L','priceCents'=>2000,'stockMode'=>'tracked','onHand'=>2,'active'=>true,'stockReason'=>'Opening stock'])['id'];
az_variant_admin_save($admin,'settings',['productId'=>$id,'revision'=>0,'enabled'=>true]);
$fixed=badge_sale(['kind'=>'fixed','valueAmount'=>500]);$public=az_shop_product_available($id);
badge_ok(badge_last_label($public)==='Up to 50% off','Different option discounts use a truthful Up to badge.');
$v=az_variant_row($v1);az_variant_admin_save($admin,'variant',['productId'=>$id,'id'=>$v1,'revision'=>(int)$v['revision'],'size'=>'Small','color'=>'Rose','sku'=>'BADGE-S','priceCents'=>1000,'stockMode'=>'tracked','onHand'=>0,'active'=>true,'stockReason'=>'Stock sold out']);
badge_ok(badge_last_label(az_shop_product_available($id))==='Save 25%','Unavailable options do not inflate the saving shoppers can obtain.');
badge_sale_edit($fixed['id'],['state'=>'paused']);
$db->exec('UPDATE studio_schema SET version=68');az_upgrade_shop_badges_schema($db);az_upgrade_shop_badges_schema($db);
badge_ok(az_schema_version($db)===69&&az_shop_badge_settings($id)['position']==='top-right','The additive migration is replay-safe and preserves badge settings.');
$db->exec("DELETE FROM user_roles WHERE user_id=1 AND role='admin'");badge_error(fn()=>az_shop_badges_save($admin,$id,$config),403);
badge_ok((int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn()===0,'Badge styling creates no orders, payment attempts or provider calls.');
echo 'Product badges, atomic admin saves, permissions, sale schedules, rounding and option savings: '.$checks." checks passed.\n";
