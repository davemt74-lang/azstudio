#!/usr/bin/env python3
"""Real variation controls, private favorites and public model-profile wishlists.

Runs against isolated accounts/catalog and uses fixture payment settings.
"""
import importlib.util
from pathlib import Path
import sqlite3
import subprocess
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('wishlist_store',ROOT/'tests/shop-store-browser.py')
store=importlib.util.module_from_spec(spec);spec.loader.exec_module(store)


def seed_options(app,product):
    script=app/'wishlist-option-fixture.php'
    script.write_text('''<?php
require __DIR__.'/includes/bootstrap.php';
$a=az_account_user(100);$p=$argv[1];$images=az_shop_image_rows($p);
az_shop_payment_settings_write(['stripe_enabled'=>true,'stripe_secret_key'=>'sk_test_store_acceptance_secret_long','stripe_webhook_secret'=>'whsec_store_acceptance_signing_long','public_base_url'=>'https://store.example.invalid/studio','stripe_allow_live'=>false,'stripe_automatic_tax'=>false]);
$image=az_id();copy(__DIR__.'/assets/shop-demo-lounge-v157.webp',az_shop_images_dir().'/'.$image.'.webp');
az_db()->prepare('INSERT INTO commerce_product_images(id,product_id,storage_name,mime_type,alt_text,sort_order,created_at) VALUES(?,?,?,?,?,?,?)')->execute([$image,$p,$image.'.webp','image/webp','Black option photo',1,az_now()]);
foreach([['Small','Rose','WISH-S-ROSE',5000,3,'#ac285e',$images[0]['id']],['Medium','Rose','WISH-M-ROSE',6000,0,'#ac285e',$images[0]['id']],['Large','Black','WISH-L-BLACK',7000,2,'#29212b',$image]] as [$size,$color,$sku,$price,$hand,$hex,$photo])
az_variant_admin_save($a,'variant',['productId'=>$p,'size'=>$size,'color'=>$color,'sku'=>$sku,'priceCents'=>$price,'onHand'=>$hand,'stockMode'=>'tracked','active'=>true,'stockReason'=>'Acceptance stock','colorHex'=>$hex,'imageId'=>$photo]);
az_variant_admin_save($a,'settings',['productId'=>$p,'revision'=>0,'enabled'=>true,'sizeGuide'=>'Actual sizing guide supplied by staff.']);
az_social_save(['revision'=>0,'handle'=>'wishlist-model-fixture','visibility'=>'public','bio'=>'Model public biography'],101);
''')
    subprocess.run(['php',str(script),product],cwd=app,check=True,capture_output=True,text=True)
    script.unlink()


