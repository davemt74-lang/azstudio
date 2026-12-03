#!/usr/bin/env python3
"""Native sale campaigns, cross-catalog filtering, feed and checkout acceptance."""
import importlib.util
from pathlib import Path
import subprocess
from playwright.sync_api import expect

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('coupons',ROOT/'tests/shop-coupons-browser.py')
coupons=importlib.util.module_from_spec(spec);spec.loader.exec_module(coupons)
cart=coupons.cart;store=cart.store

def create(admin,base,title,scope='category',category='fitness',feed=True):
    admin.goto(base+'shop-promotions.php');f=admin.locator('#shop-promotion-editor')
    f.get_by_label('Promotion title',exact=True).fill(title);f.get_by_label('Offer description',exact=True).fill('Discover selected studio favorites at a real sale price.')
    f.get_by_label('Discount value (percent or USD)',exact=True).fill('20');f.get_by_label('Applies to',exact=True).select_option(scope)
    if scope=='category':f.get_by_label('Category',exact=True).select_option(category)
    if feed:f.get_by_label('Show a tagged post in the member feed',exact=True).check()
    f.get_by_label('State',exact=True).select_option('published');return f

def save(form):
    form.get_by_role('button',name='Save promotion',exact=True).click();expect(form.page.locator('.azh-store-success')).to_be_visible()

