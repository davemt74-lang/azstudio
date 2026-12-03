<?php
declare(strict_types=1);
$root=realpath($argv[1]??'');if(!$root||!is_file($root.'/.shop-hero-test-copy'))throw new RuntimeException('Disposable gift fixture required.');require $root.'/includes/bootstrap.php';
az_shop_payment_settings_write(['stripe_enabled'=>true,'stripe_secret_key'=>'sk_test_store_acceptance_secret_long','stripe_webhook_secret'=>'whsec_store_acceptance_signing_long','public_base_url'=>'https://store.example.invalid/studio','stripe_allow_live'=>false,'stripe_automatic_tax'=>false]);
$p=substr(hash('sha256','azstudio-starter-v1:demo-hoodie'),0,32);az_db()->prepare("UPDATE commerce_product_fulfillment SET on_hand=100,shipping_enabled=1,shipping_rate='flat',shipping_fee_cents=500,weight_grams=500,length_mm=200,width_mm=100,height_mm=100 WHERE product_id=?")->execute([$p]);
$s=az_social_row(101);az_social_save(['revision'=>$s['revision'],'handle'=>'gift-fixture-model','visibility'=>'public','bio'=>'Model','tagline'=>'Wishlist'],101);