def check(browser,base,app,ids):
    product=ids['hoodie'];seed_options(app,product)
    buyer=store.actor(browser,base,102);model=store.actor(browser,base,101);other=store.actor(browser,base,103);staff=store.actor(browser,base,100)
    guest=browser.new_context(viewport={'width':1440,'height':1000})
    page=buyer.new_page();creator=model.new_page();public=guest.new_page();admin=staff.new_page()
    errors=[]
    for p in [page,creator,public,admin]:p.on('pageerror',lambda error:errors.append(str(error)))
    assert page.goto(base+'shop-product.php?id='+product).ok
    expect(page.locator('[data-variant-add]')).to_be_disabled()
    page.locator('[data-variant-color="Rose"]').click();page.locator('[data-variant-size="Medium"]').click()
    expect(page.locator('[data-variant-status]')).to_contain_text('sold out');expect(page.locator('[data-variant-add]')).to_be_disabled()
    # A sparse matrix must allow changing color, clear the incompatible size,
    # and expose the real alternative without trapping the shopper.
    page.locator('[data-variant-color="Black"]').click();expect(page.locator('[data-variant-add]')).to_be_disabled()
    page.locator('[data-variant-size="Large"]').click();expect(page.locator('[data-variant-price]')).to_have_text('$70.00 USD')
    expect(page.locator('#azh-shop-current-image')).to_have_attribute('alt','Black option photo')
    expect(page.locator('[data-variant-add]')).to_be_enabled()
    page.locator('[data-variant-picker]').get_by_label('Quantity',exact=True).fill('3');expect(page.locator('[data-variant-checkout-link]')).to_have_attribute('aria-disabled','true')
    page.locator('[data-variant-picker]').get_by_label('Quantity',exact=True).fill('1');expect(page.locator('[data-variant-checkout-link]')).to_have_attribute('aria-disabled','false')
    option=store.sql(app,"SELECT id FROM shop_product_variants WHERE sku='WISH-L-BLACK'")[0]['id']
    expect(page.locator('[data-variant-checkout-link]')).to_have_attribute('href',base+'shop-checkout.php?id='+product+'&quantity=1&variantId='+option)
    page.locator('[data-variant-checkout-link]').click()
    expect(page.get_by_label('Size / color',exact=True)).to_have_value(option)
    expect(page.locator('[data-variant-price]')).to_have_text('$70.00 USD each')
    expect(page.locator('[data-variant-checkout-photo]')).to_have_attribute('alt','Black option photo')
    page.get_by_role('link',name='Product details').click()
    page.wait_for_load_state('load')
    page.get_by_role('button',name='Save to wishlist',exact=True).click()
    expect(page.locator('[data-wishlist-status]')).to_contain_text('Saved.')
    page.get_by_role('link',name='View wishlist',exact=True).click();expect(page.locator('[data-wishlist-item]')).to_have_count(1)
    expect(page.locator('[data-wishlist-item]')).to_contain_text('Large / Black')
    saved=store.sql(app,'SELECT i.* FROM shop_wishlist_items i JOIN shop_wishlists w ON w.id=i.wishlist_id WHERE w.user_id=102')[0]
    assert other.request.post(base+'wishlist-action.php',form={'action':'remove','id':saved['id'],'revision':1,'list':'personal','requestToken':'f'*32}).status==403
    page.locator('.azh-wishlist-edit>summary').click()
    page.get_by_label('Private note',exact=True).fill('BUYER PRIVATE NOTE')
    page.get_by_role('button',name='Save preferences',exact=True).click();expect(page.locator('.azh-store-success')).to_be_visible()
    page.locator('[data-wishlist-item]').get_by_role('heading').get_by_role('link').click()
    expect(page.locator('[data-variant-status]')).to_contain_text('WISH-L-BLACK')
    page.get_by_role('button',name='Add selected option to cart',exact=True).click()
    expect(page.locator('[data-cart-item]')).to_have_count(1);expect(page.locator('[data-cart-item]')).to_contain_text('Large / Black')
    creator.goto(base+'shop-product.php?id='+product)
    creator.locator('[data-variant-color="Rose"]').click();creator.locator('[data-variant-size="Small"]').click()
    creator.get_by_role('button',name='Add to model wishlist',exact=True).click()
    expect(creator.locator('[data-wishlist-save-form]').filter(has=creator.get_by_role('button',name='Add to model wishlist')).locator('[data-wishlist-status]')).to_contain_text('Saved.')
    creator.get_by_role('link',name='View model wishlist',exact=True).click();expect(creator.locator('[data-wishlist-item]')).to_have_count(1)
    creator.locator('.azh-wishlist-edit>summary').click();creator.get_by_label('Public note',exact=True).fill('<b>Public favorite</b>')
    creator.get_by_role('button',name='Save preferences',exact=True).click()
    # Save a separate personal model favorite; it must never reach the profile.
    creator.goto(base+'shop-product.php?id='+product);creator.get_by_role('button',name='Save to wishlist',exact=True).click()
    expect(creator.locator('[data-wishlist-save-form]').filter(has=creator.get_by_role('button',name='Save to wishlist',exact=True)).locator('[data-wishlist-status]')).to_contain_text('Saved.')
    creator.get_by_role('link',name='View wishlist',exact=True).click();creator.locator('.azh-wishlist-edit>summary').click()
    creator.get_by_label('Private note',exact=True).fill('MODEL PRIVATE NOTE');creator.get_by_role('button',name='Save preferences',exact=True).click()
    public.goto(base+'user.php?id=101#model-wishlist')
    expect(public.locator('#model-wishlist [data-wishlist-item]')).to_have_count(1)
    expect(public.locator('#model-wishlist')).to_contain_text('<b>Public favorite</b>')
    expect(public.locator('#model-wishlist b')).to_have_count(0)
    assert 'BUYER PRIVATE NOTE' not in public.content() and 'MODEL PRIVATE NOTE' not in public.content()
    public.get_by_role('link',name='View full wishlist',exact=True).click();expect(public.locator('[data-wishlist-item]')).to_have_count(1)
    assert guest.request.get(base+'wishlist.php?user=101').url.startswith(base+'login.php')
    assert guest.request.get(base+'model-wishlist.php?user=102').status==404
    assert guest.request.get(base+'wishlist-action.php').status==405
    with sqlite3.connect(app / 'storage/interviews.sqlite') as database:
        database.execute("UPDATE user_social_profiles SET visibility='members' WHERE user_id=101")
    assert guest.request.get(base+'model-wishlist.php?user=101').status==404
    assert guest.request.get(base+'user.php?id=101').status==404
    assert buyer.request.get(base+'model-wishlist.php?user=101').status==200
    with sqlite3.connect(app / 'storage/interviews.sqlite') as database:
        database.execute("UPDATE user_social_profiles SET visibility='private' WHERE user_id=101")
    assert buyer.request.get(base+'model-wishlist.php?user=101').status==404
    assert model.request.get(base+'model-wishlist.php?user=101').status==200
    with sqlite3.connect(app / 'storage/interviews.sqlite') as database:
        database.execute("UPDATE user_social_profiles SET visibility='public' WHERE user_id=101")
    # Staff presentation settings remain available in the existing SKU editor.
    admin.goto(base+'shop-variants.php?product='+product+'&edit='+option)
    admin.get_by_label('Swatch color (hex)',exact=True).fill('#111827')
    admin.get_by_role('button',name='Save product option',exact=True).click();expect(admin.locator('.azh-store-success')).to_be_visible()
    expect(admin.get_by_label('Swatch color (hex)',exact=True)).to_have_value('#111827')
    for width in [1440,851,768,390,320]:
        for p,target in [(page,'shop-product.php?id='+product),(page,'wishlist.php'),(public,'model-wishlist.php?user=101'),(public,'user.php?id=101#model-wishlist'),(admin,'shop-variants.php?product='+product+'&edit='+option)]:
            p.set_viewport_size({'width':width,'height':1000});p.goto(base+target)
            assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),(target,width)
    # Use real saves to span the wishlist's Load more boundary and product-ID batches.
    script=app/'wishlist-many-fixture.php';script.write_text('''<?php require __DIR__.'/includes/bootstrap.php';$actor=az_account_user(101);$q=az_db()->query("SELECT id FROM commerce_products WHERE title LIKE 'Catalog item %' ORDER BY title LIMIT 25");foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)az_wishlist_mutate($actor,'add',['list'=>'model','productId'=>$id,'requestToken'=>az_id()]);''')
    subprocess.run(['php',str(script)],cwd=app,check=True,capture_output=True,text=True);script.unlink()
    public.goto(base+'model-wishlist.php?user=101');expect(public.locator('[data-wishlist-item]')).to_have_count(20)
    public.get_by_role('link',name='Load more',exact=True).click();expect(public.locator('[data-wishlist-item]')).to_have_count(26)
    assert len(set(public.locator('[data-wishlist-item]').evaluate_all('nodes=>nodes.map(n=>n.dataset.storeItem)')))==26
    plain=browser.new_context(java_script_enabled=False)
    assert plain.request.post(base+'_store-fixture-login.php?id=103').status==204
    native=plain.new_page();native.goto(base+'shop-product.php?id='+product)
    native.get_by_label('Preferred size / color',exact=True).select_option(option)
    native.get_by_role('button',name='Save to wishlist',exact=True).click()
    expect(native.locator('[data-wishlist-item]')).to_contain_text('Large / Black')
    plain.close()
    sign_in = browser.new_context()
    returning = sign_in.new_page()
    returning.goto(base+'shop-product.php?id='+product+'&variantId='+option)
    returning.get_by_role('link',name='Sign in to save to wishlist',exact=True).click()
    returning.locator('[name=email]').fill('store-103@example.invalid')
    returning.locator('[name=password]').fill('fixture-only-password')
    returning.get_by_role('button',name='Sign in',exact=True).click()
    expect(returning).to_have_url(base+'shop-product.php?id='+product+'&variantId='+option)
    expect(returning.locator('[data-variant-status]')).to_contain_text('WISH-L-BLACK')
    sign_in.close()
    page.goto(base+'shop.php?category=fitness')
    page.get_by_role('link',name='Load more',exact=True).click()
    late_card=page.locator('[data-store-item]').nth(24)
    late_card.get_by_role('button',name='Save to wishlist',exact=True).click()
    expect(late_card.locator('[data-wishlist-status]')).to_contain_text('Saved.')
    late_card.get_by_role('link',name='View wishlist',exact=True).click()
    expect(page.locator('[data-wishlist-item]')).to_have_count(2)
    page.locator('[data-wishlist-item]').filter(has_text='Catalog item').get_by_role('button',name='Remove',exact=False).click()
    page.goto(base+'wishlist.php');page.get_by_role('button',name='Remove AZHottie Crop Hoodie · Large / Black from wishlist',exact=True).click()
    expect(page.locator('[data-wishlist-item]')).to_have_count(0)
    assert not errors,errors
    print('Variation matrix, photos, live price/stock, exact cart SKU, native saves, private/model separation, guest profiles, Load more and responsive admin: PASS',flush=True)
    for context in [buyer,model,other,staff,guest]:context.close()


store.check=check
if __name__=='__main__':store.run(include_nested=True)
