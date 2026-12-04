<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/shop-variant-view.php';
require_once __DIR__.'/../includes/shop-wishlist-view.php';
if (is_file(AZ_CONFIG_FILE)) throw new RuntimeException('Run wishlist tests in an uninstalled source checkout.');
session_id('azstudio-wishlist-tests');session_start();$_SESSION=[];
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');$GLOBALS['az_database']=$db;$GLOBALS['az_config_cache']=['app_secret'=>str_repeat('wishlist-test-',8)];az_create_schema($db);
foreach ([1=>'admin',2=>'model',3=>'customer',4=>'model',5=>'fan'] as $id=>$role) {
    $db->prepare('INSERT INTO users(id,name,email,password_hash,created_at) VALUES(?,?,?,?,?)')->execute([$id,'Wish member '.$id,'wish-'.$id.'@example.invalid',password_hash('fixture-password',PASSWORD_DEFAULT),az_now()]);
    $db->prepare('INSERT INTO user_roles(user_id,role) VALUES(?,?)')->execute([$id,$role]);
}
$admin=az_account_user(1);$model=az_account_user(2);$customer=az_account_user(3);$other=az_account_user(4);$fan=az_account_user(5);$checks=0;
function wl_ok(bool $ok,string $label):void { global $checks;if(!$ok)throw new RuntimeException($label);++$checks; }
function wl_error(callable $fn,int $status):void { try{$fn();}catch(AzHttpError $e){wl_ok($e->status===$status,'Expected '.$status.', got '.$e->status.': '.$e->getMessage());return;}throw new RuntimeException('Expected rejection '.$status); }
function wl_product(string $title,string $category='apparel'):string { global $admin;return az_shop_admin_mutate($admin,'product',['title'=>$title,'description'=>'Wishlist acceptance product','priceCents'=>10000,'checkoutMode'=>'stripe','state'=>'active','category'=>$category,'catalogRevision'=>0,'requestToken'=>az_id()])['id']; }
function wl_variant(string $product,string $size,string $color,string $sku,int $stock,array $extra=[]):string { global $admin;return az_variant_admin_save($admin,'variant',array_replace(['productId'=>$product,'size'=>$size,'color'=>$color,'sku'=>$sku,'priceCents'=>5000,'stockMode'=>'tracked','onHand'=>$stock,'active'=>true,'stockReason'=>'Physical stock fixture'],$extra))['id']; }
function wl_variant_body(string $id,array $changes=[]):array { $v=az_variant_row($id);return array_replace(['id'=>$id,'productId'=>$v['product_id'],'revision'=>(int)$v['revision'],'size'=>$v['size_label'],'color'=>$v['color_label'],'sku'=>$v['sku'],'priceCents'=>$v['price_cents'],'stockMode'=>$v['stock_mode'],'onHand'=>(int)$v['on_hand'],'active'=>(bool)$v['active'],'stockReason'=>'Stock correction'],$changes); }
function wl_add(array $actor,string $product,string $kind='personal',string $variant='',string $note=''):array { return az_wishlist_mutate($actor,'add',['list'=>$kind,'productId'=>$product,'variantId'=>$variant,'note'=>$note,'requestToken'=>az_id()]); }
function wl_item(string $id):array { global $db;$q=$db->prepare('SELECT * FROM shop_wishlist_items WHERE id=?');$q->execute([$id]);return $q->fetch(); }
function wl_profile(int $id,string $visibility):void { $profile=az_social_row($id);az_social_save(['revision'=>$profile['revision'],'handle'=>'wish-model-'.$id,'visibility'=>$visibility,'bio'=>'Public bio','tagline'=>'Model favorites'],$id); }