def check(browser,base,app,ids):
    cart.check(browser,base,app,ids)
    ac=store.actor(browser,base,100);admin=ac.new_page();errors=[];admin.on('pageerror',lambda e:errors.append(str(e)))
    save(create(admin,base,'Fitness twenty'))
    offer=store.sql(app,"SELECT * FROM shop_sale_campaigns WHERE title='Fitness twenty'")[0]
    guest=browser.new_context(viewport={'width':1440,'height':1000});page=guest.new_page();page.on('pageerror',lambda e:errors.append(str(e)))
    assert guest.request.get(base+'shop-promotions-api.php?q=Catalog').status==401
    assert ac.request.post(base+'shop-promotions.php',form={'title':'No CSRF'}).status==403
    page.goto(base+'shop.php');expect(page.locator('[data-sale-banner="'+offer['id']+'"]')).to_be_visible()
    page.locator('[data-sale-banner="'+offer['id']+'"]').get_by_role('link').click();expect(page.locator('[data-sale-collection]')).to_contain_text('Fitness twenty');expect(page.locator('[data-shop-product]')).to_have_count(24)
    page.locator('#azh-shop-query').fill('Catalog item');page.select_option('[data-store-sort]','price-low');page.get_by_role('button',name='Search',exact=True).click()
    page.get_by_role('link',name='Load more',exact=True).click();expect(page.locator('[data-shop-product]')).to_have_count(48)
    page.get_by_role('link',name='Load more',exact=True).click();expect(page.locator('[data-shop-product]')).to_have_count(55)
    prices=page.locator('[data-shop-product]').evaluate_all('(n)=>n.map(x=>Number(x.dataset.price))');assert prices==sorted(prices) and min(prices)==800
    assert len(set(page.locator('[data-store-item]').evaluate_all('(n)=>n.map(x=>x.dataset.storeItem)')))==55
    assert page.locator('[data-sale-badge]').count()>=55
    second=store.sql(app,"SELECT id FROM commerce_products WHERE title='Catalog item 00'")[0]['id']
    page.goto(base+'shop-product.php?id='+second);expect(page.locator('[data-sale-badge]')).to_contain_text('Was $10.00')
    accounts=[]
    for identity in [100,101,102,103]:
        ctx=store.actor(browser,base,identity);p=ctx.new_page();p.goto(base+'feed.php?source=promotions');expect(p.locator('[data-module=promotions]')).to_have_text('Shop promotions');expect(p.get_by_role('heading',name='Fitness twenty',exact=True)).to_be_visible();accounts.append(ctx)
    member=accounts[2];owned=member.new_page();owned.goto(base+'feed.php?source=promotions');card=owned.locator('[data-post-key="promotion/'+offer['id']+'"]');expect(card.locator('[data-like]')).to_be_enabled();card.locator('[data-like]').click();expect(card.locator('[data-like]')).to_have_attribute('aria-pressed','true')
    assert member.request.get(base+'shop-promotions.php').status==403 and member.request.get(base+'shop-promotions-api.php').status==403
    owned.goto(base+'cart.php');expect(owned.locator('[data-cart-item]')).to_have_count(1)
    # Applying a coupon to an excluded sale is a real server rejection.
    coupons.create(admin,base,'PROMOTEST','percent','10')
    owned.get_by_label('Coupon code',exact=True).fill('PROMOTEST');owned.get_by_role('button',name='Apply coupon',exact=True).click();expect(owned.locator('.azh-store-error')).to_contain_text('cannot be combined')
    admin.goto(base+'shop-promotions.php?edit='+offer['id']);admin.get_by_label('Allow a coupon on top of this sale',exact=True).check();save(admin.locator('#shop-promotion-editor'))
    owned.goto(base+'cart.php');owned.get_by_label('Coupon code',exact=True).fill('PROMOTEST');owned.get_by_role('button',name='Apply coupon',exact=True).click();expect(owned.locator('[data-coupon-summary]')).to_contain_text('PROMOTEST')
    owned.route('**/cart.php*',coupons.intercept);owned.get_by_role('button',name='Continue to Stripe',exact=True).click();expect(owned.get_by_role('heading',name='Isolated coupon checkout')).to_be_visible()
    use=store.sql(app,"SELECT * FROM shop_coupon_uses WHERE code='PROMOTEST'")[0];parent=store.sql(app,'SELECT * FROM shop_cart_checkouts WHERE id=?',(use['source_id'],))[0]
    assert parent['amount_cents']==800
    admin.goto(base+'shop-promotions.php?edit='+offer['id']);admin.get_by_label('State',exact=True).select_option('paused');save(admin.locator('#shop-promotion-editor'))
    event={'id':parent['session_id'],'client_reference_id':parent['id'],'metadata':{'azh_cart_checkout_id':parent['id'],'azh_coupon_use':use['source_key']},'mode':'payment','livemode':False,'currency':'usd','payment_status':'paid','payment_intent':'pi_promobrowser123456','amount_subtotal':parent['amount_cents'],'amount_total':parent['amount_cents']+parent['shipping_cents']-use['discount_cents'],'total_details':{'amount_discount':use['discount_cents'],'amount_shipping':parent['shipping_cents'],'amount_tax':0}}
    cart.event(member,base,'checkout.session.completed',event);owned.goto(base+'shop-cart-order.php?id='+parent['id']);expect(owned.get_by_text('Fitness twenty · Regular unit $10.00',exact=True)).to_be_visible();expect(owned.locator('[data-cart-payment-state]')).to_have_attribute('data-cart-payment-state','paid')
    page.goto(base+'shop.php');expect(page.locator('[data-sale-banner]')).to_have_count(0);assert guest.request.get(base+'shop.php?sale='+offer['id']).status==404
    assert member.request.get(base+'feed-post.php?origin=promotion&id='+offer['id']).status==404
    owned.goto(base+'feed.php?source=promotions');expect(owned.locator('[data-module=promotions]')).to_have_count(0)
    print('Public sale filtering/price order across 55 products, all-role feed, stacking, withdrawal and saved paid receipt: PASS',flush=True)
    f=create(admin,base,'Selected favorites',scope='products',feed=False);picker=f.locator('[data-sale-product-picker]');expect(picker).to_be_visible()
    picker.locator('[data-sale-product-more]').click();expect(picker.locator('[data-sale-product-results] input')).to_have_count(48)
    picker.get_by_label('Find products',exact=True).fill('Catalog item 54');picker.get_by_role('button',name='Search products',exact=True).click();expect(picker.locator('[data-sale-product-results] input')).to_have_count(1);picker.locator('[data-sale-product-results] input').check()
    picker.get_by_label('Find products',exact=True).fill('AZHottie Crop Hoodie');picker.get_by_role('button',name='Search products',exact=True).click();expect(picker.locator('[data-sale-product-results]')).to_contain_text('AZHottie Crop Hoodie');picker.locator('[data-sale-product-results] input').check();expect(picker.locator('[data-sale-product-selected] input')).to_have_count(2);save(f)
    chosen=store.sql(app,"SELECT id FROM shop_sale_campaigns WHERE title='Selected favorites'")[0]['id'];targets=store.sql(app,'SELECT product_id FROM shop_sale_products WHERE campaign_id=?',(chosen,));assert len(targets)==2
    page.goto(base+'shop.php?sale='+chosen);expect(page.locator('[data-shop-product]')).to_have_count(2)
    for width in [1440,768,390,320]:
        for p,url,name in [(admin,'shop-promotions.php?edit='+chosen,'admin'),(page,'shop.php?sale='+chosen,'store'),(owned,'shop-cart-order.php?id='+parent['id'],'receipt')]:
            p.set_viewport_size({'width':width,'height':900});p.goto(base+url);assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+2'),('Promotions overflow',name,width,p.evaluate("[...document.querySelectorAll('body *')].map(x=>({tag:x.tagName,id:x.id,cls:x.className,text:x.textContent.slice(0,80),r:x.getBoundingClientRect().right,l:x.getBoundingClientRect().left})).filter(x=>x.r>innerWidth+2||x.l<0).slice(-24)"));p.screenshot(path=str(store.OUT/f'promotion-{name}-{width}.png'))
    script=app/'promotion-fixture-many.php';script.write_text("<?php require __DIR__.'/includes/bootstrap.php';$a=az_account_user(100);for($i=0;$i<23;$i++)az_shop_admin_mutate($a,'sale',['title'=>'Draft offer '.$i,'description'=>'Draft','kind'=>'percent','valueAmount'=>1000,'scope'=>'store','state'=>'draft','requestToken'=>az_id()]);")
    subprocess.run(['php',str(script)],cwd=app,check=True,capture_output=True,text=True);script.unlink()
    admin.goto(base+'shop-promotions.php');expect(admin.locator('[data-store-item]')).to_have_count(20);admin.get_by_role('link',name='Load more',exact=True).click();expect(admin.locator('[data-store-item]')).to_have_count(25)
    assert not errors,errors
    print('Cross-catalog product selection preserves search selections; admin Load more and responsive layouts: PASS',flush=True)
    for ctx in [ac,guest,*accounts]:ctx.close()

store.fixture.seed=coupons.seed;store.check=check
if __name__=='__main__':store.run()