wl_ok(az_schema_version($db)===70,'Fresh installs include option display and private/model wishlist storage.');
$product=wl_product('Wish shirt');$second=wl_product('Another public product');
$image=az_id();$foreign=az_id();
foreach ([[$image,$product],[$foreign,$second]] as [$iid,$pid]) $db->prepare('INSERT INTO commerce_product_images(id,product_id,storage_name,mime_type,alt_text,sort_order,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$iid,$pid,$iid.'.webp','image/webp','Red shirt photo',0,az_now()]);
$red=wl_variant($product,'Small','Red','WISH-S-RED',3,['colorHex'=>'#AC285E','imageId'=>$image]);
$sold=wl_variant($product,'Medium','Red','WISH-M-RED',0,['priceCents'=>6500]);
$blue=wl_variant($product,'Large','Blue','WISH-L-BLUE',2,['priceCents'=>7000,'colorHex'=>'#123456']);
az_variant_admin_save($admin,'settings',['productId'=>$product,'revision'=>0,'enabled'=>true,'sizeGuide'=>"Small: actual sizing supplied by admin.\n<b>Fit note</b>"]);
wl_ok(az_variant_row($red)['color_hex']==='#ac285e'&&az_variant_row($red)['image_id']===$image,'Swatch and assigned product photo persist under the SKU revision.');
wl_error(fn()=>az_variant_admin_save($customer,'variant',wl_variant_body($red,['colorHex'=>'#000000'])),403);
wl_error(fn()=>az_variant_admin_save($admin,'variant',wl_variant_body($red,['priceCents'=>10,'colorHex'=>'bad-css'])),400);
wl_ok((int)az_variant_row($red)['price_cents']===5000,'An invalid swatch rolls back price and stock writes.');
wl_error(fn()=>az_variant_admin_save($admin,'variant',wl_variant_body($red,['imageId'=>$foreign])),400);
wl_ok(az_variant_row($red)['image_id']===$image,'An option cannot use another product’s photo.');
az_variant_admin_save($admin,'variant',wl_variant_body($red,['onHand'=>4]));
wl_ok(az_variant_row($red)['color_hex']==='#ac285e'&&az_variant_row($red)['image_id']===$image,'Older stock clients preserve swatch and photo settings.');
$hold=az_id();az_variant_reserve($red,1,$hold);
az_variant_admin_save($admin,'settings',['productId'=>$product,'revision'=>1,'enabled'=>true,'sizeGuide'=>'Updated guide during a reservation.']);
wl_ok(az_variant_size_guide($product)==='Updated guide during a reservation.','A size guide can change without switching reserved inventory.');
wl_error(fn()=>az_variant_admin_save($admin,'settings',['productId'=>$product,'revision'=>2,'enabled'=>false]),409);
az_variant_resolve($hold,'released');
az_variant_admin_save($admin,'settings',['productId'=>$product,'revision'=>2,'enabled'=>true,'sizeGuide'=>"Small: admin measurements.\n<b>Fit note</b>"]);
ob_start();az_variant_add_form(az_shop_product_available($product),$red);$html=ob_get_clean();
wl_ok(str_contains($html,'data-variant-size="Small"')&&str_contains($html,'data-variant-color="Red"')&&str_contains($html,'--swatch-color:#ac285e'),'Product pages offer real clickable sizes and safe swatches.');
wl_ok(str_contains($html,'data-cents="5000"')&&str_contains($html,'data-photo=')&&str_contains($html,'&lt;b&gt;Fit note&lt;/b&gt;')&&!str_contains($html,'<b>Fit note</b>'),'Price/photo metadata and escaped size guidance share the same SKU source.');
wl_ok(str_contains($html,'Sold out')&&str_contains($html,'data-available="0"'),'Sold-out options are labeled without inventing available units.');
wl_ok(az_variant_cart_product(az_shop_product_available($product),$red)['images'][0]['id']===$image,'Cart and checkout previews use the photo assigned to the selected SKU.');

$request=['list'=>'personal','productId'=>$product,'variantId'=>$red,'note'=>'Private secret phrase','requestToken'=>az_id()];
$saved=az_wishlist_mutate($customer,'add',$request);
wl_ok(az_wishlist_mutate($customer,'add',$request)===$saved,'Retrying a wishlist save is idempotent.');
wl_ok(wl_add($customer,$product,'personal',$red)['alreadySaved']===true,'A second save does not duplicate the same product/option.');
wl_ok(az_wishlist_owned_page($customer,'personal')['total']===1,'Private wishlist belongs to its authenticated account.');
wl_error(fn()=>az_wishlist_mutate($customer,'add',array_replace($request,['variantId'=>$blue])),409);
wl_error(fn()=>wl_add(array_replace($customer,['roles'=>['model']]),$product,'model'),403);
wl_error(fn()=>wl_add($customer,$product,'personal',az_id()),404);
wl_error(fn()=>wl_add($customer,$second,'personal',$red),409);
wl_error(fn()=>wl_add($customer,$product,'personal','',str_repeat('w',281)),400);
wl_error(fn()=>az_wishlist_mutate($other,'remove',['list'=>'personal','id'=>$saved['id'],'revision'=>1,'requestToken'=>az_id()]),404);
wl_error(fn()=>az_wishlist_mutate($admin,'remove',['list'=>'personal','id'=>$saved['id'],'revision'=>1,'requestToken'=>az_id()]),404);
$public=wl_add($model,$product,'model',$sold,'<b>Public wish</b>');
wl_add($model,$second,'personal','','Model private secret');wl_profile(2,'public');
$publicPage=az_wishlist_model_page(2,null);
wl_ok($publicPage['total']===1&&!$publicPage['items'][0]['product']['fulfillment']['inStock'],'Public model wishes can retain a sold-out preferred size.');
ob_start();az_render_model_wishlist_profile($publicPage,2,false);$profileHtml=ob_get_clean();
wl_ok(str_contains($profileHtml,'&lt;b&gt;Public wish&lt;/b&gt;')&&!str_contains($profileHtml,'Private secret')&&!str_contains($profileHtml,'Model private secret')&&!str_contains($profileHtml,'@example.invalid'),'Public model cards escape notes and expose no personal wishlist or account email.');
wl_error(fn()=>az_wishlist_model_page(3,null),404);
wl_profile(2,'private');wl_error(fn()=>az_wishlist_model_page(2,null),404);wl_error(fn()=>az_wishlist_model_page(2,$customer),404);
wl_ok(az_wishlist_model_page(2,$model)['total']===1,'A model can preview the list while their profile remains private.');
wl_profile(2,'members');wl_error(fn()=>az_wishlist_model_page(2,null),404);
wl_ok(az_wishlist_model_page(2,$customer)['total']===1,'Member-only profile visibility applies to model wishlist access.');wl_profile(2,'public');
$edit=['list'=>'personal','id'=>$saved['id'],'revision'=>1,'variantId'=>$blue,'note'=>'Changed preference','requestToken'=>az_id()];
az_wishlist_mutate($customer,'update',$edit);wl_error(fn()=>az_wishlist_mutate($customer,'update',array_replace($edit,['requestToken'=>az_id()])),409);
wl_ok(wl_item($saved['id'])['variant_key']===$blue,'Stale preference forms cannot overwrite the newer size/color.');
wl_error(fn()=>az_wishlist_mutate($customer,'remove',['list'=>'personal','id'=>$saved['id'],'revision'=>1,'requestToken'=>az_id()]),409);
$remove=['list'=>'personal','id'=>$saved['id'],'revision'=>2,'requestToken'=>az_id()];$removed=az_wishlist_mutate($customer,'remove',$remove);
wl_ok(az_wishlist_mutate($customer,'remove',$remove)===$removed&&az_wishlist_owned_page($customer,'personal')['total']===0,'Removal is revision checked and safely retryable.');
foreach (range(1,26) as $n) { $pid=wl_product('Wishlist page item '.$n);wl_add($model,$pid,'model'); }
$first=az_wishlist_model_page(2,null,1);$next=az_wishlist_model_page(2,null,2);
wl_ok($first['total']===27&&count($first['items'])===20&&count($next['items'])===7&&$first['hasMore']&&!$next['hasMore'],'Wishlist Load more resolves products beyond the 24-ID hydration limit.');
wl_ok(count(array_unique(array_merge(array_column(array_column($first['items'],'row'),'id'),array_column(array_column($next['items'],'row'),'id'))))===27,'Wishlist pages neither repeat nor omit saved items.');
$db->prepare("UPDATE commerce_products SET state='archived' WHERE id=?")->execute([$product]);
wl_ok(az_wishlist_model_page(2,null)['total']===26,'Withdrawn products disappear from public model wishes immediately.');
wl_ok(az_wishlist_owned_page($model,'model')['total']===27,'Owners retain an unavailable placeholder they can remove.');
$db->prepare("UPDATE commerce_products SET state='active' WHERE id=?")->execute([$product]);
$db->prepare('UPDATE shop_categories SET active=0 WHERE slug=?')->execute(['apparel']);
wl_ok(az_wishlist_model_page(2,null)['total']===0,'Hidden categories never leak titles or notes through public wishlists.');
$db->prepare('UPDATE shop_categories SET active=1 WHERE slug=?')->execute(['apparel']);
$db->prepare('UPDATE shop_product_variants SET active=0 WHERE id=?')->execute([$sold]);
wl_ok(az_wishlist_model_page(2,null)['total']===26,'Archived preferred options are hidden from the public list.');
$ownerList = az_wishlist_owned_page($model, 'model', 2);
$savedOption = array_values(array_filter($ownerList['items'], static fn(array $item) => $item['row']['id'] === $public['id']));
if (!$savedOption) {
    $ownerList = az_wishlist_owned_page($model, 'model');
    $savedOption = array_values(array_filter($ownerList['items'], static fn(array $item) => $item['row']['id'] === $public['id']));
}
wl_ok(($savedOption[0]['optionUnavailable'] ?? false) && $savedOption[0]['product']['id'] === $product,
    'The owner can update an archived option without losing the saved product or note.');
az_wishlist_mutate($model,'update',['list'=>'model','id'=>$public['id'],'revision'=>1,'variantId'=>$red,'note'=>'Updated wish','requestToken'=>az_id()]);
wl_ok(az_wishlist_model_page(2,null)['total']===27,'A replacement preference restores the entry to the published list.');
$db->exec("DELETE FROM user_roles WHERE user_id=2 AND role='model'");wl_error(fn()=>az_wishlist_model_page(2,null),404);wl_error(fn()=>wl_add($model,$second,'model'),403);
$db->prepare("UPDATE users SET status='disabled' WHERE id=3")->execute();wl_error(fn()=>wl_add($customer,$second),403);
wl_ok(az_shop_auth_return('wishlist.php?list=model')==='wishlist.php?list=model'&&az_shop_auth_return('shop-product.php?id='.$product.'&variantId='.$red)==='shop-product.php?id='.$product.'&variantId='.$red,'Wishlist and selected-product sign-in returns are local and preserved.');
foreach (['https://evil.invalid/wishlist.php','//evil.invalid/shop-product.php?id='.$product,'wishlist.php#evil','shop-product.php?id[]=bad'] as $bad) wl_ok(az_shop_auth_return($bad)==='','Untrusted sign-in return is rejected.');
$db->prepare('DELETE FROM commerce_product_images WHERE id=?')->execute([$image]);wl_ok(az_variant_row($red)['image_id']===null,'Removing a photo safely restores the default option image.');
$db->exec('UPDATE studio_schema SET version=66');az_upgrade_shop_option_style_schema($db);az_upgrade_shop_wishlists_schema($db);az_upgrade_shop_wishlists_schema($db);
wl_ok(az_schema_version($db)===68&&az_wishlist_row(2,'model')!==null,'Both additive migrations replay without erasing saved preferences.');
wl_ok((int)$db->query('SELECT COUNT(*) FROM commerce_orders')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM commerce_checkout_attempts')->fetchColumn()===0,'Wishlist and presentation changes create no payments or orders.');
echo 'Option presentation, SKU photo ownership, private/model wishlists, profile visibility, revisions and Load more: '.$checks." checks passed.\n";
